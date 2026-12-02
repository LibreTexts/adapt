<?php

namespace Tests\Feature\Instructors;

use App\Assignment;
use App\Course;
use App\Enrollment;
use App\Grader;
use App\Question;
use App\Section;
use App\Traits\Test as TestHelpers;
use App\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The open grader showed a student's override from any question in the assignment on every question
 * ("submissions already have overridden scores that I did not input").
 */
class GraderOverrideScoreTest extends TestCase
{
    use TestHelpers;

    private $instructor;
    private $student;
    private $other_student;
    private $assignment;
    private $question_1;
    private $question_10;
    private $course;
    private $section;

    public function setUp(): void
    {
        parent::setUp();
        $this->instructor = factory(User::class)->create();
        $course = $this->course = factory(Course::class)->create(['user_id' => $this->instructor->id]);
        $section = $this->section = factory(Section::class)->create(['course_id' => $course->id]);
        $this->student = factory(User::class)->create(['role' => 3, 'first_name' => 'Valentine', 'last_name' => 'Lee']);
        $this->other_student = factory(User::class)->create(['role' => 3]);
        foreach ([$this->student, $this->other_student] as $student) {
            factory(Enrollment::class)->create(['user_id' => $student->id, 'section_id' => $section->id, 'course_id' => $course->id]);
        }
        $this->assignment = factory(Assignment::class)->create(['course_id' => $course->id]);
        $this->question_1 = factory(Question::class)->create(['technology' => 'text', 'technology_iframe' => '']);
        $this->question_10 = factory(Question::class)->create(['technology' => 'text', 'technology_iframe' => '']);
        foreach ([$this->question_1, $this->question_10] as $order => $question) {
            DB::table('assignment_question')->insert([
                'assignment_id' => $this->assignment->id,
                'question_id' => $question->id,
                'open_ended_submission_type' => 'file',
                'order' => $order + 1,
                'points' => 10]);
        }
        foreach ([$this->student, $this->other_student] as $student) {
            $this->assignUserToAssignment($this->assignment->id, 'course', $course->id, $student->id);
        }
    }

    private function override(User $student, Question $question, string $score): void
    {
        DB::table('submission_score_overrides')->insert([
            'user_id' => $student->id,
            'assignment_id' => $this->assignment->id,
            'question_id' => $question->id,
            'score' => $score,
            'created_at' => now(),
            'updated_at' => now()]);
    }

    private function overrideShownInGrader(Question $question, User $student)
    {
        $grading = $this->actingAs($this->instructor)
            ->getJson("/api/grading/{$this->assignment->id}/$question->id/0/allStudents")
            ->assertJson(['type' => 'success'])
            ->json('grading');
        foreach ($grading as $student_grading) {
            if ($student_grading['student']['user_id'] === $student->id) {
                return $student_grading['submission_score_override'];
            }
        }
        $this->fail("No grading entry for student $student->id");
    }

    #[Test]
    public function an_override_on_one_question_is_not_shown_on_another()
    {
        $this->override($this->student, $this->question_1, '10');
        $this->assertNull($this->overrideShownInGrader($this->question_10, $this->student));
        $this->assertEquals('10', $this->overrideShownInGrader($this->question_1, $this->student));
    }

    #[Test]
    public function each_question_shows_its_own_override()
    {
        $this->override($this->student, $this->question_1, '7');
        $this->override($this->student, $this->question_10, '3');
        $this->assertEquals('7', $this->overrideShownInGrader($this->question_1, $this->student));
        $this->assertEquals('3', $this->overrideShownInGrader($this->question_10, $this->student));
    }

    #[Test]
    public function an_override_for_one_student_is_not_shown_for_another()
    {
        $this->override($this->student, $this->question_10, '4');
        $this->assertNull($this->overrideShownInGrader($this->question_10, $this->other_student));
    }

    /************************ who can change a question's score ************************/

