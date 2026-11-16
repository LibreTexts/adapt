<?php

namespace Tests\Feature;

use App\Mail\CanvasSyncPermissionsNeeded;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Emailing Canvas admins about the sync (email:canvasSyncAdmins) and their confirmation link
 * (CanvasSyncAdminController), which marks the school ready.
 */
class CanvasSyncAdminsTest extends TestCase
{
    use CanvasSyncSetup;

    /** @var int */
    private $lti_registration_id;

    public function setup(): void
    {
        parent::setUp();
        Bus::fake();
        Mail::fake();
        $this->setUpCanvasCourse();
        $this->lti_registration_id = (int)DB::table('lti_registrations')->value('id');
        DB::table('lti_registrations')->update(['canvas_sync_ready' => 0, 'admin_email' => 'canvas-admin@school.edu']);
        //admins are only emailed when their Canvas is up
        DB::table('lms_status_checks')->insert(['lti_registration_id' => $this->lti_registration_id,
            'checked_at' => now()->subMinutes(5),
            'status' => 'up',
            'http_code' => 200,
            'response_ms' => 300]);
    }

    private function confirmUrl(): string
    {
        return URL::temporarySignedRoute('canvas-sync.admin-confirm', now()->addDays(90),
            ['ltiRegistration' => $this->lti_registration_id]);
    }

    private function registration()
    {
        return DB::table('lti_registrations')->where('id', $this->lti_registration_id)->first();
    }

    #[Test]
    public function a_dry_run_lists_the_admins_without_emailing_them()
    {
        $this->artisan('email:canvasSyncAdmins --dry-run')
            ->expectsOutputToContain('would email canvas-admin@school.edu')
            ->assertExitCode(0);
        Mail::assertNothingSent();
        $this->assertNull($this->registration()->canvas_sync_admin_emailed_at);
    }

    #[Test]
    public function admins_of_schools_not_ready_are_emailed_once_a_week()
    {
        $this->artisan('email:canvasSyncAdmins')->assertExitCode(0);
        Mail::assertSent(CanvasSyncPermissionsNeeded::class, function (CanvasSyncPermissionsNeeded $mail) {
            return $mail->hasTo('canvas-admin@school.edu') && $mail->ltiRegistrationId === $this->lti_registration_id;
        });
        $this->assertNotNull($this->registration()->canvas_sync_admin_emailed_at);

        //not again within the week, unless forced
        $this->artisan('email:canvasSyncAdmins');
        Mail::assertSent(CanvasSyncPermissionsNeeded::class, 1);
        $this->artisan('email:canvasSyncAdmins --force');
        Mail::assertSent(CanvasSyncPermissionsNeeded::class, 2);
    }

    #[Test]
    public function one_school_can_be_emailed_by_campus_id()
    {
        $campus_id = DB::table('lti_registrations')->value('campus_id');
        $this->artisan("email:canvasSyncAdmins --campus=$campus_id")->assertExitCode(0);
        Mail::assertSent(CanvasSyncPermissionsNeeded::class, 1);

        Mail::fake();
        $this->artisan('email:canvasSyncAdmins --campus=no-such-campus')->assertExitCode(1);
        Mail::assertNothingSent();
    }

    #[Test]
    public function the_lms_status_email_button_emails_the_admin_once_a_week_unless_forced()
    {
        $admin = factory(\App\User::class)->create(['email' => 'me@me.com', 'role' => 2]);
        $this->actingAs($admin)
            ->postJson("/api/lms-status/$this->lti_registration_id/email-canvas-sync-admin")
            ->assertJson(['type' => 'success']);
        Mail::assertSent(CanvasSyncPermissionsNeeded::class, 1);

        $this->actingAs($admin)
            ->postJson("/api/lms-status/$this->lti_registration_id/email-canvas-sync-admin")
            ->assertJson(['type' => 'info', 'skipped' => true]);
        Mail::assertSent(CanvasSyncPermissionsNeeded::class, 1);

        $this->actingAs($admin)
            ->postJson("/api/lms-status/$this->lti_registration_id/email-canvas-sync-admin", ['force' => true])
            ->assertJson(['type' => 'success']);
        Mail::assertSent(CanvasSyncPermissionsNeeded::class, 2);
    }

    #[Test]
    public function only_admins_can_use_the_lms_status_email_button()
    {
        $this->actingAs($this->instructor)
            ->postJson("/api/lms-status/$this->lti_registration_id/email-canvas-sync-admin")
            ->assertJson(['type' => 'error']);
        Mail::assertNothingSent();
    }

    #[Test]
    public function admins_are_not_emailed_when_their_canvas_is_not_up()
    {
        DB::table('lms_status_checks')->insert(['lti_registration_id' => $this->lti_registration_id,
            'checked_at' => now(),
            'status' => 'down',
            'error' => 'Could not connect']);
        $this->artisan('email:canvasSyncAdmins --force')->assertExitCode(0);
        Mail::assertNothingSent();

        DB::table('lms_status_checks')->delete();
        $this->artisan('email:canvasSyncAdmins')->assertExitCode(0);
        Mail::assertNothingSent();
    }

