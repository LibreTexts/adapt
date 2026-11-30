<?php

namespace Tests\Feature;

use App\Question;
use App\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The question's HTML block is shown in an iframe (/api/get-header-html) that loads only
 * public/assets/css/libretext.css, not the app stylesheet. The editor's image alignment
 * classes have to be styled there too, or centered images show up left-aligned.
 */
class HeaderHtmlImageAlignmentTest extends TestCase
{
    private $instructor;
    private $question;

    public function setUp(): void
    {
        parent::setUp();
        $this->instructor = factory(User::class)->create();
        $this->question = factory(Question::class)->create(['technology' => 'text', 'technology_iframe' => '']);
    }

    private function css(string $path): string
    {
        return preg_replace('/\s+/', ' ', file_get_contents(base_path($path)));
    }

    #[Test]
    public function header_html_page_loads_the_current_libretext_stylesheet()
    {
        $this->question->non_technology_html = '<p class="image-align-center"><img alt="FDSA" src="https://example.com/a.png" /></p>';
        $this->question->save();

        $content = $this->actingAs($this->instructor)
            ->get("/api/get-header-html/{$this->question->id}/0")
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('assets/css/libretext.css?v=4', $content);
        $this->assertStringContainsString('<p class="image-align-center">', $content);
    }

    #[Test]
    public function libretext_stylesheet_centers_image_align_center()
    {
        $this->assertMatchesRegularExpression('/\.image-align-center \{ text-align: center; \}/', $this->css('public/assets/css/libretext.css'));
        $this->assertMatchesRegularExpression('/\.image-align-center > figure \{ display: inline-block; \}/', $this->css('public/assets/css/libretext.css'));
    }

    #[Test]
    public function libretext_stylesheet_floats_image_align_left_and_right()
    {
        $css = $this->css('public/assets/css/libretext.css');
        $this->assertMatchesRegularExpression('/\.image-align-left \{ float: left; \}/', $css);
        $this->assertMatchesRegularExpression('/\.image-align-right \{ float: right; \}/', $css);
    }

    #[Test]
    public function every_image_align_class_in_the_app_stylesheet_is_also_in_the_iframe_stylesheet()
    {
        preg_match_all('/\.(image-align-[a-z]+)/', file_get_contents(base_path('resources/sass/_custom.scss')), $app_classes);
        $iframe_css = file_get_contents(base_path('public/assets/css/libretext.css'));
        $this->assertNotEmpty($app_classes[1]);
        foreach (array_unique($app_classes[1]) as $class) {
            $this->assertStringContainsString(".$class", $iframe_css, "$class is styled in the app but not in the question iframe");
        }
    }
}
