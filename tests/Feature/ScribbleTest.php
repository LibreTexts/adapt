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
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test as TestAttribute;
use Tests\TestCase;

/**
 * Scribble: the "scribble" open-ended submission type (a drawing saved as a PNG file submission) and the
 * Scribble question type (a bare canvas, or an image the instructor uploads to draw over).
 */
class ScribbleTest extends TestCase
{
    use Test;

    public function setup(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->user = factory(User::class)->create();
        $this->student_user = factory(User::class)->create(['role' => 3]);
        $this->other_student = factory(User::class)->create(['role' => 3]);
        $this->course = factory(Course::class)->create(['user_id' => $this->user->id]);
        $this->section = factory(Section::class)->create(['course_id' => $this->course->id]);
        factory(Enrollment::class)->create([
            'user_id' => $this->student_user->id,
            'section_id' => $this->section->id,
            'course_id' => $this->course->id
        ]);
        $this->assignment = factory(Assignment::class)->create(['course_id' => $this->course->id,
            'solutions_released' => 0,
            'file_upload_mode' => 'individual_assessment']);
        $this->assignUserToAssignment($this->assignment->id, 'course', $this->course->id, $this->student_user->id);
        $this->question = factory(Question::class)->create(['page_id' => 1]);
        DB::table('assignment_question')->insert([
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id,
            'points' => 10,
            'order' => 1,
            'open_ended_submission_type' => 'file'
        ]);
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(40, 30);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imageline($image, 2, 2, 38, 28, imagecolorallocate($image, 0, 0, 0));
        ob_start();
        imagepng($image);
        return ob_get_clean();
    }

    private function scribbleQtiJson(string $canvas = 'blank', ?string $s3_key = null): string
    {
        return json_encode(['questionType' => 'scribble',
            'prompt' => '<p>Sketch the graph of y = x^2.</p>',
            'canvas' => $canvas,
            'backgroundImageS3Key' => $s3_key]);
    }

    private function scribbleQuestion(string $canvas = 'blank', ?string $s3_key = null): Question
    {
        return factory(Question::class)->create(['page_id' => 99,
            'technology' => 'qti',
            'qti_json' => $this->scribbleQtiJson($canvas, $s3_key),
            'qti_json_type' => 'scribble',
            'open_ended_submission_type' => 'scribble']);
    }

    private function setOpenEndedType(string $type)
    {
        DB::table('assignment_question')
            ->where('assignment_id', $this->assignment->id)
            ->where('question_id', $this->question->id)
            ->update(['open_ended_submission_type' => $type]);
    }

    private function newQuestionData(string $qti_json): array
    {
        return ['question_type' => 'assessment',
            'public' => 0,
            'title' => 'Scribble question',
            'author' => 'Instructor Name',
            'license' => 'publicdomain',
            'technology' => 'qti',
            'qti_json' => $qti_json,
            'qti_prompt' => json_decode($qti_json, true)['prompt'],
            'open_ended_submission_type' => 'scribble',
            'source_url' => 'https://adapt.libretexts.org',
            'non_technology_text' => null];
    }

    #[TestAttribute]
    public function an_instructor_can_make_scribble_the_open_ended_type()
    {
        $this->actingAs($this->user)
            ->patchJson("/api/assignments/{$this->assignment->id}/questions/{$this->question->id}/update-open-ended-submission-type",
                ['open_ended_submission_type' => 'scribble'])
            ->assertJson(['type' => 'success']);
        $this->assertDatabaseHas('assignment_question', ['assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id,
            'open_ended_submission_type' => 'scribble']);
    }

    #[TestAttribute]
    public function scribble_can_be_an_assignments_default_open_ended_type()
    {
        // only this field is checked here: the rest of the assignment form is left out on purpose
        $errors = fn($type) => $this->actingAs($this->user)
            ->postJson('/api/assignments', ['course_id' => $this->course->id,
                'assign_tos' => [],
                'default_open_ended_submission_type' => $type])
            ->json('errors') ?? [];
        $this->assertArrayNotHasKey('default_open_ended_submission_type', $errors('scribble'));
        $this->assertArrayHasKey('default_open_ended_submission_type', $errors('doodle'));
    }

