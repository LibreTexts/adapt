<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Only the course's instructor can see or change its Canvas sync.
 */
class CanvasSyncAccessTest extends TestCase
{
    use DatabaseTransactions;
    use CanvasSyncSetup;

    public function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->setUpCanvasCourse();
    }

    #[Test]
    public function another_instructor_is_refused_every_sync_action_and_nothing_changes()
    {
        $other = factory(User::class)->create(['role' => 2]);
        $course = $this->course->id;
        $assignment = $this->assignment->id;
        $before = DB::table('courses')->where('id', $course)->first(['lms_sync_enabled', 'lms_course_id']);
        $calls = [
            ['get', "/api/canvas-sync/courses/$course"],                       //Status
            ['patch', "/api/canvas-sync/courses/$course", ['enabled' => false]], //turn off / on
            ['post', "/api/canvas-sync/courses/$course/sync-now"],
            ['get', "/api/canvas-sync/courses/$course/first-sync-preview"],    //turn-on step
            ['get', "/api/canvas-sync/courses/$course/pending"],               //Review now
            ['post', "/api/canvas-sync/courses/$course/pending", ['decisions' => []]],
            ['get', "/api/canvas-sync/courses/$course/changes"],
            ['get', "/api/canvas-sync/courses/$course/sections"],
            ['post', "/api/canvas-sync/courses/$course/sections", ['pairs' => []]],
            ['post', "/api/canvas-sync/courses/$course/removed", ['decisions' => []]],
            ['get', "/api/canvas-sync/courses/$course/not-started"],
            ['get', "/api/canvas-sync/courses/$course/permission-url"],
            ['get', "/api/canvas-sync/courses/$course/group-sets"],
            ['get', "/api/canvas-sync/assignments/$assignment/group-sets"],
            ['post', "/api/canvas-sync/assignments/$assignment/questions/{$this->question_2->id}/group-set/refresh"],
            ['post', "/api/canvas-sync/assignments/$assignment/rubrics/pass-back"],
            ['patch', "/api/canvas-sync/assignments/$assignment/late-penalty-check-done"],
        ];
        foreach ($calls as $call) {
            [$method, $url] = $call;
            $response = $this->actingAs($other)->json(strtoupper($method), $url, $call[2] ?? []);
            $refused = $response->status() === 403 || $response->json('type') === 'error';
            $this->assertTrue($refused, strtoupper($method) . " $url was not refused for another instructor: " . $response->getContent());
        }
        //the notice on an assignment's own pages (seen by co-instructors and graders too) quietly shows nothing
        DB::table('canvas_sync_pending')->insert(['course_id' => $course, 'assignment_id' => $assignment, 'item' => 'due',
            'adapt_value' => '"2026-11-20"', 'canvas_value' => '"2026-11-21"', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($other)->getJson("/api/canvas-sync/assignments/$assignment/pending")
            ->assertJson(['type' => 'success', 'changes' => []]);
                $this->assertEquals($before, DB::table('courses')->where('id', $course)->first(['lms_sync_enabled', 'lms_course_id']));
        Bus::assertNothingDispatched();
    }

    #[Test]
    public function the_course_instructor_can_see_the_status()
    {
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['type' => 'success']);
    }
}
