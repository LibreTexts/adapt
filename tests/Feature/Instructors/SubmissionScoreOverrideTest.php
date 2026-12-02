<?php

namespace Tests\Feature\Instructors;

use PHPUnit\Framework\Attributes\Test;
use App\Assignment;
use App\Course;
use App\Enrollment;
use App\Question;
use App\Section;
use App\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SubmissionScoreOverrideTest extends TestCase
{
    public function setup(): void
    {

        parent::setUp();
        $this->user = factory(User::class)->create();
        $this->student_user = factory(User::class)->create(['role' => 3]);
        $this->course = factory(Course::class)->create(['user_id' => $this->user->id]);
        $this->section = factory(Section::class)->create(['course_id' => $this->course->id]);

        $this->assignment = factory(Assignment::class)->create(['course_id' => $this->course->id]);
        $this->question = factory(Question::class)->create(['page_id' => 1695671]);
        $this->points = 10;
        DB::table('assignment_question')->insert([
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id,
            'open_ended_submission_type' => 'none',
            'order' => 1,
            'points' => $this->points
        ]);

        $this->student_user_2 = factory(User::class)->create(['role' => 3]);
        $this->section = factory(Section::class)->create(['course_id' => $this->course->id]);
        factory(Enrollment::class)->create([
            'user_id' => $this->student_user->id,
            'section_id' => $this->section->id,
            'course_id' => $this->course->id
        ]);

        $this->submission_score_override = [
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id,
            'student_user_id' => $this->student_user->id,
            'question_title' => 'Some Title',
            'first_last' => 'Some name',
            'score' => 5];
    }


    #[Test]
    public function question_must_be_in_assignment()
    {
        $this->submission_score_override['question_id'] = 23412123;
        $this->actingAs($this->user)->patchJson("/api/submission-score-overrides", $this->submission_score_override)
            ->assertJsonValidationErrors('score');
    }

    #[Test]
    public function student_must_be_in_course()
    {
        DB::table('enrollments')->delete();
        $this->actingAs($this->user)->patchJson("/api/submission-score-overrides", $this->submission_score_override)
            ->assertJson(['message' => 'That student is not enrolled in your course.']);
    }


    #[Test]
    public function instructor_of_another_course_cannot_override()
    {
        //co-instructors and graders of this course can (see GraderOverrideScoreTest); an unrelated instructor can't
        $user_2 = factory(User::class)->create();
        $this->actingAs($user_2)->patchJson("/api/submission-score-overrides", $this->submission_score_override)
            ->assertJson(['type' => 'error', 'message' => 'You are not allowed to change scores for this assignment.']);
        $this->assertDatabaseMissing('submission_score_overrides', ['user_id' => $this->student_user->id]);
    }

    #[Test]
    public function score_must_be_valid()
    {
        $this->submission_score_override['score'] = 500;
        $this->actingAs($this->user)->patchJson("/api/submission-score-overrides", $this->submission_score_override)
            ->assertJson(['errors' => ['score' => ["The question is only worth $this->points points."]]]);

    }

    #[Test]
    public function instructor_can_override_submission_score()
    {
        $this->actingAs($this->user)->patchJson("/api/submission-score-overrides", $this->submission_score_override)
            ->assertJson(['message' => 'The score for Some name on question Some Title has been updated.']);

    }
}