    #[TestAttribute]
    public function a_student_can_submit_a_scribble_like_a_file()
    {
        $this->setOpenEndedType('scribble');
        $s3_key = "assignments/{$this->assignment->id}/" . md5(uniqid('', true)) . '.png';
        Storage::disk('s3')->put($s3_key, $this->png());
        $this->actingAs($this->student_user)->postJson('/api/submission-files', [
            'assignmentId' => $this->assignment->id,
            'questionId' => $this->question->id,
            'type' => 'submission',
            's3_key' => $s3_key,
            'original_filename' => 'scribble.png',
            'uploadLevel' => 'question',
            '_method' => 'put'])
            ->assertJson(['message' => 'Your drawing has been saved.']);
        $this->assertDatabaseHas('submission_files', ['assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id,
            'user_id' => $this->student_user->id,
            'original_filename' => 'scribble.png',
            'type' => 'q']);
    }

    #[TestAttribute]
    public function a_scribbling_question_needs_a_prompt_and_a_canvas_choice()
    {
        $qti_json = json_encode(['questionType' => 'scribble', 'prompt' => '', 'canvas' => 'sideways']);
        $this->actingAs($this->user)
            ->postJson('/api/questions', $this->newQuestionData($qti_json))
            ->assertJsonValidationErrors(['qti_prompt', 'qti_json']);
    }

    #[TestAttribute]
    public function drawing_over_an_image_needs_an_uploaded_image()
    {
        $this->actingAs($this->user)
            ->postJson('/api/questions', $this->newQuestionData($this->scribbleQtiJson('image', null)))
            ->assertJsonValidationErrors(['qti_json']);
        $this->actingAs($this->user)
            ->postJson('/api/questions', $this->newQuestionData($this->scribbleQtiJson('image', '../../secrets.png')))
            ->assertJsonValidationErrors(['qti_json']);
    }

    #[TestAttribute]
    public function a_valid_scribbling_question_passes_validation()
    {
        foreach ([$this->scribbleQtiJson('blank'), $this->scribbleQtiJson('image', 'uploads/images/abc123.png'),
                     $this->scribbleQtiJson('upload')] as $qti_json) {
            $response = $this->actingAs($this->user)
                ->postJson('/api/questions', $this->newQuestionData($qti_json));
            $this->assertArrayNotHasKey('qti_json', $response->json('errors') ?? []);
            $this->assertArrayNotHasKey('qti_prompt', $response->json('errors') ?? []);
        }
    }

    #[TestAttribute]
    public function a_scribbling_question_added_to_an_assignment_is_answered_by_scribbling()
    {
        $question = $this->scribbleQuestion();
        $question->open_ended_submission_type = 'file'; // even if it says otherwise
        $question->save();
        (new \App\AssignmentSyncQuestion())->store($this->assignment, $question, new \App\BetaCourseApproval());
        $this->assertDatabaseHas('assignment_question', ['assignment_id' => $this->assignment->id,
            'question_id' => $question->id,
            'open_ended_submission_type' => 'scribble']);
    }

    #[TestAttribute]
    public function a_scribbling_questions_type_cannot_be_changed_in_an_assignment()
    {
        $question = $this->scribbleQuestion();
        DB::table('assignment_question')->insert(['assignment_id' => $this->assignment->id,
            'question_id' => $question->id, 'points' => 10, 'order' => 2, 'open_ended_submission_type' => 'scribble']);
        $this->actingAs($this->user)
            ->patchJson("/api/assignments/{$this->assignment->id}/questions/{$question->id}/update-open-ended-submission-type",
                ['open_ended_submission_type' => 'file'])
            ->assertJson(['type' => 'error',
                'message' => 'Scribble questions are answered by drawing, so their submission type stays Scribble.']);
    }

    #[TestAttribute]
    public function a_student_sees_a_scribbling_question_without_errors()
    {
        $question = $this->scribbleQuestion();
        DB::table('assignment_question')->insert(['assignment_id' => $this->assignment->id,
            'question_id' => $question->id, 'points' => 10, 'order' => 2, 'open_ended_submission_type' => 'scribble']);
        $headers = ['Accept' => 'application/json',
            'AUTHORIZATION' => 'Bearer ' . \Tymon\JWTAuth\Facades\JWTAuth::fromUser($this->student_user)];
        $questions = $this->actingAs($this->student_user)
            ->getJson("/api/assignments/{$this->assignment->id}/questions/view", $headers)
            ->assertJson(['type' => 'success'])
            ->json('questions');
        $scribbling = collect($questions)->firstWhere('id', $question->id);
        $this->assertEquals('scribble', $scribbling['open_ended_submission_type']);
    }

