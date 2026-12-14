<?php

namespace Tests\Feature;

use App\Assignment;
use App\Course;
use App\Enrollment;
use App\Question;
use App\Section;
use App\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Who may see a student's submission for a question (the submission array and its history), as the Open Grader
 * and the student's own question page ask for it.
 */
class SubmissionArrayPermissionsTest extends TestCase
{
    public function setup(): void
    {
        parent::setUp();
        $this->instructor = factory(User::class)->create(['role' => 2]);
        $this->course = factory(Course::class)->create(['user_id' => $this->instructor->id]);
        $this->section = factory(Section::class)->create(['course_id' => $this->course->id]);
        $this->student = factory(User::class)->create(['role' => 3]);
        $this->classmate = factory(User::class)->create(['role' => 3]);
        foreach ([$this->student, $this->classmate] as $student) {
            factory(Enrollment::class)->create(['user_id' => $student->id, 'section_id' => $this->section->id,
                'course_id' => $this->course->id]);
        }
        $this->grader = factory(User::class)->create(['role' => 4]);
        DB::table('graders')->insert(['user_id' => $this->grader->id, 'section_id' => $this->section->id,
            'created_at' => now(), 'updated_at' => now()]);
        $this->other_grader = factory(User::class)->create(['role' => 4]);

        $this->assignment = factory(Assignment::class)->create(['course_id' => $this->course->id]);
        $this->question = factory(Question::class)->create(['page_id' => 1]);
        DB::table('assignment_question')->insert(['assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id, 'points' => 10, 'order' => 1, 'open_ended_submission_type' => 'file']);
        $this->other_question = factory(Question::class)->create(['page_id' => 2]);
    }

    private function submissionArray(User $as, User $student, ?int $question_id = null, int $submission_history_id = 0)
    {
        $question_id = $question_id ?: $this->question->id;
        return $this->actingAs($as)->postJson("/api/submissions/submission-array/assignment/{$this->assignment->id}/question/$question_id",
            ['user_id' => $student->id, 'submission_history_id' => $submission_history_id]);
    }

    private function history(User $as, User $student)
    {
        return $this->actingAs($as)->postJson("/api/submission-history/assignment/{$this->assignment->id}/question/{$this->question->id}",
            ['user_id' => $student->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_grader_of_the_course_can_see_a_students_submission()
    {
        $this->submissionArray($this->grader, $this->student)->assertJson(['type' => 'success']);
        $this->history($this->grader, $this->student)->assertJson(['type' => 'success']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_grader_blocked_from_the_assignment_cannot()
    {
        DB::table('assignment_grader_access')->insert(['assignment_id' => $this->assignment->id,
            'user_id' => $this->grader->id, 'access_level' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->submissionArray($this->grader, $this->student)
            ->assertJson(['message' => 'You are not allowed to access that submission array.']);
        $this->history($this->grader, $this->student)
            ->assertJson(['message' => 'You are not allowed to access that submission array.']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_grader_of_another_course_cannot()
    {
        $this->submissionArray($this->other_grader, $this->student)
            ->assertJson(['message' => 'You are not allowed to access that submission array.']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_instructor_can_see_a_students_submission()
    {
        $this->submissionArray($this->instructor, $this->student)->assertJson(['type' => 'success']);
        $this->history($this->instructor, $this->student)->assertJson(['type' => 'success']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_student_can_see_their_own_submission()
    {
        $this->submissionArray($this->student, $this->student)->assertJson(['type' => 'success']);
        $this->history($this->student, $this->student)->assertJson(['type' => 'success']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_student_cannot_see_a_classmates_submission()
    {
        $this->submissionArray($this->student, $this->classmate)
            ->assertJson(['message' => 'You are not allowed to access that submission array.']);
        $this->history($this->student, $this->classmate)
            ->assertJson(['message' => 'You are not allowed to access that submission array.']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_question_must_be_in_the_assignment()
    {
        $this->submissionArray($this->grader, $this->student, $this->other_question->id)
            ->assertJson(['message' => 'That question is not in this assignment.']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_past_version_must_belong_to_that_submission()
    {
        DB::table('submissions')->insert(['user_id' => $this->student->id, 'assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id, 'submission' => '{}', 'score' => 0, 'submission_count' => 1,
            'answered_correctly_at_least_once' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $classmates_history_id = DB::table('submission_histories')->insertGetId(['user_id' => $this->classmate->id,
            'assignment_id' => $this->assignment->id, 'question_id' => $this->question->id, 'submission' => '{}',
            'created_at' => now(), 'updated_at' => now()]);
        $this->submissionArray($this->student, $this->student, null, $classmates_history_id)
            ->assertJson(['message' => 'That submission could not be found.']);
    }
}
