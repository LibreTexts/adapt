<?php

namespace Tests\Feature;

use App\Mail\CanvasSyncPermissionsNeeded;
use App\Section;
use App\Services\Canvas\CanvasSectionWrite;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Optional: creating and renaming Canvas sections from ADAPT, for schools whose Canvas admin allows it
 * (App\Services\Canvas\CanvasSectionWrite).  The sync is on and the school is ready; whether its key allows the
 * section endpoints starts unknown.
 */
class CanvasSectionWriteTest extends TestCase
{
    use CanvasSyncSetup;

    const REFUSED_SECTIONS = 'A requested scope is invalid. The following scopes were requested, but not granted: url:POST|/api/v1/courses/:course_id/sections, url:PUT|/api/v1/sections/:id';

    public function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Mail::fake();
        Cache::flush();
        $this->setUpCanvasCourse();
        DB::table('lti_registrations')->update(['admin_email' => 'canvas-admin@school.edu']);
    }

    private function registration()
    {
        return DB::table('lti_registrations')->first();
    }

    private function allow(): void
    {
        DB::table('lti_registrations')->update(['canvas_sections_scopes' => 1]);
        DB::table('lms_access_tokens')->update(['sections_scopes' => 1]);
    }

    private function oauthUrl(): string
    {
        return urldecode($this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/permission-url")
            ->json('oauth_url'));
    }

    #[Test]
    public function the_grant_asks_for_the_section_endpoints_until_the_school_is_known_not_to_allow_them()
    {
        $url = $this->oauthUrl();
        $this->assertStringContainsString('url:POST|/api/v1/courses/:course_id/sections', $url);
        $this->assertStringContainsString('url:PUT|/api/v1/sections/:id', $url);
        $this->assertStringContainsString("state={$this->course->id}-sync-sections", $url);

        DB::table('lti_registrations')->update(['canvas_sections_scopes' => 0]);
        $url = $this->oauthUrl();
        $this->assertStringNotContainsString('url:POST|/api/v1/courses/:course_id/sections', $url);
        $this->assertStringContainsString("state={$this->course->id}-sync&", $url);
    }

    #[Test]
    public function when_canvas_refuses_only_the_section_endpoints_the_grant_is_retried_without_them()
    {
        $response = $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/permission-refused",
                ['error' => 'invalid_scope', 'error_description' => self::REFUSED_SECTIONS, 'sections' => true])
            ->assertJson(['type' => 'retry']);

        $this->assertStringNotContainsString('url:POST|/api/v1/courses/:course_id/sections', urldecode($response->json('oauth_url')));
        $this->assertStringContainsString('url:GET|/api/v1/courses/:course_id/sections', urldecode($response->json('oauth_url')));
        //the school still allows the sync, and nobody is emailed
        $this->assertEquals(1, $this->registration()->canvas_sync_ready);
        $this->assertNull($this->registration()->canvas_sync_refused_at);
        $this->assertSame(0, (int)$this->registration()->canvas_sections_scopes);
        $this->assertEquals(1, $this->course->fresh()->lms_sync_enabled);
        Mail::assertNothingSent();
    }

    #[Test]
    public function when_canvas_refuses_the_sync_too_the_usual_refusal_leaves_the_section_endpoints_out()
    {
        $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/permission-refused",
                ['error' => 'invalid_scope',
                    'error_description' => self::REFUSED_SECTIONS . ', url:POST|/api/v1/courses/:course_id/rubrics',
                    'sections' => true])
            ->assertJson(['type' => 'info']);

        $this->assertEquals(0, $this->registration()->canvas_sync_ready);
        $this->assertEquals(['url:POST|/api/v1/courses/:course_id/rubrics'], json_decode($this->registration()->canvas_sync_missing_scopes, true));
        $this->assertSame(0, (int)$this->registration()->canvas_sections_scopes);
        Mail::assertSent(CanvasSyncPermissionsNeeded::class);
    }

    #[Test]
    public function a_grant_with_the_section_endpoints_lets_the_instructor_create_sections()
    {
        $this->canvas_responses['POST /login/oauth2/token'] = ['access_token' => 'new-access-token', 'refresh_token' => 'new-refresh-token'];
        $this->actingAs($this->instructor)
            ->getJson("/api/lms-api/access-token/course/{$this->course->id}/code/abc123?sync=1&sections=1")
            ->assertJson(['type' => 'success']);
        $this->assertSame(1, (int)$this->registration()->canvas_sections_scopes);
        $this->assertSame(1, (int)DB::table('lms_access_tokens')->where('user_id', $this->instructor->id)->value('sections_scopes'));
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['sections_in_canvas' => CanvasSectionWrite::ALLOWED]);

        //a later grant without them (the school's key changed) takes them away from the token
        $this->actingAs($this->instructor)
            ->getJson("/api/lms-api/access-token/course/{$this->course->id}/code/abc123?sync=1");
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['sections_in_canvas' => CanvasSectionWrite::RECONNECT]);
    }

    #[Test]
    public function check_again_asks_a_school_that_said_no_before()
    {
        DB::table('lti_registrations')->update(['canvas_sections_scopes' => 0]);
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['sections_in_canvas' => CanvasSectionWrite::NOT_ALLOWED]);

        $url = urldecode($this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/permission-url?sections_check=1")
            ->json('oauth_url'));
        $this->assertStringContainsString('url:POST|/api/v1/courses/:course_id/sections', $url);
        $this->assertNull($this->registration()->canvas_sections_scopes);
    }

    #[Test]
    public function a_section_added_in_adapt_is_created_in_canvas_and_matched_when_asked()
    {
        $this->allow();
        $this->canvas_responses['POST /api/v1/courses/100/sections'] = ['id' => 72, 'name' => 'Thursday lab'];
        $this->actingAs($this->instructor)
            ->postJson("/api/sections/{$this->course->id}", ['name' => 'Thursday lab', 'crn' => '123', 'create_in_canvas' => true])
            ->assertJson(['type' => 'success']);

        $section = Section::where('course_id', $this->course->id)->where('name', 'Thursday lab')->first();
        $this->assertSame('72', (string)$section->lms_section_id);
        $request = collect($this->canvas_requests)->firstWhere('request', 'POST /api/v1/courses/100/sections');
        $this->assertEquals(['course_section' => ['name' => 'Thursday lab']], $request['data']);
    }

    #[Test]
    public function without_the_permission_the_section_is_created_in_adapt_only()
    {
        DB::table('lti_registrations')->update(['canvas_sections_scopes' => 0]);
        $this->actingAs($this->instructor)
            ->postJson("/api/sections/{$this->course->id}", ['name' => 'Thursday lab', 'crn' => '123', 'create_in_canvas' => true])
            ->assertJson(['type' => 'info']);

        $section = Section::where('course_id', $this->course->id)->where('name', 'Thursday lab')->first();
        $this->assertNotNull($section);
        $this->assertNull($section->lms_section_id);
        $this->assertEmpty($this->canvasWrites());
    }

    #[Test]
    public function a_section_added_to_a_course_not_linked_to_canvas_never_mentions_canvas()
    {
        DB::table('courses')->where('id', $this->course->id)->update(['lms_course_id' => null, 'lms_sync_enabled' => 0]);
        $this->assertSectionCreatedInAdaptOnly();
    }

    #[Test]
    public function with_the_sync_off_a_section_is_not_created_in_canvas_even_if_canvas_would_allow_it()
    {
        $this->allow();
        DB::table('courses')->where('id', $this->course->id)->update(['lms_sync_enabled' => 0]);
        $this->assertSectionCreatedInAdaptOnly();
    }

    private function assertSectionCreatedInAdaptOnly(): void
    {
        $this->actingAs($this->instructor)
            ->postJson("/api/sections/{$this->course->id}", ['name' => 'Thursday lab', 'crn' => '123', 'create_in_canvas' => true])
            ->assertJson(['type' => 'success', 'message' => 'The section <strong>Thursday lab</strong> has been created.']);

        $section = Section::where('course_id', $this->course->id)->where('name', 'Thursday lab')->first();
        $this->assertNotNull($section);
        $this->assertNull($section->lms_section_id);
        $this->assertEmpty($this->canvasWrites());
    }

    #[Test]
    public function renaming_a_matched_section_renames_it_in_canvas()
    {
        $this->allow();
        DB::table('sections')->where('id', $this->section->id)->update(['lms_section_id' => '70']);
        $this->canvas_responses['PUT /api/v1/sections/70'] = ['id' => 70, 'name' => 'Section B'];
        $this->actingAs($this->instructor)
            ->patchJson("/api/sections/{$this->section->id}", ['name' => 'Section B', 'crn' => '1'])
            ->assertJson(['type' => 'success']);
        $this->assertEquals([['request' => 'PUT /api/v1/sections/70', 'data' => ['course_section' => ['name' => 'Section B']]]],
            $this->canvasWrites());
        $this->assertEquals('Section B', $this->section->fresh()->name);
    }

    #[Test]
    public function when_canvas_wont_rename_it_the_adapt_name_stays()
    {
        $this->allow();
        DB::table('sections')->where('id', $this->section->id)->update(['lms_section_id' => '70']);
        $this->canvas_error = [500, ['errors' => [['message' => 'Something went wrong']]]];
        $this->actingAs($this->instructor)
            ->patchJson("/api/sections/{$this->section->id}", ['name' => 'Section B', 'crn' => '1'])
            ->assertJson(['type' => 'error']);
        $this->assertEquals('Section A', $this->section->fresh()->name);
    }

    #[Test]
    public function without_the_permission_a_matched_section_is_renamed_in_canvas_only()
    {
        DB::table('lti_registrations')->update(['canvas_sections_scopes' => 0]);
        DB::table('lms_access_tokens')->update(['sections_scopes' => 0]);
        DB::table('sections')->where('id', $this->section->id)->update(['lms_section_id' => '70']);
        $this->actingAs($this->instructor)
            ->patchJson("/api/sections/{$this->section->id}", ['name' => 'Section B', 'crn' => '1'])
            ->assertJson(['type' => 'error', 'message' => \App\Http\Controllers\SectionController::CANVAS_NAME_MESSAGE]);
        $this->assertEquals('Section A', $this->section->fresh()->name);
        $this->assertEmpty($this->canvasWrites());

        //its CRN can still be changed, and an unmatched section can still be renamed
        $this->actingAs($this->instructor)
            ->patchJson("/api/sections/{$this->section->id}", ['name' => 'Section A', 'crn' => '42'])
            ->assertJson(['type' => 'info']);
        $this->assertEquals('42', $this->section->fresh()->crn);
        $extra = factory(Section::class)->create(['course_id' => $this->course->id, 'name' => 'Extended time']);
        $this->actingAs($this->instructor)
            ->patchJson("/api/sections/{$extra->id}", ['name' => 'Extra time', 'crn' => '1'])
            ->assertJson(['type' => 'success']);
    }

    #[Test]
    public function match_sections_can_create_the_missing_canvas_section()
    {
        $this->allow();
        $lab = factory(Section::class)->create(['course_id' => $this->course->id, 'name' => 'Tuesday lab']);
        $this->canvas_responses['GET /api/v1/courses/100/users'] = [];
        $this->canvas_responses['POST /api/v1/courses/100/sections'] = ['id' => 73, 'name' => 'Tuesday lab'];
        $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/sections",
                ['pairs' => [$this->section->id => '70', $lab->id => 'new'], 'unpaired_canvas_section_ids' => []])
            ->assertJson(['type' => 'success']);
        $this->assertSame('73', (string)$lab->fresh()->lms_section_id);
        $this->assertSame('70', (string)$this->section->fresh()->lms_section_id);
    }

    #[Test]
    public function when_canvas_wont_create_it_the_other_sections_are_still_saved()
    {
        $this->allow();
        $lab = factory(Section::class)->create(['course_id' => $this->course->id, 'name' => 'Tuesday lab']);
        $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/sections",
                ['pairs' => [$this->section->id => '70', $lab->id => 'new'], 'unpaired_canvas_section_ids' => []])
            ->assertJson(['type' => 'error', 'saved' => true]);
        $this->assertSame('70', (string)$this->section->fresh()->lms_section_id);
        $this->assertNull($lab->fresh()->lms_section_id);
        $this->assertSame(0, (int)$lab->fresh()->lms_section_unpaired);
    }

    #[Test]
    public function canvas_saying_the_token_lacks_the_endpoints_takes_them_away()
    {
        $this->allow();
        $this->canvas_error = [401, ['errors' => [['message' => 'Insufficient scopes on access token.']]]];
        $this->actingAs($this->instructor)
            ->postJson("/api/sections/{$this->course->id}", ['name' => 'Thursday lab', 'crn' => '123', 'create_in_canvas' => true])
            ->assertJson(['type' => 'info']);
        $this->assertSame(0, (int)DB::table('lms_access_tokens')->where('user_id', $this->instructor->id)->value('sections_scopes'));
    }
}