    #[TestAttribute]
    public function an_enrolled_student_gets_the_image_to_draw_on()
    {
        $s3_key = 'uploads/images/background123.png';
        Storage::disk('s3')->put($s3_key, $this->png());
        $question = $this->scribbleQuestion('image', $s3_key);
        DB::table('assignment_question')->insert(['assignment_id' => $this->assignment->id,
            'question_id' => $question->id, 'points' => 10, 'order' => 2, 'open_ended_submission_type' => 'scribble']);
        $data_url = $this->actingAs($this->student_user)
            ->getJson("/api/scribble/questions/{$question->id}/background")
            ->assertJson(['type' => 'success'])
            ->json('data_url');
        $this->assertStringStartsWith('data:image/png;base64,', $data_url);
        $this->assertEquals($this->png(), base64_decode(substr($data_url, strlen('data:image/png;base64,'))));
    }

    #[TestAttribute]
    public function a_student_not_in_the_course_cannot_get_the_image()
    {
        $s3_key = 'uploads/images/background123.png';
        Storage::disk('s3')->put($s3_key, $this->png());
        $question = $this->scribbleQuestion('image', $s3_key);
        DB::table('assignment_question')->insert(['assignment_id' => $this->assignment->id,
            'question_id' => $question->id, 'points' => 10, 'order' => 2, 'open_ended_submission_type' => 'scribble']);
        $this->actingAs($this->other_student)
            ->getJson("/api/scribble/questions/{$question->id}/background")
            ->assertJson(['type' => 'error', 'message' => 'You are not allowed to see the image for this question.']);
    }

    #[TestAttribute]
    public function an_instructor_previewing_from_the_question_bank_gets_the_image()
    {
        $s3_key = 'uploads/images/background123.png';
        Storage::disk('s3')->put($s3_key, $this->png());
        $question = $this->scribbleQuestion('image', $s3_key);
        $instructor = factory(User::class)->create(['role' => 2]);
        $this->actingAs($instructor)
            ->getJson("/api/scribble/questions/{$question->id}/background")
            ->assertJson(['type' => 'success'])
            ->assertJsonPath('data_url', 'data:image/png;base64,' . base64_encode($this->png()));
    }

