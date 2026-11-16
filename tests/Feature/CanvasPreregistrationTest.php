<?php

namespace Tests\Feature;

use App\Assignment;
use App\Enrollment;
use App\LtiGradePassback;
use App\Section;
use App\Services\Canvas\CanvasCourseContext;
use App\Services\Canvas\CanvasPreregistration;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Students in a synced Canvas course are added to ADAPT before they open it, and their scores go back to Canvas
 * without a launch (App\Services\Canvas\CanvasPreregistration).
 */
class CanvasPreregistrationTest extends TestCase
{
    use DatabaseTransactions;
    use CanvasSyncSetup;

    const LEARNER = 'http://purl.imsglobal.org/vocab/lis/v2/membership#Learner';

    public function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Cache::flush();
        //scores released: with the sync on, grades are held until then (CanvasGradeReleaseTest)
        $this->setUpCanvasCourse(['show_scores' => 1]);
        DB::table('sections')->where('id', $this->section->id)->update(['lms_section_id' => '70']);
        $fake = factory(User::class)->create(['role' => 3, 'fake_student' => 1]);
        factory(Enrollment::class)->create(['user_id' => $fake->id, 'section_id' => $this->section->id, 'course_id' => $this->course->id]);
        $this->canvas_assignment['lti_context_id'] = 'rl-555';
        $this->canvas_lti->line_items = [['id' => 'https://canvas.example.edu/api/lti/courses/100/line_items/9',
            'resourceLinkId' => 'rl-555', 'label' => 'HW (ADAPT)', 'scoreMaximum' => 10]];
        $this->canvas_lti->members = [
            ['user_id' => 'sub-teacher', 'name' => 'Teacher', 'email' => $this->instructor->email,
                'roles' => ['http://purl.imsglobal.org/vocab/lis/v2/membership#Instructor']],
            ['user_id' => 'sub-new', 'given_name' => 'Nia', 'family_name' => 'New', 'email' => 'Nia.New@school.edu', 'roles' => [self::LEARNER]],
            ['user_id' => 'sub-view', 'name' => 'Test Student', 'roles' => [self::LEARNER, 'http://purl.imsglobal.org/vocab/lti/system/person#TestUser']],
            ['user_id' => 'sub-noemail', 'name' => 'No Email', 'roles' => [self::LEARNER]],
            ['user_id' => 'sub-1', 'name' => 'Student One', 'email' => $this->student_1->email, 'roles' => [self::LEARNER]]];
        $this->canvas_responses['GET /api/v1/courses/100/users/lti_1_3_id:sub-new'] =
            ['id' => 950, 'email' => 'nia.new@school.edu',
                'enrollments' => [['type' => 'StudentEnrollment', 'enrollment_state' => 'active', 'course_section_id' => 70]]];
    }

    private function preregister(): array
    {
        return (new CanvasPreregistration())->sync($this->course->fresh(), new CanvasCourseContext($this->course->fresh()));
    }

    private function nia(): ?User
    {
        return User::where('email', 'nia.new@school.edu')->first();
    }

    #[Test]
    public function a_canvas_student_who_has_not_opened_adapt_is_added_in_their_matched_section()
    {
        $counts = $this->preregister();
        $this->assertEquals(1, $counts['added']);
        $nia = $this->nia();
        $this->assertNotNull($nia);
        $this->assertEquals(3, $nia->role);
        $this->assertEquals('sub-new', $nia->lms_user_id);
        $this->assertEquals(['Nia', 'New'], [$nia->first_name, $nia->last_name]);
        $this->assertEquals($this->section->id, DB::table('enrollments')->where('course_id', $this->course->id)->where('user_id', $nia->id)->value('section_id'));
        $this->assertTrue(DB::table('canvas_roster_changes')->where('user_id', $nia->id)->where('kind', 'added')->exists());
        //Canvas's own Test Student, students without an email, and the teacher aren't added
        $this->assertFalse(User::whereIn('lms_user_id', ['sub-view', 'sub-noemail', 'sub-teacher'])->exists());
        $this->assertEquals(0, DB::table('enrollments')->where('course_id', $this->course->id)->where('user_id', $this->instructor->id)->count());
    }

    #[Test]
    public function a_student_already_in_adapt_keeps_one_account()
    {
        $this->preregister();
        $this->assertEquals(1, User::where('email', $this->student_1->email)->count());
        $this->assertEquals(0, (int)DB::table('canvas_preregistrations')->where('user_id', $this->student_1->id)->value('created_account'));
        $this->assertEquals(0, $this->preregister()['added']);
    }

    #[Test]
    public function a_student_unenrolled_in_adapt_but_still_in_canvas_is_enrolled_again()
    {
        $this->preregister();
        $nia = $this->nia();
        //e.g. their ADAPT section was deleted
        DB::table('enrollments')->where('course_id', $this->course->id)->where('user_id', $nia->id)->delete();
        $counts = $this->preregister();
        $this->assertEquals(1, $counts['linked']);
        $this->assertEquals(1, DB::table('enrollments')->where('course_id', $this->course->id)->where('user_id', $nia->id)->count());
        $this->assertEquals(1, User::where('email', 'nia.new@school.edu')->count());
        $this->assertEquals(1, DB::table('canvas_preregistrations')->where('course_id', $this->course->id)->where('user_id', $nia->id)->count());
    }

    #[Test]
    public function scores_of_students_who_have_not_launched_go_to_canvas()
    {
        $this->preregister();
        $nia = $this->nia();
        $launch = $this->assignment->ltiLaunchesByUserId()[$nia->id] ?? null;
        $this->assertNotNull($launch);
        $this->assertEquals(CanvasPreregistration::LAUNCH_ID, $launch->launch_id);

        (new LtiGradePassback())->passBackByUserIdAndAssignmentId(7, $launch);
        $this->assertEquals('https://canvas.example.edu/api/lti/courses/100/line_items/9', $this->canvas_lti->posted[0][0]);
        $this->assertEquals('sub-new', $this->canvas_lti->posted[0][1]['userId']);
        $this->assertEquals(7, $this->canvas_lti->posted[0][1]['scoreGiven']);
        $this->assertEquals('success', DB::table('lti_grade_passbacks')->where('user_id', $nia->id)->value('status'));
    }

    #[Test]
    public function scores_canvas_refuses_while_unpublished_are_sent_again_at_the_next_sync()
    {
        $this->preregister();
        $nia = $this->nia();
        $this->canvas_lti->answer = ['errors' => ['type' => 'unprocessable_entity', 'message' => 'This assignment is still unpublished']];
        (new LtiGradePassback())->passBackByUserIdAndAssignmentId(5, $this->assignment->ltiLaunchesByUserId()[$nia->id]);
        $row = DB::table('lti_grade_passbacks')->where('user_id', $nia->id)->first();
        $this->assertEquals('error', $row->status);
        $this->assertStringContainsString('unpublished', $row->message);

        $this->canvas_lti->answer = ['resultUrl' => 'https://canvas.example.edu/results/2'];
        $this->assertEquals(1, CanvasPreregistration::retryHeld($this->course->fresh()));
        $this->assertEquals('success', DB::table('lti_grade_passbacks')->where('user_id', $nia->id)->value('status'));
    }

    #[Test]
    public function the_students_page_marks_students_who_have_not_started()
    {
        $this->preregister();
        $nia = $this->nia();
        $response = $this->actingAs($this->instructor)->getJson("/api/enrollments/{$this->course->id}/details");
        $this->assertTrue($response->json('canvas_roster.preregister'));
        $this->assertContains($nia->id, $response->json('canvas_roster.not_started_user_ids'));

        CanvasPreregistration::launched($nia->id, $this->course->id);
        $response = $this->actingAs($this->instructor)->getJson("/api/enrollments/{$this->course->id}/details");
        $this->assertNotContains($nia->id, $response->json('canvas_roster.not_started_user_ids'));
    }

    #[Test]
    public function a_student_added_from_canvas_without_a_libreone_id_can_submit()
    {
        $this->preregister();
        $nia = $this->nia();
        $this->assertNull($nia->central_identity_id);
        //the LibreOne lookup can't work (no key on dev; no LibreOne account in production): not needed to submit
        DB::table('key_secrets')->where('key', 'adapt_production')->delete();
        \Illuminate\Support\Facades\Http::fake(['one.libretexts.org/*' => \Illuminate\Support\Facades\Http::response([], 404)]);
        //open now, whatever today's date is: ADAPT's due-date check uses PHP's time(), which travelTo() doesn't move
        DB::table('assign_to_timings')->where('assignment_id', $this->assignment->id)->update([
            'available_from' => now()->subDay()->format('Y-m-d H:i:s'),
            'due' => now()->addWeek()->format('Y-m-d H:i:s'),
            'final_submission_deadline' => null]);
        //(students can't submit once scores are released)
        $this->assignment->update(['show_scores' => 0]);
        $this->actingAs($nia)
            ->getJson("/api/submissions/can-submit/assignment/{$this->assignment->id}/question/{$this->question_1->id}/is-forge/0")
            ->assertJson(['type' => 'success']);
    }

    #[Test]
    public function the_libreone_lookup_reports_an_error_instead_of_failing()
    {
        $this->preregister();
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['error' => 'not found'], 404)]);
        $this->assertEquals('error', $this->nia()->updateCentralIdentityId()['type']);
        $this->assertNull($this->nia()->central_identity_id);
    }

    #[Test]
    public function auto_provision_uses_an_existing_libreone_account()
    {
        //a fresh fake: CanvasSyncSetup's Canvas fake answers anything it doesn't know with a 404, and the first fake wins
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
        \Illuminate\Support\Facades\Http::fake(['*/auth/auto-provision' => \Illuminate\Support\Facades\Http::response(['errors' => [[
            'status' => '409', 'code' => 'resource_conflict', 'title' => 'Conflict', 'detail' => 'User already exists',
            'additional' => ['central_identity_id' => '4cb68333-7903-4b39-948f-460854643f2c']]]], 409)]);
        $oidc = new \App\OIDC();
        foreach (['username' => 'adapt_staging', 'password' => 'secret'] as $property => $value) {
            $reflection = new \ReflectionProperty($oidc, $property);
            $reflection->setAccessible(true);
            $reflection->setValue($oidc, $value);
        }
        $result = $oidc->autoProvision(['email' => 'nia.new@school.edu', 'first_name' => 'Nia', 'last_name' => 'New',
            'user_type' => 'student', 'time_zone' => 'America/Los_Angeles']);
        $this->assertEquals('success', $result['type']);
        $this->assertEquals('4cb68333-7903-4b39-948f-460854643f2c', $result['central_identity_id']);
    }

    #[Test]
    public function auto_provision_does_not_reuse_a_libreone_account_another_adapt_account_has()
    {
        factory(\App\User::class)->create(['central_identity_id' => '4cb68333-7903-4b39-948f-460854643f2c']);
        //a fresh fake: CanvasSyncSetup's Canvas fake answers anything it doesn't know with a 404, and the first fake wins
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
        \Illuminate\Support\Facades\Http::fake(['*/auth/auto-provision' => \Illuminate\Support\Facades\Http::response(['errors' => [[
            'status' => '409', 'code' => 'resource_conflict', 'title' => 'Conflict', 'detail' => 'User already exists',
            'additional' => ['central_identity_id' => '4cb68333-7903-4b39-948f-460854643f2c']]]], 409)]);
        $oidc = new \App\OIDC();
        foreach (['username' => 'adapt_staging', 'password' => 'secret'] as $property => $value) {
            $reflection = new \ReflectionProperty($oidc, $property);
            $reflection->setAccessible(true);
            $reflection->setValue($oidc, $value);
        }
        $result = $oidc->autoProvision(['email' => 'nia.new@school.edu', 'first_name' => 'Nia', 'last_name' => 'New',
            'user_type' => 'student', 'time_zone' => 'America/Los_Angeles']);
        $this->assertEquals('error', $result['type']);
        $this->assertArrayNotHasKey('central_identity_id', $result);
    }

    #[Test]
    public function other_auto_provision_errors_are_still_errors()
    {
        //a fresh fake: CanvasSyncSetup's Canvas fake answers anything it doesn't know with a 404, and the first fake wins
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
        \Illuminate\Support\Facades\Http::fake(['*/auth/auto-provision' => \Illuminate\Support\Facades\Http::response(['errors' => [['status' => '400']]], 400)]);
        $oidc = new \App\OIDC();
        foreach (['username' => 'adapt_staging', 'password' => 'secret'] as $property => $value) {
            $reflection = new \ReflectionProperty($oidc, $property);
            $reflection->setAccessible(true);
            $reflection->setValue($oidc, $value);
        }
        $this->assertEquals('error', $oidc->autoProvision(['email' => 'x@school.edu'])['type']);
    }
}