    private function changeScore(User $user, User $student, string $score = '6')
    {
        return $this->actingAs($user)->patchJson('/api/submission-score-overrides', [
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->question_10->id,
            'student_user_id' => $student->id,
            'first_last' => 'Valentine Lee',
            'question_title' => 'Question #2',
            'score' => $score]);
    }

    private function overrideSaved(): ?string
    {
        return DB::table('submission_score_overrides')
            ->where('assignment_id', $this->assignment->id)
            ->where('question_id', $this->question_10->id)
            ->where('user_id', $this->student->id)
            ->value('score');
    }

    private function grader(): User
    {
        $grader = factory(User::class)->create(['role' => 4]);
        Grader::create(['user_id' => $grader->id, 'section_id' => $this->section->id]);
        return $grader;
    }

    #[Test]
    public function the_instructor_can_change_a_question_score()
    {
        $this->changeScore($this->instructor, $this->student)->assertJson(['type' => 'success']);
        $this->assertEquals('6', $this->overrideSaved());
    }

    #[Test]
    public function a_co_instructor_can_change_a_question_score()
    {
        $co_instructor = factory(User::class)->create();
        DB::table('co_instructors')->insert([
            'course_id' => $this->course->id,
            'user_id' => $co_instructor->id,
            'status' => 'accepted',
            'created_at' => now(),
            'updated_at' => now()]);
        $this->changeScore($co_instructor, $this->student)->assertJson(['type' => 'success']);
        $this->assertEquals('6', $this->overrideSaved());
    }

    #[Test]
    public function a_grader_of_the_course_can_change_a_question_score()
    {
        $this->changeScore($this->grader(), $this->student)->assertJson(['type' => 'success']);
        $this->assertEquals('6', $this->overrideSaved());
    }

    #[Test]
    public function a_grader_blocked_from_the_assignment_cannot()
    {
        $grader = $this->grader();
        DB::table('assignment_grader_access')->insert([
            'assignment_id' => $this->assignment->id,
            'user_id' => $grader->id,
            'access_level' => 0,
            'created_at' => now(),
            'updated_at' => now()]);
        $this->changeScore($grader, $this->student)
            ->assertJson(['type' => 'error', 'message' => 'You are not allowed to change scores for this assignment.']);
        $this->assertNull($this->overrideSaved());
    }

    #[Test]
    public function a_grader_or_instructor_of_another_course_cannot()
    {
        $other_instructor = factory(User::class)->create();
        $other_course = factory(Course::class)->create(['user_id' => $other_instructor->id]);
        $other_section = factory(Section::class)->create(['course_id' => $other_course->id]);
        $other_grader = factory(User::class)->create(['role' => 4]);
        Grader::create(['user_id' => $other_grader->id, 'section_id' => $other_section->id]);
        foreach ([$other_grader, $other_instructor] as $user) {
            $this->changeScore($user, $this->student)
                ->assertJson(['type' => 'error', 'message' => 'You are not allowed to change scores for this assignment.']);
        }
        $this->assertNull($this->overrideSaved());
    }

    #[Test]
    public function a_student_cannot()
    {
        $this->changeScore($this->other_student, $this->student)->assertJson(['type' => 'error']);
        $this->assertNull($this->overrideSaved());
    }

    #[Test]
    public function the_student_must_be_in_the_course()
    {
        $outsider = factory(User::class)->create(['role' => 3]);
        $this->changeScore($this->grader(), $outsider)
            ->assertJson(['type' => 'error', 'message' => 'That student is not enrolled in your course.']);
    }

    /************************ who entered it ************************/

    private function enteredBy(): ?int
    {
        $entered_by = DB::table('submission_score_overrides')
            ->where('assignment_id', $this->assignment->id)
            ->where('question_id', $this->question_10->id)
            ->where('user_id', $this->student->id)
            ->value('entered_by_user_id');
        return $entered_by === null ? null : (int)$entered_by;
    }

