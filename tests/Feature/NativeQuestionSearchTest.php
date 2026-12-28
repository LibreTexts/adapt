<?php

namespace Tests\Feature;

use App\Question;
use App\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NativeQuestionSearchTest extends TestCase
{
    private $user;

    public function setUp(): void
    {
        parent::setUp();
        $this->user = factory(User::class)->create(['role' => 2]);
        $page_id = 500000;
        foreach (['multiple_choice', 'scribble', 'short_answer_question', 'multiple_answers_question',
                     'bow_tie', 'drop_down_table',
                     'discuss_it',
                     'marker',
                     'accounting_report',
                     'three_d_model_multiple_choice',
                     'forge', 'forge_iteration'] as $qti_json_type) {
            $question = factory(Question::class)->create(['page_id' => $page_id++,
                'technology' => 'qti',
                'qti_json_type' => $qti_json_type,
                'qti_json' => json_encode(['questionType' => $qti_json_type]),
                'question_editor_user_id' => $this->user->id]);
            $question->saveFormat();
        }
    }

    public static function contentTypes(): array
    {
        $basic = ['multiple_choice', 'scribble', 'short_answer_question', 'multiple_answers_question'];
        $nursing = ['bow_tie', 'drop_down_table'];
        $others = ['discuss_it', 'marker', 'accounting_report', 'three_d_model_multiple_choice'];
        return [
            'basic' => ['basic', null, $basic],
            'nursing' => ['nursing', null, $nursing],
            'all, without forge' => ['all', null, array_merge($basic, $nursing, $others)],
            'accounting' => ['accounting', null, ['accounting_report']],
            'discuss-it' => ['discuss_it', 'discuss_it', ['discuss_it']],
            'sketcher' => ['sketcher', null, ['marker']],
            '3d model' => ['3d_model', null, ['three_d_model_multiple_choice']],
            'basic with a type' => ['basic', 'Scribble', ['scribble']],
            'nursing with a type' => ['nursing', 'Bow Tie', ['bow_tie']],
            'nursing with a type which is also basic' => ['nursing', 'Multiple Choice', ['multiple_choice']],
            'all with a type' => ['all', 'Multiple Choice', ['multiple_choice']]
        ];
    }

    /**
     * Sends just what the search page sends
     */
    #[Test]
    #[DataProvider('contentTypes')]
    public function each_native_button_finds_and_counts_its_own_questions(string $qti_content_type, ?string $question_type, array $expected)
    {
        $response = $this->search(['technology' => 'qti',
            'qti_content_type' => $qti_content_type,
            'question_type' => $question_type]);
        $this->assertEqualsCanonicalizing($expected, array_column($response['all_questions'], 'qti_json_type'));
        $this->assertEquals(count($expected), $response['total_rows']);
    }

    #[Test]
    public function forge_questions_are_found_with_their_own_technology()
    {
        $response = $this->search(['technology' => 'forge', 'qti_content_type' => '']);
        $this->assertEquals(['forge'], array_column($response['all_questions'], 'qti_json_type'));
    }

    private function search(array $filters): array
    {
        return $this->actingAs($this->user)
            ->postJson('/api/question-bank/all', array_merge(['per_page' => 100,
                'current_page' => 1,
                'question_class' => 'any',
                'question_type' => null,
                'question_content' => 'both',
                'question_id' => '',
                'tags' => ''], $filters))
            ->assertJson(['type' => 'success'])
            ->json();
    }
}
