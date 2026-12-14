<?php

namespace Tests\Feature;

use App\Question;
use DOMDocument;
use Tests\TestCase;

/**
 * A question's solution, answer, hint, notes and text question go through cleanUpExtraHtml each time the question is
 * opened for editing. Non-ASCII characters must come out as they went in, however many times that happens (they used
 * to come back as "Â " for a non-breaking space, then "Ã‚Â ", and so on).
 */
class QuestionHtmlEncodingTest extends TestCase
{
    private function cleanUp(string $inner): string
    {
        return (new Question())->cleanUpExtraHtml(new DOMDocument(), "<div class=\"mt-section\">$inner</div>");
    }

    private function asText(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function non_ascii_characters_survive_being_opened_for_editing_again_and_again()
    {
        $original = "<p>with \\(k\u{00A0}=1.38 \\times&nbsp;10^{-23}\\) café × Å ü 中文</p>";
        $html = $original;
        for ($times = 0; $times < 3; $times++) {
            $html = $this->cleanUp($html);
        }
        $this->assertEquals($this->asText($original), $this->asText($html));
        $this->assertStringNotContainsString('Â', $this->asText($html));
        $this->assertStringNotContainsString('Ã', $this->asText($html));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function questions_imported_from_libretexts_keep_their_characters()
    {
        $body = "<div class=\"ADAPT-Solution\"><p>k\u{00A0}= 1.38 × 10 café</p></div>";
        $elements = (new Question())->getDomElementsFromBody($body);
        $this->assertEquals("k\u{00A0}= 1.38 × 10 café", $this->asText($elements['solution_html']));
    }
}
