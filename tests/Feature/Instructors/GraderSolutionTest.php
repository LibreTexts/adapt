<?php

namespace Tests\Feature\Instructors;

use App\Assignment;
use App\Course;
use App\Enrollment;
use App\Grader;
use App\Question;
use App\Section;
use App\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The open grader shows the question's solution in a side card. Solutions come from
 * /api/assignments/{assignment}/get-info-for-grading, which only the course's instructors and graders may read.
 */
class GraderSolutionTest extends TestCase
{
    private $instructor;
    private $grader;
    private $student;
    private $course;
    private $section;
    private $assignment;
    private $question;

    public function setUp(): void
    {
        parent::setUp();
        $this->instructor = factory(User::class)->create();
        $this->course = factory(Course::class)->create(['user_id' => $this->instructor->id]);
        $this->section = factory(Section::class)->create(['course_id' => $this->course->id]);
        $this->student = factory(User::class)->create(['role' => 3]);
        factory(Enrollment::class)->create([
            'user_id' => $this->student->id,
            'section_id' => $this->section->id,
            'course_id' => $this->course->id
        ]);
        $this->grader = factory(User::class)->create(['role' => 4]);
        Grader::create(['user_id' => $this->grader->id, 'section_id' => $this->section->id]);

        $this->assignment = factory(Assignment::class)->create(['course_id' => $this->course->id]);
        $this->question = factory(Question::class)->create([
            'technology' => 'text',
            'technology_iframe' => '',
            'solution_html' => '<p>The secret solution</p>']);
        DB::table('assignment_question')->insert([
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id,
            'points' => 10,
            'order' => 1,
            'open_ended_submission_type' => 'file'
        ]);
    }

    private function solutionFor(User $user): array
    {
        $questions = $this->actingAs($user)
            ->getJson("/api/assignments/{$this->assignment->id}/get-info-for-grading")
            ->assertJson(['type' => 'success'])
            ->json('questions');
        return $questions[0]['solution'];
    }

    private function uploadSolution(string $type, string $file, string $original_filename, ?int $user_id = null): void
    {
        DB::table('solutions')->insert([
            'type' => $type,
            'question_id' => $this->question->id,
            'user_id' => $user_id ?: $this->instructor->id,
            'file' => $file,
            'original_filename' => $original_filename,
            'text' => 'Some notes about the solution',
            'created_at' => now(),
            'updated_at' => now()
        ]);
    }

    /************************ who can see solutions ************************/

    #[Test]
    public function instructor_gets_the_solution()
    {
        $solution = $this->solutionFor($this->instructor);
        $this->assertEquals('html', $solution['solution_type']);
        $this->assertStringContainsString('The secret solution', $solution['solution_html']);
    }

    #[Test]
    public function grader_of_the_course_gets_the_solution()
    {
        $solution = $this->solutionFor($this->grader);
        $this->assertStringContainsString('The secret solution', $solution['solution_html']);
    }

    #[Test]
    public function enrolled_student_cannot_get_the_solution()
    {
        $response = $this->actingAs($this->student)
            ->getJson("/api/assignments/{$this->assignment->id}/get-info-for-grading")
            ->assertJson(['type' => 'error', 'message' => 'You are not allowed to access these submissions for grading.']);
        $this->assertStringNotContainsString('The secret solution', $response->getContent());
    }

    #[Test]
    public function student_outside_the_course_cannot_get_the_solution()
    {
        $outsider = factory(User::class)->create(['role' => 3]);
        $response = $this->actingAs($outsider)
            ->getJson("/api/assignments/{$this->assignment->id}/get-info-for-grading")
            ->assertJson(['type' => 'error']);
        $this->assertStringNotContainsString('The secret solution', $response->getContent());
    }

    #[Test]
    public function another_instructor_cannot_get_the_solution()
    {
        $other_instructor = factory(User::class)->create();
        $this->actingAs($other_instructor)
            ->getJson("/api/assignments/{$this->assignment->id}/get-info-for-grading")
            ->assertJson(['type' => 'error']);
    }

