<?php

namespace Tests\Feature;

use App\Enrollment;
use App\LtiGradePassback;
use App\Services\Canvas\CanvasAssignmentSync;
use App\Services\Canvas\CanvasCourseContext;
use App\Services\Canvas\CanvasPreregistration;
use App\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * With the Canvas sync on, grades go to Canvas only once scores are released in ADAPT; hiding them again removes
 * them from Canvas (LtiGradePassback::heldUntilReleased, CanvasAssignmentSync::_holdOrReleaseGrades).  Uses a
 * student added from the Canvas roster, whose scores go through the fake LTI services.
 */
class CanvasGradeVisibilityTest extends TestCase
{
    use CanvasSyncSetup;

    const LEARNER = 'http://purl.imsglobal.org/vocab/lis/v2/membership#Learner';

    /** @var User */
    private $nia;

    public function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Cache::flush();
        //automatic passback: released scores are sent without the instructor clicking anything
        $this->setUpCanvasCourse(['show_scores' => 0, 'lms_grade_passback' => 'automatic']);
        DB::table('sections')->where('id', $this->section->id)->update(['lms_section_id' => '70']);
        $fake = factory(User::class)->create(['role' => 3, 'fake_student' => 1]);
        factory(Enrollment::class)->create(['user_id' => $fake->id, 'section_id' => $this->section->id, 'course_id' => $this->course->id]);
        $this->canvas_assignment['lti_context_id'] = 'rl-555';
        $this->canvas_lti->line_items = [['id' => 'https://canvas.example.edu/api/lti/courses/100/line_items/9',
            'resourceLinkId' => 'rl-555', 'label' => 'HW (ADAPT)', 'scoreMaximum' => 10]];
        $this->canvas_lti->members = [
            ['user_id' => 'sub-new', 'given_name' => 'Nia', 'family_name' => 'New', 'email' => 'Nia.New@school.edu', 'roles' => [self::LEARNER]]];
        $this->canvas_responses['GET /api/v1/courses/100/users/lti_1_3_id:sub-new'] =
            ['id' => 950, 'email' => 'nia.new@school.edu',
                'enrollments' => [['type' => 'StudentEnrollment', 'enrollment_state' => 'active', 'course_section_id' => 70]]];
        (new CanvasPreregistration())->sync($this->course->fresh(), new CanvasCourseContext($this->course->fresh()));
        $this->nia = User::where('email', 'nia.new@school.edu')->first();
    }

    private function passBack(float $score, $launch = null): void
    {
        (new LtiGradePassback())->passBackByUserIdAndAssignmentId($score, $launch ?: $this->launch());
    }

    private function launch()
    {
        return $this->assignment->fresh()->ltiLaunchesByUserId()[$this->nia->id];
    }

    private function sync(): void
    {
        $result = (new CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $this->assertEquals('success', $result['type'], json_encode($result));
    }

    private function passbackStatus(): ?string
    {
        return DB::table('lti_grade_passbacks')->where('user_id', $this->nia->id)->value('status');
    }

    #[Test]
    public function a_grade_waits_until_scores_are_released_then_goes_to_canvas()
    {
        $this->passBack(7);
        $this->assertEquals([], $this->canvas_lti->posted);
        $this->assertEquals(LtiGradePassback::HELD, $this->passbackStatus());
        //held grades aren't retried as failures
        $this->assertEquals(0, CanvasPreregistration::retryHeld($this->course->fresh()));

        $this->assignment->update(['show_scores' => 1]);
        $this->sync();
        $this->assertCount(1, $this->canvas_lti->posted);
        $this->assertEquals(7, $this->canvas_lti->posted[0][1]['scoreGiven']);
        $this->assertEquals('success', $this->passbackStatus());
        $this->assertEquals(1, DB::table('canvas_sync_changes')->where('item', 'grades')->where('direction', 'to_canvas')->count());

        //nothing changed: nothing sent again
        $this->sync();
        $this->assertCount(1, $this->canvas_lti->posted);
    }

    #[Test]
    public function hiding_scores_again_removes_the_grade_from_canvas_until_they_are_released()
    {
        $this->assignment->update(['show_scores' => 1]);
        $this->sync();
        $this->passBack(7);
        $this->assertEquals('success', $this->passbackStatus());

        $this->assignment->update(['show_scores' => 0]);
        $this->sync();
        $removed = end($this->canvas_lti->posted)[1];
        $this->assertArrayNotHasKey('scoreGiven', $removed);
        $this->assertEquals('NotReady', $removed['gradingProgress']);
        $this->assertEquals(LtiGradePassback::HELD, $this->passbackStatus());
        $this->assertEquals(7, DB::table('lti_grade_passbacks')->where('user_id', $this->nia->id)->value('score'));

        //re-graded while hidden: kept back
        $count = count($this->canvas_lti->posted);
        $this->passBack(8);
        $this->assertCount($count, $this->canvas_lti->posted);

        $this->assignment->update(['show_scores' => 1]);
        $this->sync();
        $this->assertEquals(8, end($this->canvas_lti->posted)[1]['scoreGiven']);
    }

    #[Test]
    public function assignments_that_always_show_scores_send_grades_straight_away()
    {
        $this->assignment->update(['assessment_type' => 'real time']);
        $this->passBack(7);
        $this->assertCount(1, $this->canvas_lti->posted);
    }

    #[Test]
    public function turning_the_sync_off_sends_grades_that_were_held()
    {
        $launch = $this->launch();
        $this->passBack(7, $launch);
        $this->assertEquals(LtiGradePassback::HELD, $this->passbackStatus());
        $this->assertEquals([], $this->canvas_lti->posted);

        //off: nothing would ever release them, so they go now, as they would have without the sync
        $this->actingAs($this->instructor)
            ->patchJson("/api/canvas-sync/courses/{$this->course->id}", ['enabled' => 0])
            ->assertJson(['type' => 'info']);
        $this->assertCount(1, $this->canvas_lti->posted);
        $this->assertEquals(7, $this->canvas_lti->posted[0][1]['scoreGiven']);
        $this->assertEquals('success', $this->passbackStatus());
    }

    #[Test]
    public function held_grades_stay_held_while_the_sync_still_applies()
    {
        $this->passBack(7);
        $this->assertEquals(0, LtiGradePassback::releaseStaleHolds());
        $this->assertEquals(LtiGradePassback::HELD, $this->passbackStatus());
        //the course no longer syncs (e.g. unlinked or the school isn't ready): the hourly run sends them
        $launches = LtiGradePassback::heldLaunches($this->course->id);
        $this->course->update(['lms_sync_enabled' => 0]);
        $this->assertEquals(1, LtiGradePassback::releaseStaleHolds(null, $launches));
        $this->assertCount(1, $this->canvas_lti->posted);
    }

    #[Test]
    public function without_the_sync_grades_go_as_before()
    {
        $launch = $this->launch();
        $this->course->update(['lms_sync_enabled' => 0]);
        $this->passBack(7, $launch);
        $this->assertCount(1, $this->canvas_lti->posted);
    }
}