    #[Test]
    public function the_person_who_enters_an_override_is_recorded()
    {
        $grader = $this->grader();
        $this->changeScore($grader, $this->student)->assertJson(['type' => 'success']);
        $this->assertSame($grader->id, $this->enteredBy());
        //the student stays in user_id
        $this->assertEquals('6', $this->overrideSaved());
    }

    #[Test]
    public function changing_an_override_records_who_changed_it_last()
    {
        $grader = $this->grader();
        $this->changeScore($grader, $this->student, '6')->assertJson(['type' => 'success']);
        $this->changeScore($this->instructor, $this->student, '8')->assertJson(['type' => 'success']);
        $this->assertSame($this->instructor->id, $this->enteredBy());
        $this->assertEquals('8', $this->overrideSaved());
    }

    #[Test]
    public function overrides_entered_before_this_change_have_no_one_recorded()
    {
        $this->override($this->student, $this->question_10, '5');
        $this->assertNull($this->enteredBy());
        $this->assertEquals('5', $this->overrideShownInGrader($this->question_10, $this->student));
    }

    /************************ removing an override ************************/

    private function removeOverride(User $user, User $student)
    {
        return $this->actingAs($user)
            ->deleteJson("/api/submission-score-overrides/{$this->assignment->id}/{$this->question_10->id}/$student->id");
    }

    private function rubricScoreAndOverride(): void
    {
        //the student's own (rubric) score is 5; the override of 10 replaces it
        DB::table('submission_files')->insert([
            'type' => 'q',
            'user_id' => $this->student->id,
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->question_10->id,
            'submission' => 'fake_1.pdf',
            'original_filename' => 'orig_fake_1.pdf',
            'date_submitted' => now(),
            'score' => 5,
            'created_at' => now(),
            'updated_at' => now()]);
        $this->changeScore($this->instructor, $this->student, '10')->assertJson(['type' => 'success']);
    }

    private function assignmentTotal(): float
    {
        return (float)DB::table('scores')
            ->where('assignment_id', $this->assignment->id)
            ->where('user_id', $this->student->id)
            ->value('score');
    }

    #[Test]
    public function a_grader_can_remove_an_override_and_the_rubric_score_counts_again()
    {
        $this->rubricScoreAndOverride();
        $this->assertEquals(10, $this->assignmentTotal());

        $this->removeOverride($this->grader(), $this->student)
            ->assertJson(['type' => 'success', 'message' => 'The override for Valentine Lee has been removed.']);
        $this->assertNull($this->overrideSaved());
        $this->assertEquals(5, $this->assignmentTotal());
        $this->assertNull($this->overrideShownInGrader($this->question_10, $this->student));
    }

    #[Test]
    public function removing_one_override_leaves_the_students_other_overrides()
    {
        $this->override($this->student, $this->question_1, '7');
        $this->rubricScoreAndOverride();
        $this->removeOverride($this->instructor, $this->student)->assertJson(['type' => 'success']);
        $this->assertEquals('7', $this->overrideShownInGrader($this->question_1, $this->student));
    }

    #[Test]
    public function a_blocked_grader_or_another_courses_instructor_cannot_remove_an_override()
    {
        $this->rubricScoreAndOverride();
        $blocked_grader = $this->grader();
        DB::table('assignment_grader_access')->insert([
            'assignment_id' => $this->assignment->id,
            'user_id' => $blocked_grader->id,
            'access_level' => 0,
            'created_at' => now(),
            'updated_at' => now()]);
        foreach ([$blocked_grader, factory(User::class)->create()] as $user) {
            $this->removeOverride($user, $this->student)
                ->assertJson(['type' => 'error', 'message' => 'You are not allowed to change scores for this assignment.']);
        }
        $this->assertEquals('10', $this->overrideSaved());
    }

    #[Test]
    public function removing_an_override_that_is_not_there_is_harmless()
    {
        $this->removeOverride($this->instructor, $this->student)->assertJson(['type' => 'success']);
        $this->assertNull($this->overrideSaved());
    }
}
