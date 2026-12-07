<?php

namespace Tests\Feature;

use App\Course;
use App\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Active / Sandbox / Archived lists on an instructor's My Courses page.
 */
class CourseListStatusTest extends TestCase
{
    public function setup(): void
    {
        parent::setUp();
        $this->instructor = factory(User::class)->create();
        $this->other_instructor = factory(User::class)->create();
        $this->course = factory(Course::class)->create(['user_id' => $this->instructor->id]);
        $this->other_course = factory(Course::class)->create(['user_id' => $this->other_instructor->id]);
        $this->addCourseOrder($this->instructor, $this->course, 1);
        $this->addCourseOrder($this->other_instructor, $this->other_course, 1);
    }

    private function addCourseOrder(User $user, Course $course, int $order): void
    {
        DB::table('course_orders')->insert([
            'course_id' => $course->id,
            'user_id' => $user->id,
            'order' => $order,
            'created_at' => now(),
            'updated_at' => now()]);
    }

    /**
     * The import form as the My Courses page sends it.
     */
    private function importForm(array $overrides): array
    {
        return array_merge(['action' => 'import',
            'import_as_beta' => 0,
            'shift_dates' => '',
            'due_date' => '',
            'due_time' => '',
            'auto_releases' => 'use existing',
            'reset_discuss_it_settings_to_default' => false,
            'reset_clicker_settings_to_default' => false,
            'remove_open_ended_questions_from_real_time_assignments' => false,
            'list_status' => 'active'], $overrides);
    }

    private function listStatus(User $user, Course $course): ?string
    {
        return DB::table('course_orders')
            ->where('course_id', $course->id)
            ->where('user_id', $user->id)
            ->value('status');
    }

    #[Test]
    public function courses_start_out_active_and_the_course_list_says_so()
    {
        $this->assertEquals('active', $this->listStatus($this->instructor, $this->course));
        $courses = $this->actingAs($this->instructor)->getJson('/api/courses')
            ->assertJson(['type' => 'success'])
            ->json('courses');
        $this->assertEquals('active', collect($courses)->firstWhere('id', $this->course->id)['list_status']);
    }

    #[Test]
    public function an_instructor_can_archive_a_course_and_bring_it_back()
    {
        $this->actingAs($this->instructor)
            ->patchJson("/api/course-orders/{$this->course->id}/status", ['status' => 'archived'])
            ->assertJson(['type' => 'success',
                'message' => "{$this->course->name} has been moved to your Archived courses."]);
        $this->assertEquals('archived', $this->listStatus($this->instructor, $this->course));

        $this->actingAs($this->instructor)
            ->patchJson("/api/course-orders/{$this->course->id}/status", ['status' => 'active'])
            ->assertJson(['type' => 'success']);
        $this->assertEquals('active', $this->listStatus($this->instructor, $this->course));
    }

    #[Test]
    public function archiving_a_course_does_not_hide_it_from_students()
    {
        $this->course->shown = 1;
        $this->course->save();
        $this->actingAs($this->instructor)
            ->patchJson("/api/course-orders/{$this->course->id}/status", ['status' => 'archived'])
            ->assertJson(['type' => 'success']);
        $this->assertEquals(1, (int)$this->course->fresh()->shown);
    }

    #[Test]
    public function the_status_must_be_active_sandbox_or_archived()
    {
        $this->actingAs($this->instructor)
            ->patchJson("/api/course-orders/{$this->course->id}/status", ['status' => 'deleted'])
            ->assertJson(['type' => 'error',
                'message' => 'The course can only be moved to Active, Sandbox or Archived.']);
        $this->assertEquals('active', $this->listStatus($this->instructor, $this->course));
    }

    #[Test]
    public function an_instructor_cannot_move_someone_elses_course()
    {
        $this->actingAs($this->instructor)
            ->patchJson("/api/course-orders/{$this->other_course->id}/status", ['status' => 'archived'])
            ->assertJson(['type' => 'error',
                'message' => 'You are not allowed to move a course that is not yours.']);
        $this->assertEquals('active', $this->listStatus($this->other_instructor, $this->other_course));
    }

    #[Test]
    public function a_co_instructor_archiving_a_course_only_moves_it_for_themselves()
    {
        $co_instructor = factory(User::class)->create();
        DB::table('co_instructors')->insert([
            'course_id' => $this->course->id,
            'user_id' => $co_instructor->id,
            'status' => 'accepted',
            'created_at' => now(),
            'updated_at' => now()]);
        $this->addCourseOrder($co_instructor, $this->course, 1);

        $this->actingAs($co_instructor)
            ->patchJson("/api/course-orders/{$this->course->id}/status", ['status' => 'archived'])
            ->assertJson(['type' => 'success']);
        $this->assertEquals('archived', $this->listStatus($co_instructor, $this->course));
        $this->assertEquals('active', $this->listStatus($this->instructor, $this->course));
    }

    #[Test]
    public function a_pending_co_instructor_cannot_move_the_course()
    {
        $co_instructor = factory(User::class)->create();
        DB::table('co_instructors')->insert([
            'course_id' => $this->course->id,
            'user_id' => $co_instructor->id,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now()]);
        $this->actingAs($co_instructor)
            ->patchJson("/api/course-orders/{$this->course->id}/status", ['status' => 'archived'])
            ->assertJson(['type' => 'error']);
    }

    #[Test]
    public function an_imported_course_can_go_straight_to_the_sandbox()
    {
        $this->actingAs($this->instructor)
            ->postJson("/api/courses/import/{$this->other_course->id}", $this->importForm(['list_status' => 'sandbox']))
            ->assertJson(['type' => 'info']);
        $imported_course = Course::where('user_id', $this->instructor->id)
            ->where('id', '<>', $this->course->id)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($imported_course);
        $this->assertEquals('sandbox', $this->listStatus($this->instructor, $imported_course));
    }

    #[Test]
    public function an_imported_course_is_active_unless_asked_otherwise()
    {
        $this->actingAs($this->instructor)
            ->postJson("/api/courses/import/{$this->other_course->id}", $this->importForm(['list_status' => 'bogus']))
            ->assertJson(['type' => 'info']);
        $imported_course = Course::where('user_id', $this->instructor->id)
            ->where('id', '<>', $this->course->id)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($imported_course);
        $this->assertEquals('active', $this->listStatus($this->instructor, $imported_course));
    }

    #[Test]
    public function a_clone_is_active()
    {
        $this->actingAs($this->instructor)
            ->postJson("/api/courses/import/{$this->course->id}", $this->importForm(['action' => 'clone']))
            ->assertJson(['type' => 'info']);
        $cloned_course = Course::where('user_id', $this->instructor->id)
            ->where('id', '<>', $this->course->id)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($cloned_course);
        $this->assertEquals('active', $this->listStatus($this->instructor, $cloned_course));
    }
}
