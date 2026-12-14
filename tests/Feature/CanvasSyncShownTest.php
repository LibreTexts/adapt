<?php

namespace Tests\Feature;

use App\Course;
use App\School;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Canvas sync is hidden from instructors until Course::CANVAS_SYNC_SHOWN_FROM (Pacific time), except for the
 * early schools and for courses whose sync is already on.
 */
class CanvasSyncShownTest extends TestCase
{
    public function setup(): void
    {
        parent::setUp();
        $this->instructor = factory(User::class)->create(['role' => 2]);
        $this->school = factory(School::class)->create();
        $this->early_school = School::find(1450) ?: factory(School::class)->create(['id' => 1450]);
        $this->course = $this->courseAt($this->school->id);
        $this->early_course = $this->courseAt($this->early_school->id);
    }

    public function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function courseAt(int $school_id): Course
    {
        $course = factory(Course::class)->create(['user_id' => $this->instructor->id, 'school_id' => $school_id]);
        DB::table('course_orders')->insert(['user_id' => $this->instructor->id, 'course_id' => $course->id,
            'order' => $course->id, 'created_at' => now(), 'updated_at' => now()]);
        return $course;
    }

    private function listed(): array
    {
        $listed = [];
        foreach ($this->actingAs($this->instructor)->getJson('/api/courses')->json('courses') as $course) {
            $listed[$course['id']] = $course['canvas_sync_shown'];
        }
        return $listed;
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_sync_is_hidden_before_the_release_except_for_the_early_school()
    {
        // 4:59am Pacific on December 28th
        Carbon::setTestNow(Carbon::parse('2026-12-28 04:59:00', 'America/Los_Angeles'));
        $this->assertFalse($this->course->canvasSyncShown());
        $this->assertTrue($this->early_course->fresh()->canvasSyncShown());
        $listed = $this->listed();
        $this->assertFalse($listed[$this->course->id]);
        $this->assertTrue($listed[$this->early_course->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_sync_is_shown_to_everyone_from_the_release_on()
    {
        Carbon::setTestNow(Carbon::parse('2026-12-28 05:00:00', 'America/Los_Angeles'));
        $this->assertTrue($this->course->canvasSyncShown());
        $listed = $this->listed();
        $this->assertTrue($listed[$this->course->id]);
        $this->assertTrue($listed[$this->early_course->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_course_whose_sync_is_already_on_still_shows_it_so_it_can_be_turned_off()
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00', 'America/Los_Angeles'));
        $this->course->lms_sync_enabled = 1;
        $this->course->save();
        $this->assertTrue($this->course->fresh()->canvasSyncShown());
        $this->assertTrue($this->listed()[$this->course->id]);
    }
}
