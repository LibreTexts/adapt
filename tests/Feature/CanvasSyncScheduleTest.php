<?php

namespace Tests\Feature;

use App\Jobs\ProcessCanvasAssignmentSync;
use App\Services\Canvas\CanvasAssignmentSync;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * When the Canvas sync runs: right away after changes in ADAPT, when the instructor opens the course page, and an
 * hourly safety-net pass for current courses (the roster less often).
 */
class CanvasSyncScheduleTest extends TestCase
{
    use DatabaseTransactions;
    use CanvasSyncSetup;

    public function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Cache::flush();
        $this->setUpCanvasCourse();
    }

    private function rosterRequests(): int
    {
        return count(array_filter($this->canvas_requests, function ($request) {
            return $request['request'] === 'GET /api/v1/courses/100/users';
        }));
    }

    #[Test]
    public function the_hourly_pass_takes_the_roster_only_every_few_hours()
    {
        (new CanvasAssignmentSync())->syncCourse($this->course, null, [], 240);
        $after_first = $this->rosterRequests();
        $this->assertGreaterThan(0, $after_first);
        //within the 4 hours: no roster requests at all
        (new CanvasAssignmentSync())->syncCourse($this->course, null, [], 240);
        $this->assertEquals($after_first, $this->rosterRequests());
        //"Sync now" always takes it
        (new CanvasAssignmentSync())->syncCourse($this->course);
        $this->assertGreaterThan($after_first, $this->rosterRequests());
    }

    #[Test]
    public function opening_the_course_page_syncs_the_course_at_most_every_couple_of_minutes()
    {
        $this->actingAs($this->instructor)->getJson("/api/canvas-sync/courses/{$this->course->id}")->assertJson(['type' => 'success']);
        Bus::assertDispatchedTimes(ProcessCanvasAssignmentSync::class, 1);
        $this->actingAs($this->instructor)->getJson("/api/canvas-sync/courses/{$this->course->id}");
        Bus::assertDispatchedTimes(ProcessCanvasAssignmentSync::class, 1);
    }

    #[Test]
    public function opening_the_students_page_also_syncs_sharing_the_same_two_minutes()
    {
        $this->actingAs($this->instructor)->getJson("/api/enrollments/{$this->course->id}/details")->assertJson(['type' => 'success']);
        Bus::assertDispatchedTimes(ProcessCanvasAssignmentSync::class, 1);
        $this->actingAs($this->instructor)->getJson("/api/canvas-sync/courses/{$this->course->id}");
        Bus::assertDispatchedTimes(ProcessCanvasAssignmentSync::class, 1);
    }

    #[Test]
    public function opening_the_course_page_with_the_sync_off_does_not_sync()
    {
        $this->course->update(['lms_sync_enabled' => 0]);
        $this->actingAs($this->instructor)->getJson("/api/canvas-sync/courses/{$this->course->id}");
        Bus::assertNotDispatched(ProcessCanvasAssignmentSync::class);
    }

    #[Test]
    public function the_hourly_pass_queues_current_courses()
    {
        $this->course->update(['end_date' => now()->addMonth()]);
        $this->artisan('sync:canvas')->assertExitCode(0);
        Bus::assertDispatched(ProcessCanvasAssignmentSync::class);
    }

    #[Test]
    public function the_hourly_pass_skips_courses_that_ended_and_are_no_longer_used()
    {
        $this->course->update(['end_date' => now()->subMonth()]);
        DB::table('enrollments')->where('course_id', $this->course->id)->update(['created_at' => now()->subMonths(2)]);
        $this->artisan('sync:canvas')->assertExitCode(0);
        Bus::assertNotDispatched(ProcessCanvasAssignmentSync::class);
    }

    #[Test]
    public function a_past_end_date_does_not_stop_a_course_with_new_enrollments()
    {
        $this->course->update(['end_date' => now()->subMonth()]);
        DB::table('enrollments')->where('course_id', $this->course->id)->update(['created_at' => now()->subMonths(2)]);
        $this->artisan('sync:canvas')->assertExitCode(0);
        Bus::assertNotDispatched(ProcessCanvasAssignmentSync::class);

        DB::table('enrollments')->where('course_id', $this->course->id)->where('user_id', $this->student_1->id)->update(['created_at' => now()->subDay()]);
        $this->artisan('sync:canvas')->assertExitCode(0);
        Bus::assertDispatched(ProcessCanvasAssignmentSync::class);
    }

    #[Test]
    public function a_past_end_date_does_not_stop_a_course_students_still_open()
    {
        $this->course->update(['end_date' => now()->subMonth()]);
        DB::table('enrollments')->where('course_id', $this->course->id)->update(['created_at' => now()->subMonths(2)]);
        DB::table('lti_launches')->insert(['user_id' => $this->student_1->id,
            'assignment_id' => $this->assignment->id,
            'launch_id' => 'recent-launch',
            'jwt_body' => '{}',
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay()]);
        $this->artisan('sync:canvas')->assertExitCode(0);
        Bus::assertDispatched(ProcessCanvasAssignmentSync::class);
    }
}
