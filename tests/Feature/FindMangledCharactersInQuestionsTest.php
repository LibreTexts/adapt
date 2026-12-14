<?php

namespace Tests\Feature;

use App\Question;
use App\QuestionRevision;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FindMangledCharactersInQuestionsTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function it_counts_questions_with_mangled_characters_and_changes_nothing()
    {
        // a mangled non-breaking space, stored as characters and as entities
        $characters = factory(Question::class)->create(['page_id' => 101,
            'solution_html' => "<p>with \\(k\u{00C2}\u{00A0}=1.38\\)</p>"]);
        $entities = factory(Question::class)->create(['page_id' => 102,
            'hint' => '<p>k&Atilde;&sbquo;&Acirc;&nbsp;=1.38</p>']);
        // a mangled é: possible, not certain
        $accent = factory(Question::class)->create(['page_id' => 103, 'notes' => '<p>cafÃ©</p>']);
        // fine: real accents, and A (which the usual collation would match to Â)
        $fine = factory(Question::class)->create(['page_id' => 104,
            'solution_html' => '<p>café São Paulo, A and a&nbsp;b</p>']);
        // a mangled revision of the fine question
        factory(QuestionRevision::class)->create(['question_id' => $fine->id, 'revision_number' => 1,
            'answer_html' => '<p>xÂ&nbsp;y</p>']);
        $before = DB::table('questions')->orderBy('id')->get()->toJson();

        Artisan::call('questions:find-mangled-characters', ['--list' => 10, '--ids' => true]);
        $output = Artisan::output();

        $this->assertStringContainsString('Questions affected: 4 possible, of which 3 certain.', $output);
        foreach ([$characters, $entities, $accent, $fine] as $question) {
            $this->assertMatchesRegularExpression("/\\b{$question->id}\\b/", $output);
        }
        $this->assertStringContainsString("[possible] question {$accent->id}, notes", $output);
        $this->assertStringContainsString("[certain]  question {$fine->id}, revision", $output);
        $this->assertStringNotContainsString("question {$fine->id}, solution_html", $output);
        $this->assertEquals($before, DB::table('questions')->orderBy('id')->get()->toJson());
    }
}