    #[Test]
    public function the_email_names_the_api_key()
    {
        DB::table('lti_registrations')->update(['api_key' => '10000000000123']);
        $this->artisan('email:canvasSyncAdmins');
        Mail::assertSent(CanvasSyncPermissionsNeeded::class, function (CanvasSyncPermissionsNeeded $mail) {
            return str_contains($mail->render(), '10000000000123');
        });
    }

    #[Test]
    public function schools_already_ready_are_skipped()
    {
        DB::table('lti_registrations')->update(['canvas_sync_ready' => 1]);
        $this->artisan('email:canvasSyncAdmins');
        Mail::assertNothingSent();
    }

    #[Test]
    public function a_test_email_goes_only_to_the_given_address_and_records_nothing()
    {
        $this->artisan('email:canvasSyncAdmins --test=me@libretexts.org')->assertExitCode(0);
        Mail::assertSent(CanvasSyncPermissionsNeeded::class, function (CanvasSyncPermissionsNeeded $mail) {
            return $mail->hasTo('me@libretexts.org') && !$mail->hasTo('canvas-admin@school.edu');
        });
        $this->assertNull($this->registration()->canvas_sync_admin_emailed_at);
    }

    #[Test]
    public function opening_the_confirmation_link_does_not_confirm_but_the_button_does()
    {
        //email scanners open links: that alone mustn't mark the school ready
        $this->get($this->confirmUrl())
            ->assertOk()
            ->assertSee('Check my setup', false)
            ->assertSee('Not confirmed yet', false);
        $this->assertEquals(0, $this->registration()->canvas_sync_ready);

        $this->post($this->confirmUrl())
            ->assertOk()
            ->assertSee('now available to your instructors', false);
        $this->assertEquals(1, $this->registration()->canvas_sync_ready);
    }

    #[Test]
    public function the_admin_can_check_their_setup_without_signing_in()
    {
        \Illuminate\Support\Facades\Cache::flush();
        //two sync permissions still missing: listed by the names Canvas's key page uses
        $missing = array_slice(\App\Services\Canvas\CanvasCourseContext::SYNC_SCOPES, 0, 2);
        $this->canvas_auth_location = \App\Services\Canvas\CanvasScopeProbe::redirectUri() . '?' . http_build_query(['error' => 'invalid_scope',
                'error_description' => 'A requested scope is invalid. The following scopes were requested, but not granted: ' . implode(' and ', $missing)]);
        $page = $this->post($this->confirmUrl(), ['action' => 'check'])->assertOk();
        $page->assertSee('Not done yet', false);
        foreach ($missing as $scope) {
            $page->assertSee(\App\Services\Canvas\CanvasSyncPermission::scopeNames()[$scope], false);
        }
        $this->assertEquals(0, $this->registration()->canvas_sync_ready);

        //checking again straight away doesn't ask Canvas again
        $this->post($this->confirmUrl(), ['action' => 'check'])->assertOk()->assertSee('wait 30 seconds', false);

        //all enabled: the school is ready, without the manual confirmation
        \Illuminate\Support\Facades\Cache::flush();
        $this->canvas_auth_location = 'https://school.instructure.com/login';
        $this->post($this->confirmUrl(), ['action' => 'check'])
            ->assertOk()
            ->assertSee("You're all set", false);
        $this->assertEquals(1, $this->registration()->canvas_sync_ready);
        //and the page says so the next time it's opened
        $this->get($this->confirmUrl())->assertSee("You're all set", false);
    }

    #[Test]
    public function a_tampered_link_cannot_check_another_school()
    {
        $tampered = str_replace("admin-confirm/$this->lti_registration_id", 'admin-confirm/' . ($this->lti_registration_id + 1), $this->confirmUrl());
        $this->post($tampered, ['action' => 'check'])->assertForbidden();
        $this->get($tampered)->assertForbidden();
    }

    #[Test]
    public function a_link_whose_ampersand_was_encoded_twice_still_works()
    {
        $mangled = str_replace('&signature=', '&amp;signature=', $this->confirmUrl());
        $this->get($mangled)->assertOk();
        $this->post($mangled)->assertOk()->assertSee('now available to your instructors', false);
        $this->assertEquals(1, $this->registration()->canvas_sync_ready);
    }

    #[Test]
    public function a_tampered_or_expired_link_is_refused()
    {
        $tampered = str_replace("admin-confirm/$this->lti_registration_id", 'admin-confirm/' . ($this->lti_registration_id + 1), $this->confirmUrl());
        $this->post($tampered)->assertForbidden();
        $expired = URL::temporarySignedRoute('canvas-sync.admin-confirm', now()->subDay(), ['ltiRegistration' => $this->lti_registration_id]);
        $this->post($expired)->assertForbidden();
        $this->assertEquals(0, $this->registration()->canvas_sync_ready);
    }

    #[Test]
    public function instructors_only_see_the_sync_switch_once_their_school_is_ready()
    {
        $this->course->update(['lms_sync_enabled' => 0]);
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['ready' => false, 'enabled' => false]);

        $this->post($this->confirmUrl());
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['ready' => true]);
    }
}
