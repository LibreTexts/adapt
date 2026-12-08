<?php

namespace Tests\Feature\Instructors;

use App\Assignment;
use App\Course;
use App\Enrollment;
use App\JWE;
use App\Question;
use App\Section;
use App\Traits\Test as TestHelpers;
use App\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * In the open grader, every student's WeBWorK or iMathAS problem must be that problem with that student's seed.
 * Building a student's problem changes the question's iframe (Question::getTechnologySrcAndProblemJWT), so each
 * student has to start from an unchanged question: otherwise the next student's problem loses its file.
 */
class GradingWebworkProblemsTest extends TestCase
{
    use TestHelpers;

    private $instructor;
    private $assignment;
    private $question;
    private $students = [];

    private function setUpQuestion(string $technology, string $iframe, string $technology_id): void
    {
        $this->instructor = factory(User::class)->create();
        $course = factory(Course::class)->create(['user_id' => $this->instructor->id]);
        $section = factory(Section::class)->create(['course_id' => $course->id]);
        //algorithmic, so each student gets a seed of their own
        $this->assignment = factory(Assignment::class)->create(['course_id' => $course->id, 'algorithmic' => 1]);
        $this->question = factory(Question::class)->create(['technology' => $technology,
            'technology_iframe' => $iframe,
            'technology_id' => $technology_id,
            'qti_json' => null]);
        DB::table('assignment_question')->insert(['assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id, 'open_ended_submission_type' => '0', 'order' => 1, 'points' => 10]);
        for ($i = 0; $i < 5; $i++) {
            $student = factory(User::class)->create(['role' => 3]);
            factory(Enrollment::class)->create(['user_id' => $student->id, 'section_id' => $section->id, 'course_id' => $course->id]);
            $this->assignUserToAssignment($this->assignment->id, 'course', $course->id, $student->id);
            $this->students[] = $student;
        }
    }

    /**
     * What each student's problem is built from: the claims inside its problemJWT, by student
     */
    private function problemClaimsByStudent(): array
    {
        $headers = ['Accept' => 'application/json',
            'AUTHORIZATION' => 'Bearer ' . \Tymon\JWTAuth\Facades\JWTAuth::fromUser($this->instructor)];
        $grading = $this->actingAs($this->instructor)
            ->getJson("/api/grading/{$this->assignment->id}/{$this->question->id}/0/allStudents", $headers)
            ->assertJson(['type' => 'success'])
            ->json('grading');
        $this->assertCount(count($this->students), $grading);
        $jwe = new JWE();
        $claims_by_student = [];
        foreach ($grading as $student_grading) {
            $this->assertEquals(1, preg_match('/problemJWT=([^&"]+)/', $student_grading['technology_iframe'], $match));
            $claims_by_student[$student_grading['student']['user_id']] = json_decode($jwe->decrypt($match[1], 'webwork'), true);
        }
        return $claims_by_student;
    }

    private function seedsByStudent(): array
    {
        return DB::table('seeds')
            ->where('assignment_id', $this->assignment->id)
            ->where('question_id', $this->question->id)
            ->pluck('seed', 'user_id')
            ->all();
    }

    #[Test]
    public function every_students_webwork_problem_has_its_file_and_that_students_seed()
    {
        $this->setUpQuestion('webwork',
            '<iframe class="webwork_problem" src="https://webwork.libretexts.org/webwork2/html2xml?answersSubmitted=0&sourceFilePath=Library/Rochester/setAlgebra1/ur_ab_1_3.pg&problemSeed=1234567" width="100%"></iframe>',
            'Library/Rochester/setAlgebra1/ur_ab_1_3.pg');
        $claims_by_student = $this->problemClaimsByStudent();
        $seeds = $this->seedsByStudent();
        $this->assertCount(count($this->students), $seeds);
        foreach ($claims_by_student as $user_id => $claims) {
            $this->assertEquals('Library/Rochester/setAlgebra1/ur_ab_1_3.pg', $claims['webwork']['sourceFilePath']);
            $this->assertEquals((string)$seeds[$user_id], (string)$claims['webwork']['problemSeed']);
        }
    }

    #[Test]
    public function every_students_imathas_problem_has_its_id_and_that_students_seed()
    {
        $this->setUpQuestion('imathas',
            '<iframe src="https://imathas.libretexts.org/imathas/embedq2.php?id=987654" width="100%"></iframe>',
            '987654');
        $claims_by_student = $this->problemClaimsByStudent();
        $seeds = $this->seedsByStudent();
        foreach ($claims_by_student as $user_id => $claims) {
            $this->assertEquals('987654', $claims['imathas']['id']);
            $this->assertEquals((string)$seeds[$user_id], (string)$claims['imathas']['seed']);
        }
    }

    #[Test]
    public function a_seed_saved_earlier_is_kept()
    {
        $this->setUpQuestion('webwork',
            '<iframe class="webwork_problem" src="https://webwork.libretexts.org/webwork2/html2xml?sourceFilePath=Library/Rochester/setAlgebra1/ur_ab_1_3.pg" width="100%"></iframe>',
            'Library/Rochester/setAlgebra1/ur_ab_1_3.pg');
        DB::table('seeds')->insert(['assignment_id' => $this->assignment->id, 'question_id' => $this->question->id,
            'user_id' => $this->students[2]->id, 'seed' => '424242', 'created_at' => now(), 'updated_at' => now()]);
        $claims_by_student = $this->problemClaimsByStudent();
        $this->assertEquals('424242', (string)$claims_by_student[$this->students[2]->id]['webwork']['problemSeed']);
        $this->assertEquals(count($this->students), DB::table('seeds')->where('assignment_id', $this->assignment->id)->count());
    }
}
