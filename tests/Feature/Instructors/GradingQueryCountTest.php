<?php

namespace Tests\Feature\Instructors;

use App\Assignment;
use App\Course;
use App\Enrollment;
use App\Question;
use App\Section;
use App\Traits\Test as TestHelpers;
use App\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The open grader loads a whole class for a question at once. Its number of database queries must not grow with the
 * number of students: with a database over a tunnel, every query is a round trip, and a query per student made a
 * class of about a hundred take over a minute.
 */
class GradingQueryCountTest extends TestCase
{
    use TestHelpers;

    private function queriesForAClassOf(int $number_of_students): int
    {
        $instructor = factory(User::class)->create();
        $course = factory(Course::class)->create(['user_id' => $instructor->id]);
        $section = factory(Section::class)->create(['course_id' => $course->id]);
        $assignment = factory(Assignment::class)->create(['course_id' => $course->id,
            'late_policy' => 'deduction',
            'late_deduction_percent' => 10,
            'late_deduction_application_period' => 'once',
            'number_of_allowed_attempts_penalty' => 10,
            'hint_penalty' => 15]);
        $qti = ['questionType' => 'multiple_choice', 'prompt' => '<p>Pick one</p>',
            'simpleChoice' => [['identifier' => 'a', 'value' => 'A', 'correctResponse' => true],
                ['identifier' => 'b', 'value' => 'B', 'correctResponse' => false]]];
        $question = factory(Question::class)->create(['technology' => 'qti',
            'qti_json' => json_encode($qti),
            'qti_json_type' => 'multiple_choice',
            'technology_iframe' => '']);
        DB::table('assignment_question')->insert(['assignment_id' => $assignment->id, 'question_id' => $question->id,
            'open_ended_submission_type' => 'file', 'order' => 1, 'points' => 10]);
        for ($i = 0; $i < $number_of_students; $i++) {
            $student = factory(User::class)->create(['role' => 3]);
            factory(Enrollment::class)->create(['user_id' => $student->id, 'section_id' => $section->id, 'course_id' => $course->id]);
            $this->assignUserToAssignment($assignment->id, 'course', $course->id, $student->id);
            DB::table('submission_files')->insert(['type' => 'q', 'user_id' => $student->id,
                'assignment_id' => $assignment->id, 'question_id' => $question->id, 'submission' => 'fake_1.pdf',
                'original_filename' => 'orig_fake_1.pdf', 'date_submitted' => now(), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('submissions')->insert(['user_id' => $student->id, 'assignment_id' => $assignment->id,
                'question_id' => $question->id, 'submission' => json_encode(['question' => $qti, 'student_response' => 'a']),
                'score' => 10, 'submission_count' => 2, 'answered_correctly_at_least_once' => 1,
                'created_at' => now(), 'updated_at' => now()]);
            DB::table('shown_hints')->insert(['user_id' => $student->id, 'assignment_id' => $assignment->id,
                'question_id' => $question->id, 'created_at' => now(), 'updated_at' => now()]);
        }
        // late, so late penalties are worked out too
        DB::table('assign_to_timings')->where('assignment_id', $assignment->id)->update(['due' => now()->subDays(3)]);

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $grading = $this->actingAs($instructor)
            ->getJson("/api/grading/{$assignment->id}/{$question->id}/0/allStudents")
            ->assertJson(['type' => 'success'])
            ->json('grading');
        $this->assertCount($number_of_students, $grading);
        // the penalties are still worked out for each student: late, attempts, hint
        $this->assertEquals([10, 10, 15], array_column($grading[0]['penalties'], 'percent'));
        return $queries;
    }

    #[Test]
    public function the_open_graders_queries_do_not_grow_with_the_class()
    {
        $this->assertEquals($this->queriesForAClassOf(5), $this->queriesForAClassOf(25));
    }
}
