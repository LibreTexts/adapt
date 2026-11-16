<?php

namespace Tests\Feature;

use App\Assignment;
use App\Course;
use App\Section;
use App\Services\Canvas\CanvasAssignmentSync;
use App\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The Canvas sync's Issues messages name the assignment, section or student and say what to do.
 */
class CanvasSyncMessagesTest extends TestCase
{
    #[Test]
    public function an_assignment_missing_in_canvas_is_named_with_how_to_fix_it()
    {
        $instructor = factory(User::class)->create();
        $course = factory(Course::class)->create(['user_id' => $instructor->id]);
        $assignment = factory(Assignment::class)->create(['course_id' => $course->id, 'name' => 'Week 3 quiz', 'lms_assignment_id' => '11']);
        $message = CanvasAssignmentSync::notFoundInCanvasMessage($assignment);
        $this->assertStringContainsString('"Week 3 quiz"', $message);
        $this->assertStringContainsString('/undelete', $message);
        $this->assertStringContainsString('link icon', $message);
        $this->assertStringNotContainsString('Assignment 11', $message);
    }

    #[Test]
    public function unmatched_sections_and_students_are_named()
    {
        $instructor = factory(User::class)->create();
        $course = factory(Course::class)->create(['user_id' => $instructor->id]);
        $section = factory(Section::class)->create(['course_id' => $course->id, 'name' => 'Lab B']);
        $student = factory(User::class)->create(['role' => 3, 'first_name' => 'Ima', 'last_name' => 'Student']);
        $this->assertStringContainsString('"Lab B"', CanvasAssignmentSync::unmappedMessage("section $section->id"));
        $this->assertStringContainsString('Match sections', CanvasAssignmentSync::unmappedMessage("section $section->id"));
        $this->assertStringStartsWith('Ima Student has their own dates', CanvasAssignmentSync::unmappedMessage("user $student->id"));
    }

    #[Test]
    public function notes_saved_in_the_old_format_are_shown_by_name()
    {
        $student = factory(User::class)->create(['role' => 3, 'first_name' => 'Ima', 'last_name' => 'Student']);
        $this->assertStringStartsWith('Ima Student has their own dates',
            CanvasAssignmentSync::readableWarning("Not in Canvas, so not synced: user $student->id"));
        $this->assertEquals('Something else', CanvasAssignmentSync::readableWarning('Something else'));
    }

    #[Test]
    public function an_assignment_whose_canvas_assignment_is_gone_is_flagged_for_the_link_icon()
    {
        $instructor = factory(User::class)->create();
        $course = factory(Course::class)->create(['user_id' => $instructor->id, 'lms_course_id' => '100']);
        $gone = factory(Assignment::class)->create(['course_id' => $course->id, 'name' => 'Gone', 'lms_assignment_id' => '11']);
        $fine = factory(Assignment::class)->create(['course_id' => $course->id, 'name' => 'Fine', 'lms_assignment_id' => '12']);
        \DB::table('canvas_assignment_sync_states')->insert([
            ['assignment_id' => $gone->id, 'lms_assignment_id' => '11', 'last_error' => CanvasAssignmentSync::notFoundInCanvasMessage($gone), 'created_at' => now(), 'updated_at' => now()],
            ['assignment_id' => $fine->id, 'lms_assignment_id' => '12', 'last_error' => null, 'created_at' => now(), 'updated_at' => now()]]);
        $this->assertEquals([$gone->id], CanvasAssignmentSync::missingInCanvasAssignmentIds($course));
        //relinked to another Canvas assignment: no longer flagged
        $gone->update(['lms_assignment_id' => '15']);
        $this->assertEquals([], CanvasAssignmentSync::missingInCanvasAssignmentIds($course));
    }
}
