<?php

namespace Tests\Feature;

use App\Jobs\ProcessCanvasAssignmentSync;
use App\Mail\CanvasSyncPermissionsNeeded;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Finding out automatically whether a school's Canvas allows the sync (App\Services\Canvas\CanvasSyncPermission):
 * turning the sync on asks Canvas for the sync's endpoints; a grant marks the school ready, a refusal emails its
 * Canvas admin.  This school starts not ready, and the instructor's token was granted without the sync's endpoints.
 */
class CanvasSyncPermissionTest extends TestCase
{
    use CanvasSyncSetup;

    public function setup(): void
    {
        parent::setUp();
        Bus::fake();
        Mail::fake();
        $this->setUpCanvasCourse();
        DB::table('lti_registrations')->update(['canvas_sync_ready' => 0, 'admin_email' => 'canvas-admin@school.edu']);
        DB::table('lms_access_tokens')->update(['sync_scopes' => 0]);
        $this->course->update(['lms_sync_enabled' => 0]);
    }

    private function registration()
    {
        return DB::table('lti_registrations')->first();
    }

    #[Test]
    public function turning_the_sync_on_first_sends_the_instructor_to_canvas_for_the_sync_permissions()
    {
        $response = $this->actingAs($this->instructor)
            ->patchJson("/api/canvas-sync/courses/{$this->course->id}", ['enabled' => true])
            ->assertJson(['type' => 'permission']);
        $url = urldecode($response->json('oauth_url'));
        $this->assertStringContainsString("state={$this->course->id}-sync", $url);
        $this->assertStringContainsString('url:GET|/api/v1/courses/:course_id/sections', $url);
        $this->assertStringContainsString('url:GET|/api/v1/courses/:course_id/assignments', $url);
        //not on until Canvas says yes
        $this->assertEquals(0, $this->course->fresh()->lms_sync_enabled);
    }

    #[Test]
    public function the_usual_grant_access_link_is_unchanged_for_a_school_that_is_not_ready()
    {
        \Illuminate\Support\Facades\Storage::fake('s3');
        $url = urldecode($this->actingAs($this->instructor)
            ->getJson("/api/lms-api/oauth-url/{$this->course->id}")
            ->json('oauth_url'));
        $this->assertStringContainsString("state={$this->course->id}&", $url);
        $this->assertStringNotContainsString('sections', $url);
    }

    #[Test]
    public function when_canvas_grants_the_permissions_the_school_is_ready_and_the_instructor_chooses_the_first_sync()
    {
        $this->canvas_responses['POST /login/oauth2/token'] = ['access_token' => 'new-access-token', 'refresh_token' => 'new-refresh-token'];
        $this->actingAs($this->instructor)
            ->getJson("/api/lms-api/access-token/course/{$this->course->id}/code/abc123?sync=1")
            ->assertJson(['type' => 'success', 'canvas_sync_choose' => true]);

        $this->assertEquals(1, $this->registration()->canvas_sync_ready);
        $this->assertEquals(1, DB::table('lms_access_tokens')->where('user_id', $this->instructor->id)->value('sync_scopes'));
        //the sync is turned on from the course page, once the instructor has chosen how the first sync goes
        $this->assertEquals(0, $this->course->fresh()->lms_sync_enabled);
        Bus::assertNotDispatched(ProcessCanvasAssignmentSync::class);
        Mail::assertNothingSent();
    }

    #[Test]
    public function reconnecting_while_the_sync_is_on_keeps_it_running()
    {
        $this->course->update(['lms_sync_enabled' => 1]);
        $this->canvas_responses['POST /login/oauth2/token'] = ['access_token' => 'new-access-token', 'refresh_token' => 'new-refresh-token'];
        $response = $this->actingAs($this->instructor)
            ->getJson("/api/lms-api/access-token/course/{$this->course->id}/code/abc123?sync=1")
            ->assertJson(['type' => 'success']);
        $this->assertArrayNotHasKey('canvas_sync_choose', $response->json());
        $this->assertEquals(1, $this->course->fresh()->lms_sync_enabled);
        Bus::assertDispatched(ProcessCanvasAssignmentSync::class);
    }

    #[Test]
    public function when_canvas_refuses_the_permissions_the_admin_is_emailed_once_a_week()
    {
        $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/permission-refused",
                ['error' => 'invalid_scope', 'error_description' => 'A requested scope is invalid'])
            ->assertJson(['type' => 'info']);

        $this->assertEquals(0, $this->registration()->canvas_sync_ready);
        $this->assertNotNull($this->registration()->canvas_sync_refused_at);
        $this->assertEquals(0, $this->course->fresh()->lms_sync_enabled);
        Mail::assertSent(CanvasSyncPermissionsNeeded::class, function (CanvasSyncPermissionsNeeded $mail) {
            return $mail->hasTo('canvas-admin@school.edu') && $mail->hasCc($this->instructor->email);
        });

