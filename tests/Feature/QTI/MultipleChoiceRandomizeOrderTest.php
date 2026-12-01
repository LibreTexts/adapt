<?php

namespace Tests\Feature\QTI;

use App\Assignment;
use App\Course;
use App\Question;
use App\SavedQuestionsFolder;
use App\Traits\Test;
use App\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test as TestAttribute;
use Tests\TestCase;
use function factory;

/**
 * A multiple choice question's "Randomize Order" choice must survive being saved and edited,
 * and the one-time fix:multipleChoiceQuestions command must store it in the lowercase form
 * ('no') that the question editor and the "will not be randomized" message look for.
 */
class MultipleChoiceRandomizeOrderTest extends TestCase
{
    use Test;

    private User $user;
    private array $qti_question_info;

    public function setup(): void
    {
        parent::setUp();
        $this->user = factory(User::class)->create();
        $folder = factory(SavedQuestionsFolder::class)->create(['user_id' => $this->user->id, 'type' => 'my_questions']);
        $this->qti_question_info = [
            "question_type" => "assessment",
            "folder_id" => $folder->id,
            "public" => "0",
            "title" => "randomize order title",
            "author" => "Instructor Kean",
            "tags" => [],
            "technology" => "qti",
            "technology_id" => null,
            "non_technology_text" => null,
            'open_ended_submission_type' => '0',
            "text_question" => null,
            "a11y_auto_graded_question_id" => null,
            "answer_html" => null,
            "solution_html" => null,
            "notes" => null,
            "hint" => null,
            "license" => "publicdomain",
            "license_version" => null,
            "qti_randomize_order" => 'no',
            "qti_prompt" => "<p>Identify the stronger nucleophile</p>",
            "qti_correct_response" => "adapt-qti-2",
            "qti_simple_choice_0" => "acetate ion",
            "qti_simple_choice_1" => "hydroxide ion",
            "qti_json" => $this->qtiJson('no'),
        ];
    }

    private function qtiJson(string $randomize_order): string
    {
        return json_encode([
            'prompt' => '<p>Identify the stronger nucleophile</p>',
            'simpleChoice' => [
                ['identifier' => '5416', 'value' => 'acetate ion', 'correctResponse' => true],
                ['identifier' => '2455', 'value' => 'hydroxide ion', 'correctResponse' => false],
            ],
            'questionType' => 'multiple_choice',
            'randomizeOrder' => $randomize_order,
        ]);
    }

    private function storedRandomizeOrder(int $question_id): ?string
    {
        $qti_json = json_decode(DB::table('questions')->where('id', $question_id)->value('qti_json'), true);
        return $qti_json['randomizeOrder'] ?? null;
    }

    private function createQuestion(): int
    {
        $this->actingAs($this->user)->postJson("/api/questions", $this->qti_question_info)
            ->assertJson(['type' => 'success']);
        return DB::table('questions')->where('title', 'randomize order title')->value('id');
    }

    private function editQuestion(int $question_id, string $randomize_order): void
    {
        $info = $this->qti_question_info;
        $info['id'] = $question_id;
        $info['qti_randomize_order'] = $randomize_order;
        $info['qti_json'] = $this->qtiJson($randomize_order);
        $info['revision_action'] = 'notify';
        $info['reason_for_edit'] = 'randomize order edit';
        $info['automatically_update_revision'] = false;
        $info = $this->addQuestionRevisionInfo($info);
        $this->actingAs($this->user)->patchJson("/api/questions/$question_id", $info)
            ->assertJson(['type' => 'success']);
    }

    #[TestAttribute]
    public function a_question_saved_with_randomize_order_no_keeps_no()
    {
        $question_id = $this->createQuestion();
        $this->assertEquals('no', $this->storedRandomizeOrder($question_id));
    }

    #[TestAttribute]
    public function editing_a_question_keeps_randomize_order_no()
    {
        $question_id = $this->createQuestion();
        $this->editQuestion($question_id, 'no');
        $this->assertEquals('no', $this->storedRandomizeOrder($question_id));
    }

    #[TestAttribute]
    public function editing_a_question_can_switch_randomize_order_to_yes_and_back()
    {
        $question_id = $this->createQuestion();
        $this->editQuestion($question_id, 'yes');
        $this->assertEquals('yes', $this->storedRandomizeOrder($question_id));
        $this->editQuestion($question_id, 'no');
        $this->assertEquals('no', $this->storedRandomizeOrder($question_id));
    }

    #[TestAttribute]
    public function randomize_order_must_be_lowercase_yes_or_no()
    {
        $this->qti_question_info['qti_randomize_order'] = 'No';
        $this->actingAs($this->user)->postJson("/api/questions", $this->qti_question_info)
            ->assertJsonValidationErrors(['qti_randomize_order']);
    }

    #[TestAttribute]
    public function fix_multiple_choice_questions_command_stores_lowercase_no()
    {
        $course = factory(Course::class)->create(['user_id' => $this->user->id]);
        $assignment = factory(Assignment::class)->create(['course_id' => $course->id]);
        $question = factory(Question::class)->create([
            'technology' => 'qti',
            'technology_iframe' => '',
            'qti_json_type' => 'multiple_choice',
            'qti_json' => $this->qtiJson('yes'),
        ]);
        DB::table('assignment_question')->insert([
            'assignment_id' => $assignment->id,
            'question_id' => $question->id,
            'question_revision_id' => null,
            'points' => 10,
            'order' => 1,
            'open_ended_submission_type' => 'none',
        ]);

        $this->assertEquals(0, Artisan::call('fix:multipleChoiceQuestions', ['course_id' => $course->id]));
        $this->assertEquals('no', $this->storedRandomizeOrder($question->id));
    }
}
