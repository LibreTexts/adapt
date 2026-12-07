<?php

namespace Tests\Feature;

use App\Assignment;
use App\Course;
use App\Enrollment;
use App\Question;
use App\Section;
use App\Traits\Test;
use App\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test as TestAttribute;
use Tests\TestCase;

/**
 * In Student View (the course's fake student), a randomized assignment shows the questions a student would get,
 * unless the instructor asks to see all of them.
 */
class RandomizedStudentViewTest extends TestCase
{
    use Test;

    public function setup(): void
    {
        parent::setUp();
        $this->instructor = factory(User::class)->create();
        $this->course = factory(Course::class)->create(['user_id' => $this->instructor->id]);
        $this->section = factory(Section::class)->create(['course_id' => $this->course->id]);
        $this->assignment = factory(Assignment::class)->create(['course_id' => $this->course->id]);
        foreach (range(1, 5) as $order) {
            $question = factory(Question::class)->create(['page_id' => 1000 + $order]);
            DB::table('assignment_question')->insert([
                'assignment_id' => $this->assignment->id,
                'question_id' => $question->id,
                'points' => 10,
                'order' => $order,
                'open_ended_submission_type' => 'file'
            ]);
        }
        $this->assignment->number_of_randomized_assessments = 2;
        $this->assignment->save();

        $this->fake_student = $this->enrolledStudent(['fake_student' => 1]);
        $this->student_user = $this->enrolledStudent(['fake_student' => 0]);
    }

    private function enrolledStudent(array $attributes): User
    {
        $student = factory(User::class)->create(array_merge(['role' => 3], $attributes));
        factory(Enrollment::class)->create([
            'user_id' => $student->id,
            'section_id' => $this->section->id,
            'course_id' => $this->course->id
        ]);
        $this->assignUserToAssignment($this->assignment->id, 'course', $this->course->id, $student->id);
        return $student;
    }

    private function viewQuestions(User $user, string $query = '')
    {
        $headers = ['Accept' => 'application/json',
            'AUTHORIZATION' => 'Bearer ' . \Tymon\JWTAuth\Facades\JWTAuth::fromUser($user)];
        return $this->actingAs($user)
            ->getJson("/api/assignments/{$this->assignment->id}/questions/view$query", $headers)
            ->assertJson(['type' => 'success']);
    }

    #[TestAttribute]
    public function student_view_shows_the_number_of_questions_a_student_gets()
    {
        $response = $this->viewQuestions($this->fake_student);
        $this->assertCount(2, $response['questions']);
        $this->assertEquals(['number_chosen' => 2, 'number_in_assignment' => 5, 'showing_all' => false],
            $response['randomized_questions']);
    }

    #[TestAttribute]
    public function student_view_keeps_the_same_questions_each_visit()
    {
        $first = collect($this->viewQuestions($this->fake_student)['questions'])->pluck('id')->sort()->values()->all();
        $second = collect($this->viewQuestions($this->fake_student)['questions'])->pluck('id')->sort()->values()->all();
        $this->assertEquals($first, $second);
    }

    #[TestAttribute]
    public function the_instructor_can_see_all_questions_in_student_view()
    {
        $response = $this->viewQuestions($this->fake_student, '?show_all_randomized_questions=1');
        $this->assertCount(5, $response['questions']);
        $this->assertTrue($response['randomized_questions']['showing_all']);
    }

    #[TestAttribute]
    public function a_real_student_cannot_ask_for_all_questions()
    {
        $response = $this->viewQuestions($this->student_user, '?show_all_randomized_questions=1');
        $this->assertCount(2, $response['questions']);
        $this->assertFalse($response['randomized_questions']['showing_all']);
    }

    #[TestAttribute]
    public function assignments_that_are_not_randomized_are_unchanged()
    {
        $this->assignment->number_of_randomized_assessments = null;
        $this->assignment->save();
        $response = $this->viewQuestions($this->fake_student);
        $this->assertCount(5, $response['questions']);
        $this->assertNull($response['randomized_questions']);
    }
}