        //asked again within the week: no second email
        $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/permission-refused", ['error' => 'invalid_scope'])
            ->assertJson(['type' => 'info']);
        Mail::assertSent(CanvasSyncPermissionsNeeded::class, 1);

        //a week later: emailed again
        DB::table('lti_registrations')->update(['canvas_sync_admin_emailed_at' => now()->subDays(8)]);
        $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/permission-refused", ['error' => 'invalid_scope']);
        Mail::assertSent(CanvasSyncPermissionsNeeded::class, 2);
    }

    #[Test]
    public function the_permissions_canvas_refused_are_saved_and_cleared_once_granted()
    {
        $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/permission-refused",
                ['error' => 'invalid_scope',
                    'error_description' => 'A requested scope is invalid. The following scopes were requested, but not granted: url:GET|/api/v1/courses/:course_id/sections, url:POST|/api/v1/courses/:course_id/rubrics']);
        $this->assertEquals(['url:GET|/api/v1/courses/:course_id/sections', 'url:POST|/api/v1/courses/:course_id/rubrics'],
            json_decode($this->registration()->canvas_sync_missing_scopes, true));

        $this->canvas_responses['POST /login/oauth2/token'] = ['access_token' => 'new-access-token', 'refresh_token' => 'new-refresh-token'];
        $this->actingAs($this->instructor)->getJson("/api/lms-api/access-token/course/{$this->course->id}/code/abc123?sync=1");
        $this->assertNull($this->registration()->canvas_sync_missing_scopes);
    }

    #[Test]
    public function a_school_refused_before_is_noticed_once_its_admin_has_made_the_change()
    {
        DB::table('lti_registrations')->update(['canvas_sync_refused_at' => now()->subDay()]);
        $this->canvas_responses['POST /login/oauth2/token'] = ['access_token' => 'new-access-token', 'refresh_token' => 'new-refresh-token'];
        $this->actingAs($this->instructor)
            ->getJson("/api/lms-api/access-token/course/{$this->course->id}/code/abc123?sync=1");
        $this->assertEquals(1, $this->registration()->canvas_sync_ready);
        $this->assertNull($this->registration()->canvas_sync_refused_at);
    }

    #[Test]
    public function other_errors_from_canvas_are_shown_and_nobody_is_emailed()
    {
        $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/permission-refused",
                ['error' => 'access_denied', 'error_description' => 'The user denied the request'])
            ->assertJson(['type' => 'error']);
        Mail::assertNothingSent();
        $this->assertNull($this->registration()->canvas_sync_refused_at);
    }

    #[Test]
    public function when_adapt_cannot_reach_the_admin_the_instructor_gets_their_address_and_a_ready_email()
    {
        Mail::shouldReceive('to')->andThrow(new \Exception('Mail server down'));
        $response = $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/permission-refused", ['error' => 'invalid_scope'])
            ->assertJson(['type' => 'info', 'admin_email' => 'canvas-admin@school.edu']);
        $this->assertStringContainsString('please send them the request below', $response->json('message'));
        $mailto = urldecode($response->json('mailto'));
        $this->assertStringStartsWith('mailto:canvas-admin@school.edu?subject=', $mailto);
        $this->assertStringContainsString('url:GET|/api/v1/courses/:course_id/sections', $mailto);
        $this->assertNull(DB::table('lti_registrations')->value('canvas_sync_admin_emailed_at'));
    }

    #[Test]
    public function a_school_with_no_admin_email_is_told_to_contact_us()
    {
        DB::table('lti_registrations')->update(['admin_email' => '']);
        $response = $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/permission-refused", ['error' => 'invalid_scope'])
            ->assertJson(['type' => 'info']);
        $this->assertStringContainsString('Please contact us', $response->json('message'));
        $this->assertNull($response->json('mailto'));
        Mail::assertNothingSent();
    }

    #[Test]
    public function only_the_course_owner_can_report_a_refusal()
    {
        $other_instructor = factory(\App\User::class)->create();
        $this->actingAs($other_instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/permission-refused", ['error' => 'invalid_scope'])
            ->assertJson(['type' => 'error']);
        Mail::assertNothingSent();
        $this->assertNull($this->registration()->canvas_sync_refused_at);
    }

    private function syncStatus()
    {
        return $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['type' => 'success']);
    }

    #[Test]
    public function a_school_whose_admin_has_not_been_asked_shows_no_sync_controls()
    {
        $this->syncStatus()->assertJson(['ready' => false, 'enabled' => false, 'waiting_on_admin' => false]);
    }

    #[Test]
    public function a_ready_school_is_not_waiting_on_its_admin()
    {
        DB::table('lti_registrations')->update(['canvas_sync_ready' => 1, 'canvas_sync_admin_emailed_at' => now()->subDay()]);
        $this->syncStatus()->assertJson(['ready' => true, 'waiting_on_admin' => false]);
    }

    #[Test]
    public function once_the_admin_has_been_emailed_instructors_can_check_again()
    {
        DB::table('lti_registrations')->update(['canvas_sync_admin_emailed_at' => now()->subDay()]);
        $this->syncStatus()->assertJson(['ready' => false, 'waiting_on_admin' => true]);

        //"Check again" goes to Canvas for the sync's permissions
        $url = urldecode($this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/permission-url")
            ->assertJson(['type' => 'success'])
            ->json('oauth_url'));
        $this->assertStringContainsString("state={$this->course->id}-sync", $url);
        $this->assertStringContainsString('url:GET|/api/v1/courses/:course_id/sections', $url);
    }

    #[Test]
    public function after_canvas_refuses_the_instructor_is_told_to_check_again_later()
    {
        $response = $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/permission-refused", ['error' => 'invalid_scope'])
            ->assertJson(['type' => 'info']);
        $this->assertStringContainsString('Check again', $response->json('message'));
        $this->syncStatus()->assertJson(['ready' => false, 'enabled' => false, 'waiting_on_admin' => true]);

        //checking again before the admin has made the change: refused again, but the admin isn't emailed again
        $response = $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/permission-refused", ['error' => 'invalid_scope'])
            ->assertJson(['type' => 'info']);
        $this->assertStringContainsString('Check again', $response->json('message'));
        Mail::assertSent(CanvasSyncPermissionsNeeded::class, 1);
        $this->syncStatus()->assertJson(['waiting_on_admin' => true]);
    }

    #[Test]
    public function checking_again_once_the_admin_has_fixed_the_key_makes_the_sync_available()
    {
        //what happened on staging: refused, admin fixed the key, the school is still marked not ready
        DB::table('lti_registrations')->update(['canvas_sync_refused_at' => now()->subHour(),
            'canvas_sync_admin_emailed_at' => now()->subHour(),
            'canvas_sync_missing_scopes' => json_encode(['url:PUT|/api/v1/courses/:course_id/assignments/:id'])]);
        $this->syncStatus()->assertJson(['waiting_on_admin' => true]);

        //Canvas grants the sync's permissions this time
        $this->canvas_responses['POST /login/oauth2/token'] = ['access_token' => 'new-access-token', 'refresh_token' => 'new-refresh-token'];
        $this->actingAs($this->instructor)
            ->getJson("/api/lms-api/access-token/course/{$this->course->id}/code/abc123?sync=1")
            ->assertJson(['type' => 'success', 'canvas_sync_choose' => true]);

        $this->assertEquals(1, $this->registration()->canvas_sync_ready);
        $this->assertNull($this->registration()->canvas_sync_refused_at);
        $this->assertNull($this->registration()->canvas_sync_missing_scopes);
        Mail::assertNothingSent();
        //the switch is there, ready for the instructor to turn on (choosing how the first sync goes)
        $this->syncStatus()->assertJson(['ready' => true, 'enabled' => false, 'waiting_on_admin' => false, 'needs_permission' => false]);
    }

    #[Test]
    public function a_course_whose_school_stops_allowing_the_sync_is_paused_and_catches_up_after_check_again()
    {
        //the sync was on, then Canvas refused for another course at the school (e.g. the admin edited the key)
        $this->course->update(['lms_sync_enabled' => 1]);
        DB::table('lti_registrations')->update(['canvas_sync_ready' => 0, 'canvas_sync_refused_at' => now()]);
        $this->syncStatus()->assertJson(['enabled' => true, 'ready' => false, 'paused' => true]);

        //Check again: Canvas grants the permissions now, so the school is ready and the sync carries on
        $this->canvas_responses['POST /login/oauth2/token'] = ['access_token' => 'new-access-token', 'refresh_token' => 'new-refresh-token'];
        $response = $this->actingAs($this->instructor)
            ->getJson("/api/lms-api/access-token/course/{$this->course->id}/code/abc123?sync=1")
            ->assertJson(['type' => 'success']);
        $this->assertArrayNotHasKey('canvas_sync_choose', $response->json());
        $this->assertEquals(1, $this->registration()->canvas_sync_ready);
        Bus::assertDispatched(ProcessCanvasAssignmentSync::class);
        $this->syncStatus()->assertJson(['enabled' => true, 'ready' => true, 'paused' => false]);
    }

    #[Test]
    public function a_course_with_the_sync_off_is_not_paused()
    {
        DB::table('lti_registrations')->update(['canvas_sync_ready' => 0]);
        $this->syncStatus()->assertJson(['enabled' => false, 'paused' => false]);
    }
}
