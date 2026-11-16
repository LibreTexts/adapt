<?php

namespace Tests\Feature;

use App\Services\Canvas\CanvasScopeProbe;
use App\Services\Canvas\CanvasSectionWrite;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Reading which scopes a school's key allows straight from Canvas's grant page, without anyone signing in
 * (App\Services\Canvas\CanvasScopeProbe).  The school starts not ready, its section answer not known.
 */
class CanvasScopeProbeTest extends TestCase
{
    use CanvasSyncSetup;

    public function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Mail::fake();
        Cache::flush();
        $this->setUpCanvasCourse();
        DB::table('lti_registrations')->update(['canvas_sync_ready' => 0, 'canvas_sections_scopes' => null]);
    }

    private function registration()
    {
        return DB::table('lti_registrations')->first();
    }

    private function refusedLocation(array $scopes): string
    {
        return CanvasScopeProbe::redirectUri() . '?' . http_build_query(['error' => 'invalid_scope',
                'error_description' => 'A requested scope is invalid. The following scopes were requested, but not granted: ' . implode(' and ', $scopes)]);
    }

    #[Test]
    public function canvas_going_on_to_sign_in_means_every_scope_is_allowed()
    {
        $this->canvas_auth_location = 'https://school.instructure.com/login';
        $answer = CanvasScopeProbe::check((int)$this->registration()->id);

        $this->assertEquals(CanvasScopeProbe::ALLOWED, $answer['result']);
        $this->assertEquals(1, $this->registration()->canvas_sync_ready);
        $this->assertSame(1, (int)$this->registration()->canvas_sections_scopes);
        $this->assertNotNull($this->registration()->canvas_scopes_checked_at);
        //what was asked for: every scope, nobody signed in
        $request = collect($this->canvas_requests)->firstWhere('request', 'GET /login/oauth2/auth');
        $this->assertNotNull($request);
    }

    #[Test]
    public function only_the_section_scopes_missing_still_makes_the_school_ready()
    {
        $this->canvas_auth_location = $this->refusedLocation(CanvasSectionWrite::SCOPES);
        CanvasScopeProbe::check((int)$this->registration()->id);

        $this->assertEquals(1, $this->registration()->canvas_sync_ready);
        $this->assertNull($this->registration()->canvas_sync_missing_scopes);
        $this->assertSame(0, (int)$this->registration()->canvas_sections_scopes);
    }

    #[Test]
    public function sync_scopes_missing_are_saved_and_the_school_is_not_ready()
    {
        DB::table('lti_registrations')->update(['canvas_sync_ready' => 1]);
        $this->canvas_auth_location = $this->refusedLocation(['url:POST|/api/v1/courses/:course_id/rubrics']);
        $answer = CanvasScopeProbe::check((int)$this->registration()->id);

        $this->assertEquals(['no longer ready for the sync', 'creating sections now allowed'], $answer['changed']);
        $this->assertEquals(0, $this->registration()->canvas_sync_ready);
        $this->assertEquals(['url:POST|/api/v1/courses/:course_id/rubrics'], json_decode($this->registration()->canvas_sync_missing_scopes, true));
        $this->assertSame(1, (int)$this->registration()->canvas_sections_scopes);
    }

    #[Test]
    public function an_unclear_answer_changes_nothing()
    {
        DB::table('lti_registrations')->update(['canvas_sync_ready' => 1, 'canvas_sections_scopes' => 1]);
        //no redirect at all (e.g. the redirect URI isn't on the key)
        $answer = CanvasScopeProbe::check((int)$this->registration()->id);
        $this->assertEquals(CanvasScopeProbe::UNKNOWN, $answer['result']);
        $this->assertEquals(1, $this->registration()->canvas_sync_ready);
        $this->assertSame(1, (int)$this->registration()->canvas_sections_scopes);
        $this->assertNotNull($this->registration()->canvas_scopes_check_note);

        //another error from Canvas
        $this->canvas_auth_location = CanvasScopeProbe::redirectUri() . '?error=unauthorized_client';
        $this->assertEquals(CanvasScopeProbe::UNKNOWN, CanvasScopeProbe::check((int)$this->registration()->id)['result']);
        $this->assertEquals(1, $this->registration()->canvas_sync_ready);
    }

    #[Test]
    public function an_unreachable_canvas_is_saved_as_a_short_note()
    {
        \Illuminate\Support\Facades\Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('cURL error 6: Could not resolve host: school.instructure.com (see https://curl.se/libcurl/c/libcurl-errors.html) for https://school.instructure.com/login/oauth2/auth?' . str_repeat('scope=x&', 200));
        });
        $answer = CanvasScopeProbe::check((int)$this->registration()->id);
        $this->assertEquals(CanvasScopeProbe::UNKNOWN, $answer['result']);
        $this->assertEquals("Couldn't reach Canvas at https://school.instructure.com: cURL error 6: Could not resolve host: school.instructure.com",
            $this->registration()->canvas_scopes_check_note);
    }

    #[Test]
    public function an_instructor_opening_the_course_checks_a_school_that_is_not_set_up_at_most_every_few_minutes()
    {
        $this->canvas_auth_location = 'https://school.instructure.com/login';
        $probes = function () {
            return collect($this->canvas_requests)->where('request', 'GET /login/oauth2/auth')->count();
        };
        //(run after the page's response)
        CanvasScopeProbe::checkIfUnsettled($this->course->getLtiRegistration());
        $this->assertEquals(1, $probes());
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['ready' => true, 'sections_in_canvas' => CanvasSectionWrite::RECONNECT]);
        //set up now: not checked again
        $this->assertFalse(CanvasScopeProbe::isUnsettled($this->course->getLtiRegistration()));
        CanvasScopeProbe::checkIfUnsettled($this->course->getLtiRegistration());
        $this->assertEquals(1, $probes());
    }

    #[Test]
    public function check_now_on_lms_status_is_for_admins_only()
    {
        $this->canvas_auth_location = 'https://school.instructure.com/login';
        $this->actingAs($this->instructor)
            ->postJson("/api/lms-status/{$this->registration()->id}/check-canvas-scopes")
            ->assertJson(['type' => 'error']);
        $this->assertEquals(0, $this->registration()->canvas_sync_ready);
    }

    #[Test]
    public function a_refusal_that_names_no_scope_is_worked_out_one_scope_at_a_time()
    {
        DB::table('lti_registrations')->update(['canvas_sync_ready' => 1, 'canvas_sections_scopes' => 1]);
        //Canvas refuses one of the sync's scopes without naming it
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
        \Illuminate\Support\Facades\Http::fake(function ($request) {
            parse_str((string)parse_url($request->url(), PHP_URL_QUERY), $query);
            $scopes = explode(' ', $query['scope'] ?? '');
            $refused = count($scopes) > 1 || $scopes === ['url:GET|/api/v1/courses/:course_id/sections'];
            return \Illuminate\Support\Facades\Http::response('', 302, ['Location' => $refused
                ? CanvasScopeProbe::redirectUri() . '?error=invalid_scope&error_description=' . urlencode('A requested scope is invalid.')
                : 'https://school.instructure.com/login']);
        });
        $answer = CanvasScopeProbe::check((int)$this->registration()->id);
        $this->assertEquals(CanvasScopeProbe::MISSING, $answer['result']);
        $this->assertEquals(['url:GET|/api/v1/courses/:course_id/sections'], $answer['missing']);
        $this->assertEquals(0, $this->registration()->canvas_sync_ready);
        $this->assertEquals(['url:GET|/api/v1/courses/:course_id/sections'], json_decode($this->registration()->canvas_sync_missing_scopes, true));
        $this->assertNull($this->registration()->canvas_scopes_check_note);
    }
}
