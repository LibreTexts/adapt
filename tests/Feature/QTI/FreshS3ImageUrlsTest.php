<?php

namespace Tests\Feature\QTI;

use App\Question;
use App\User;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Images added in the question editor are saved with a signed S3 url that stops working after 7 days.
 * Question::formatQtiJson has to replace it with a new one wherever the image is in the question.
 */
class FreshS3ImageUrlsTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();
        // The plain fake disk can't make temporary URLs, so stand one in.
        $disk = \Mockery::mock(Storage::fake('s3'));
        $disk->shouldReceive('temporaryUrl')->andReturnUsing(function ($key) {
            return "https://s3.test/$key?signature=fresh";
        });
        Storage::set('s3', $disk);
    }

    /** formatQtiJson() reads request()->user(), which actingAs() doesn't set without an HTTP request. */
    private function viewAs(User $user): void
    {
        $this->actingAs($user);
        request()->setUserResolver(function () use ($user) {
            return $user;
        });
    }

    private static function staleImg(string $name): string
    {
        return '<p><img alt="' . $name . '" src="https://libretexts.s3.us-west-2.amazonaws.com/uploads/images/' . $name . '.png?X-Amz-Expires=604800&amp;X-Amz-Signature=stale" width="161"></p>';
    }

    private static function multipleAnswers(): array
    {
        return ['questionType' => 'multiple_answers',
            'prompt' => '<p>Identify the secondary alcohol(s).</p>',
            'simpleChoice' => [
                ['identifier' => '1', 'value' => self::staleImg('choice-1'), 'correctResponse' => true, 'feedback' => self::staleImg('feedback-1')],
                ['identifier' => '2', 'value' => self::staleImg('choice-2'), 'correctResponse' => false, 'feedback' => ''],
            ]];
    }

    public static function questionsWithImages(): array
    {
        return [
            'multiple answers' => [self::multipleAnswers(), ['choice-1', 'choice-2', 'feedback-1']],
            'multiple choice' => [
                ['questionType' => 'multiple_choice',
                    'prompt' => self::staleImg('prompt'),
                    'feedback' => ['any' => self::staleImg('any')],
                    'simpleChoice' => [['identifier' => '1', 'value' => self::staleImg('choice-1'), 'correctResponse' => true]]],
                ['prompt', 'any', 'choice-1']],
            'matching' => [
                ['questionType' => 'matching',
                    'prompt' => '<p>Match</p>',
                    'termsToMatch' => [['identifier' => '1', 'termToMatch' => self::staleImg('term'), 'matchingTermIdentifier' => '2', 'feedback' => self::staleImg('feedback')]],
                    'possibleMatches' => [['identifier' => '2', 'matchingTerm' => self::staleImg('match')]]],
                ['term', 'feedback', 'match']],
            'general feedback' => [
                ['questionType' => 'numerical',
                    'prompt' => '<p>2+2</p>',
                    'correctResponse' => ['value' => '4', 'marginOfError' => '0'],
                    'feedback' => ['correct' => self::staleImg('correct'), 'incorrect' => self::staleImg('incorrect')]],
                ['correct', 'incorrect']],
            'flashcard' => [
                ['questionType' => 'flashcard',
                    'card' => ['frontType' => 'text', 'backType' => 'text', 'front' => self::staleImg('front'), 'back' => self::staleImg('back')]],
                ['front', 'back']],
        ];
    }

    #[Test]
    #[DataProvider('questionsWithImages')]
    public function every_image_gets_a_fresh_url(array $qti_array, array $images)
    {
        $this->viewAs(factory(User::class)->create());

        $formatted = (new Question())->formatQtiJson('question_json', json_encode($qti_array), [], true);

        $html = stripslashes($formatted);
        foreach ($images as $image) {
            $this->assertStringContainsString("https://s3.test/uploads/images/$image.png?signature=fresh", $html);
        }
        $this->assertStringNotContainsString('X-Amz-Signature=stale', $html);
    }

    #[Test]
    public function students_get_fresh_multiple_answers_images_in_their_own_order_without_the_answers()
    {
        $this->viewAs(factory(User::class)->create(['role' => 3]));

        $formatted = json_decode((new Question())->formatQtiJson('question_json', json_encode(self::multipleAnswers()), '["2","1"]', false), true);

        $this->assertEquals(['2', '1'], array_column($formatted['simpleChoice'], 'identifier'));
        foreach ($formatted['simpleChoice'] as $choice) {
            $this->assertStringContainsString("choice-{$choice['identifier']}.png?signature=fresh", $choice['value']);
            $this->assertArrayNotHasKey('correctResponse', $choice);
            $this->assertArrayNotHasKey('feedback', $choice);
        }
    }

    #[Test]
    public function editing_a_question_shows_fresh_images()
    {
        $user = factory(User::class)->create();
        $question = factory(Question::class)->create([
            'library' => 'adapt',
            'technology' => 'qti',
            'question_editor_user_id' => $user->id,
            'qti_json' => json_encode(self::multipleAnswers())]);

        $response = $this->actingAs($user)
            ->getJson("/api/questions/get-question-to-edit/$question->id")
            ->assertJson(['type' => 'success']);

        $qti_json = json_decode($response->json('question_to_edit.qti_json'), true);
        $this->assertStringContainsString('choice-1.png?signature=fresh', $qti_json['simpleChoice'][0]['value']);
        $this->assertStringContainsString('feedback-1.png?signature=fresh', $qti_json['simpleChoice'][0]['feedback']);
        $this->assertTrue($qti_json['simpleChoice'][0]['correctResponse']);
        $this->assertStringNotContainsString('stale', $response->json('question_to_edit.qti_json'));
    }

    #[Test]
    public function choices_without_one_of_our_images_are_not_changed()
    {
        $this->viewAs(factory(User::class)->create());
        $values = ['<p>laŋlaŋ &amp; x<sub>2</sub></p>',
            '<img src="https://someone-else.s3.amazonaws.com/diagram.png">',
            'uploads/images/ on amazonaws.com'];
        $qti_array = self::multipleAnswers();
        $qti_array['simpleChoice'] = [];
        foreach ($values as $key => $value) {
            $qti_array['simpleChoice'][] = ['identifier' => (string)$key, 'value' => $value, 'correctResponse' => false, 'feedback' => ''];
        }

        $formatted = json_decode((new Question())->formatQtiJson('question_json', json_encode($qti_array), [], true), true);

        $this->assertSame($values, array_column($formatted['simpleChoice'], 'value'));
    }
}
