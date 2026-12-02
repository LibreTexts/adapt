<?php

namespace Tests\Feature\Instructors;

use App\Assignment;
use App\BetaCourse;
use App\Course;
use App\Section;
use App\Traits\Test as TestHelpers;
use App\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * External assignments never have questions, so cloning or importing one is always just its properties:
 * the windows hide the question options, the server ignores a request for questions, and the
 * success messages don't tell the instructor to add questions.
 */
class ExternalAssignmentCloneImportTest extends TestCase
{
    use TestHelpers;

    private $instructor;
    private $course;
    private $other_course;
    private $external;
    private $regular;

    public function setUp(): void
    {
        parent::setUp();
        $this->instructor = factory(User::class)->create();
        $this->course = factory(Course::class)->create(['user_id' => $this->instructor->id]);
        factory(Section::class)->create(['course_id' => $this->course->id]);
        $this->other_course = factory(Course::class)->create(['user_id' => $this->instructor->id]);
        factory(Section::class)->create(['course_id' => $this->other_course->id]);
        $this->external = factory(Assignment::class)->create([
            'course_id' => $this->course->id,
            'name' => 'Midterm 1',
            'source' => 'x',
            'external_source_points' => 100]);
        $this->regular = factory(Assignment::class)->create([
            'course_id' => $this->course->id,
            'name' => 'Weekly 1',
            'source' => 'a']);
        foreach ([$this->external, $this->regular] as $assignment) {
            $this->assignUserToAssignment($assignment->id, 'course', $this->course->id);
        }
    }

    private function questionLookup(Assignment $assignment): array
    {
        return $this->actingAs($this->instructor)
            ->getJson("/api/assignment-sync-question/discuss-it-clicker-or-open-ended-questions-by-course-or-assignment/assignment/$assignment->id")
            ->assertJson(['type' => 'success'])
            ->json();
    }

    private function cloneAssignment(Assignment $assignment, string $level): array
    {
        return $this->actingAs($this->instructor)
            ->postJson("/api/assignments/$assignment->id/create-assignment-from-template",
                ['level' => $level, 'assign_to_groups' => 1])
            ->json();
    }

    private function importToOtherCourse(Assignment $assignment, string $level): array
    {
        return $this->actingAs($this->instructor)
            ->postJson("/api/assignments/import/$assignment->id/to/{$this->other_course->id}", ['level' => $level])
            ->json();
    }

    #[Test]
    public function the_clone_and_import_windows_are_told_whether_the_assignment_is_external()
    {
        $this->assertTrue($this->questionLookup($this->external)['is_external']);
        $this->assertFalse($this->questionLookup($this->regular)['is_external']);
    }

    #[Test]
    public function cloning_an_external_assignment_copies_its_properties_without_asking_for_questions()
    {
        foreach (['properties_and_questions', 'properties_and_not_questions'] as $level) {
            $response = $this->cloneAssignment($this->external, $level);
            $this->assertEquals('success', $response['type'], $level);
            $this->assertStringContainsString("Don't forget to update the assignment's dates.", $response['message']);
            $this->assertStringNotContainsString('add questions', $response['message']);
        }
        $copies = Assignment::where('course_id', $this->course->id)->where('name', 'Midterm 1 copy')->get();
        $this->assertCount(2, $copies);
        foreach ($copies as $copy) {
            $this->assertEquals('x', $copy->source);
            $this->assertEquals(100, (int)$copy->external_source_points);
        }
    }

    #[Test]
    public function cloning_an_external_assignment_in_an_alpha_course_is_not_refused()
    {
        $this->course->alpha = 1;
        $this->course->save();
        BetaCourse::insert(['alpha_course_id' => $this->course->id, 'id' => $this->other_course->id]);
        //the window sends whatever level it last had; for a regular assignment this is refused
        $this->assertEquals('Since this is an Alpha course, please select "Just Properties".',
            $this->cloneAssignment($this->regular, 'properties_and_questions')['message']);
        $this->assertEquals('success', $this->cloneAssignment($this->external, 'properties_and_questions')['type']);
    }

    #[Test]
    public function cloning_a_regular_assignment_still_reminds_the_instructor_to_add_questions()
    {
        $response = $this->cloneAssignment($this->regular, 'properties_and_not_questions');
        $this->assertEquals('success', $response['type']);
        $this->assertStringContainsString("Don't forget to add questions and update the assignment's dates.", $response['message']);
    }

    #[Test]
    public function importing_an_external_assignment_says_it_was_imported_without_mentioning_questions()
    {
        foreach (['properties_and_questions', 'properties_and_not_questions'] as $level) {
            $response = $this->importToOtherCourse($this->external, $level);
            $this->assertEquals('success', $response['type'], $level);
            $this->assertStringContainsString('<strong>Midterm 1 Import</strong> has been imported.', $response['message']);
            $this->assertStringNotContainsString('questions', $response['message']);
        }
        $imported = Assignment::where('course_id', $this->other_course->id)->where('name', 'Midterm 1 Import')->get();
        $this->assertCount(2, $imported);
        $this->assertEquals(['x'], $imported->pluck('source')->unique()->values()->all());
    }

    #[Test]
    public function importing_a_regular_assignment_keeps_its_messages()
    {
        $this->assertStringContainsString('has been imported without its questions',
            $this->importToOtherCourse($this->regular, 'properties_and_not_questions')['message']);
        $this->assertStringContainsString('and its questions have been imported',
            $this->importToOtherCourse($this->regular, 'properties_and_questions')['message']);
    }

    #[Test]
    public function importing_still_requires_a_valid_level_for_regular_assignments()
    {
        $this->assertStringContainsString("You should either choose",
            $this->importToOtherCourse($this->regular, 'everything')['message']);
        $this->assertEquals(0, DB::table('assignments')->where('course_id', $this->other_course->id)->count());
    }
}
