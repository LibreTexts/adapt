<?php

namespace Tests\Feature;

use App\Question;
use DOMDocument;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AddTimeToS3FilesTest extends TestCase
{
    private function process(string $html): string
    {
        return (new Question())->addTimeToS3Files($html, new DOMDocument());
    }

    /**
     * The top-level elements of some HTML, as a browser would parse it
     */
    private function topLevel(string $html): array
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML("<html><head><meta charset=\"utf-8\"></head><body>$html</body></html>");
        libxml_use_internal_errors(false);
        $elements = [];
        foreach ($dom->getElementsByTagName('body')->item(0)->childNodes as $node) {
            if ($node->nodeType === XML_ELEMENT_NODE) {
                $elements[] = $node;
            }
        }
        return $elements;
    }

    #[Test]
    public function a_heading_with_attributes_keeps_only_its_own_text()
    {
        $html = '<h2 class="editable">Solution</h2>

<p>From the knowledge of the product and the reagent.</p>

<p class="image-align-center"><img alt="molecule" height="120" src="https://example.com/molecule.png" width="827" /></p>';
        $processed = $this->process($html);
        // browsers keep a <p> inside an unclosed <h2>, so the heading has to close right after its own text
        $this->assertStringStartsWith('<h2 class="editable">Solution</h2>', $processed);
        $elements = $this->topLevel($processed);

        $this->assertEquals(['h2', 'p', 'p'], array_map(fn($element) => $element->nodeName, $elements));
        $this->assertEquals('Solution', trim($elements[0]->textContent));
        $this->assertEquals('From the knowledge of the product and the reagent.', trim($elements[1]->textContent));
        $this->assertEquals('827', $elements[2]->getElementsByTagName('img')->item(0)->getAttribute('width'));
    }

    #[Test]
    public function several_top_level_elements_stay_side_by_side()
    {
        $elements = $this->topLevel($this->process('<h3 id="part">Part A</h3><ul><li>one</li></ul><div>after</div>'));

        $this->assertEquals(['h3', 'ul', 'div'], array_map(fn($element) => $element->nodeName, $elements));
        $this->assertEquals('Part A', trim($elements[0]->textContent));
    }

    #[Test]
    public function html_in_one_wrapper_and_plain_headings_are_unchanged()
    {
        $wrapped = '<div class="mt-section"><span id="Solution"></span><h2 class="editable">Solution</h2><p>text</p></div>';
        $this->assertEquals($wrapped, $this->process($wrapped));

        $plain = '<h2>Answer</h2><p>text</p>';
        $this->assertEquals($plain, $this->process($plain));
    }

    #[Test]
    public function text_without_tags_and_accents_come_back()
    {
        $this->assertEquals('just text', $this->process('just text'));
        $elements = $this->topLevel($this->process('<p>café</p><p>naïve</p>'));
        $this->assertEquals(['café', 'naïve'], array_map(fn($element) => $element->textContent, $elements));
    }

    #[Test]
    public function empty_html_is_empty()
    {
        $this->assertEquals('', $this->process(''));
    }
}