    #[TestAttribute]
    public function a_grader_of_the_course_gets_the_image_but_other_graders_do_not()
    {
        $s3_key = 'uploads/images/background123.png';
        Storage::disk('s3')->put($s3_key, $this->png());
        $question = $this->scribbleQuestion('image', $s3_key);
        DB::table('assignment_question')->insert(['assignment_id' => $this->assignment->id,
            'question_id' => $question->id, 'points' => 10, 'order' => 2, 'open_ended_submission_type' => 'scribble']);
        $grader = factory(User::class)->create(['role' => 4]);
        $other_grader = factory(User::class)->create(['role' => 4]);
        DB::table('graders')->insert(['user_id' => $grader->id, 'section_id' => $this->section->id,
            'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($grader)
            ->getJson("/api/scribble/questions/{$question->id}/background")
            ->assertJson(['type' => 'success']);
        $this->actingAs($other_grader)
            ->getJson("/api/scribble/questions/{$question->id}/background")
            ->assertJson(['type' => 'error', 'message' => 'You are not allowed to see the image for this question.']);
    }

    #[TestAttribute]
    public function upload_file_and_draw_has_no_image_from_the_instructor()
    {
        $question = $this->scribbleQuestion('upload', null);
        $this->actingAs($this->user)
            ->getJson("/api/scribble/questions/{$question->id}/background")
            ->assertJson(['type' => 'success', 'data_url' => null]);
    }

    #[TestAttribute]
    public function a_bare_canvas_has_no_image()
    {
        $question = $this->scribbleQuestion();
        $this->actingAs($this->user)
            ->getJson("/api/scribble/questions/{$question->id}/background")
            ->assertJson(['type' => 'success', 'data_url' => null]);
    }

    #[TestAttribute]
    public function only_scribbling_questions_have_an_image_to_draw_on()
    {
        $this->actingAs($this->user)
            ->getJson("/api/scribble/questions/{$this->question->id}/background")
            ->assertJson(['type' => 'error', 'message' => 'This is not a Scribble question.']);
    }

    /**
     * The question bank search, as the search page sends it
     */
    private function searchQuestions(array $filters): array
    {
        $response = $this->actingAs($this->user)->postJson('/api/question-bank/all', array_merge([
            'per_page' => 100,
            'current_page' => 1,
            'technology' => 'any',
            'question_class' => 'any',
            'question_content' => 'both',
            'question_type' => null,
            'qti_question_type' => '',
            'qti_content_type' => '',
            'question_id' => '',
            'tags' => ''], $filters))->json();
        return collect($response['all_questions'] ?? [])->pluck('question_type', 'id')->all();
    }

    private function searchableQuestions(): array
    {
        // the instructor's own questions are searchable whether or not they are public
        $scribbling = $this->scribbleQuestion();
        $multiple_choice = factory(Question::class)->create(['page_id' => 98,
            'technology' => 'qti',
            'qti_json_type' => 'multiple_choice',
            'qti_json' => json_encode(['questionType' => 'multiple_choice', 'prompt' => 'Pick one', 'simpleChoice' => []])]);
        $open_ended = factory(Question::class)->create(['page_id' => 97, 'technology' => 'text']);
        foreach ([$scribbling, $multiple_choice, $open_ended] as $question) {
            $question->question_editor_user_id = $this->user->id;
            $question->save();
            $question->saveFormat();
        }
        return [$scribbling, $multiple_choice, $open_ended];
    }

    #[TestAttribute]
    public function scribbling_questions_can_be_found_by_their_native_type()
    {
        [$scribbling, $multiple_choice] = $this->searchableQuestions();
        $found = $this->searchQuestions(['technology' => 'qti', 'qti_content_type' => 'scribble', 'question_type' => 'scribble']);
        $this->assertArrayHasKey($scribbling->id, $found);
        $this->assertArrayNotHasKey($multiple_choice->id, $found);
        $this->assertEquals('Scribble', $found[$scribbling->id]);
    }

    #[TestAttribute]
    public function scribbling_questions_can_be_found_by_their_question_type_label()
    {
        [$scribbling, $multiple_choice] = $this->searchableQuestions();
        $this->assertDatabaseHas('formatted_question_types', ['question_id' => $scribbling->id,
            'formatted_question_type' => 'Scribble']);
        $this->assertDatabaseHas('formatted_question_type_technology', ['technology' => 'qti',
            'formatted_question_type' => 'Scribble']);
        $found = $this->searchQuestions(['technology' => 'qti', 'qti_content_type' => 'all', 'question_type' => 'Scribble']);
        $this->assertArrayHasKey($scribbling->id, $found);
        $this->assertArrayNotHasKey($multiple_choice->id, $found);
    }

    #[TestAttribute]
    public function scribbling_questions_count_as_open_ended_in_search()
    {
        [$scribbling, $multiple_choice, $open_ended] = $this->searchableQuestions();
        $open_ended_only = $this->searchQuestions(['question_content' => 'open_ended_only']);
        $this->assertArrayHasKey($scribbling->id, $open_ended_only);
        $this->assertArrayHasKey($open_ended->id, $open_ended_only);
        $this->assertArrayNotHasKey($multiple_choice->id, $open_ended_only);

        $auto_graded_only = $this->searchQuestions(['question_content' => 'auto_graded_only']);
        $this->assertArrayNotHasKey($scribbling->id, $auto_graded_only);
        $this->assertArrayHasKey($multiple_choice->id, $auto_graded_only);
    }

    #[TestAttribute]
    public function scribbling_questions_are_not_listed_as_nursing_questions()
    {
        [$scribbling] = $this->searchableQuestions();
        $found = $this->searchQuestions(['technology' => 'qti', 'qti_content_type' => 'nursing', 'qti_question_type' => 'nursing']);
        $this->assertArrayNotHasKey($scribbling->id, $found);
    }

    #[TestAttribute]
    public function scribbling_questions_are_listed_as_basic_questions()
    {
        [$scribbling, $multiple_choice] = $this->searchableQuestions();
        $found = $this->searchQuestions(['technology' => 'qti', 'qti_content_type' => 'basic', 'qti_question_type' => 'basic']);
        $this->assertArrayHasKey($scribbling->id, $found);
        $this->assertArrayHasKey($multiple_choice->id, $found);
    }

    #[TestAttribute]
    public function a_scribble_question_is_listed_as_scribble_only()
    {
        $value = (object)['technology' => 'qti', 'qti_json' => json_encode(['questionType' => 'scribble', 'canvas' => 'blank']),
            'open_ended_submission_type' => 'scribble'];
        $this->assertEquals('Scribble', \App\Helpers\Helper::getSubmissionType($value));
        $value = (object)['technology' => 'qti', 'qti_json' => json_encode(['questionType' => 'multiple_choice']),
            'open_ended_submission_type' => 'file'];
        $this->assertEquals('multiple choice, File', \App\Helpers\Helper::getSubmissionType($value));
    }
}