    #[Test]
    public function grader_of_another_course_cannot_get_the_solution()
    {
        $other_course = factory(Course::class)->create(['user_id' => $this->instructor->id]);
        $other_section = factory(Section::class)->create(['course_id' => $other_course->id]);
        $other_grader = factory(User::class)->create(['role' => 4]);
        Grader::create(['user_id' => $other_grader->id, 'section_id' => $other_section->id]);
        $this->actingAs($other_grader)
            ->getJson("/api/assignments/{$this->assignment->id}/get-info-for-grading")
            ->assertJson(['type' => 'error']);
    }

    /************************ what the side card gets ************************/

    #[Test]
    public function uploaded_pdf_solution_is_identified_as_a_file()
    {
        $this->uploadSolution('q', 'abc123.pdf', 'answer-key.pdf');
        $solution = $this->solutionFor($this->instructor);
        $this->assertEquals('q', $solution['solution_type']);
        $this->assertEquals('q', $solution['uploaded_solution_type']);
        $this->assertEquals('answer-key.pdf', $solution['original_filename']);
        $this->assertEquals('Some notes about the solution', $solution['solution_text']);
        $this->assertStringContainsString("solutions/{$this->instructor->id}/abc123.pdf", $solution['solution_file_url']);
    }

    #[Test]
    public function uploaded_audio_solution_is_identified_as_audio()
    {
        $this->uploadSolution('audio', 'abc123.mpga', 'explanation.mp3');
        $solution = $this->solutionFor($this->instructor);
        $this->assertEquals('q', $solution['solution_type']);
        $this->assertEquals('audio', $solution['uploaded_solution_type']);
        $this->assertEquals('explanation.mp3', $solution['original_filename']);
    }

    #[Test]
    public function only_the_course_instructors_uploaded_solution_is_used()
    {
        $other_instructor = factory(User::class)->create();
        $this->uploadSolution('q', 'not-mine.pdf', 'not-mine.pdf', $other_instructor->id);
        $solution = $this->solutionFor($this->instructor);
        $this->assertNull($solution['uploaded_solution_type']);
        $this->assertNull($solution['original_filename']);
        $this->assertEquals('html', $solution['solution_type']);
    }

    #[Test]
    public function question_with_no_solution_has_no_solution_type()
    {
        $this->question->solution_html = null;
        $this->question->answer_html = null;
        $this->question->save();
        $solution = $this->solutionFor($this->instructor);
        $this->assertNull($solution['solution_type']);
        $this->assertNull($solution['uploaded_solution_type']);
    }

    #[Test]
    public function native_question_without_a_written_solution_sends_its_correct_answer()
    {
        //the side card shows this answer inline (QtiJsonQuestionViewer with show-qti-answer)
        $this->question->technology = 'qti';
        $this->question->solution_html = null;
        $this->question->answer_html = null;
        $this->question->qti_json = '{"prompt":"<p>Pick one</p>","simpleChoice":[{"identifier":"5416","value":"Right","correctResponse":true},{"identifier":"2455","value":"Wrong","correctResponse":false}],"questionType":"multiple_choice"}';
        $this->question->save();
        $solution = $this->solutionFor($this->instructor);
        $this->assertNull($solution['solution_type']);
        $answer = json_decode($solution['qti_answer_json'], true);
        $this->assertEquals('multiple_choice', $answer['questionType']);
        $this->assertEquals('5416', $answer['studentResponse']);
    }

    #[Test]
    public function native_question_with_a_written_solution_uses_the_written_solution()
    {
        $this->question->technology = 'qti';
        $this->question->qti_json = '{"prompt":"<p>Pick one</p>","simpleChoice":[{"identifier":"5416","value":"Right","correctResponse":true}],"questionType":"multiple_choice"}';
        $this->question->save();
        $solution = $this->solutionFor($this->instructor);
        $this->assertEquals('html', $solution['solution_type']);
        $this->assertSame('', $solution['qti_answer_json']);
    }

    #[Test]
    public function answer_html_is_used_when_there_is_no_solution_html()
    {
        $this->question->solution_html = null;
        $this->question->answer_html = '<p>The answer</p>';
        $this->question->save();
        $solution = $this->solutionFor($this->instructor);
        $this->assertEquals('html', $solution['solution_type']);
        $this->assertStringContainsString('The answer', $solution['solution_html']);
    }
}
