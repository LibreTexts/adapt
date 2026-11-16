<?php

namespace Tests\Feature;

use App\Assignment;
use App\Course;
use App\LtiLaunch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A Canvas course (or one assignment) that already uses ADAPT is copied into another Canvas course.  The copied
 * "(ADAPT)" assignments are new to ADAPT, so the instructor sees the "link this assignment" page.  Linking them to last
 * term's ADAPT assignments would send the new course's students there, so:
 *  - refused: an ADAPT course linked through the Canvas API to another Canvas course, an ended ADAPT course used with
 *    another Canvas course, and an assignment linked in another Canvas course;
 *  - confirmed first: sharing a current ADAPT course with a second Canvas course, and moving a link within the same
 *    Canvas course;
 *  - one click: a copy of the ADAPT course made for this Canvas course.
 */
class CopiedCanvasCourseLinkTest extends TestCase
{
    use CanvasSyncSetup;

    /** @var Assignment */
    private $assignment_2;

    public function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->setUpCanvasCourse(['name' => 'Points A']);
        //an LTI-only course, current, used last with the Canvas course "Canvas test" (unless a test changes that)
        DB::table('courses')->where('id', $this->course->id)->update(['name' => 'Chem 101',
            'lms' => 1,
            'lms_course_id' => null,
            'lms_sync_enabled' => 0,
            'lms_course_name' => 'Canvas test',
            'end_date' => now()->addMonths(2)]);
        DB::table('assignments')->where('id', $this->assignment->id)->update(['lms_assignment_id' => null]);
        $this->course->refresh();
        $this->assignment->refresh();
        $this->assignment_2 = factory(Assignment::class)->create(['course_id' => $this->course->id, 'name' => 'Points B', 'order' => 2]);
        //(an Import copies each assignment's dates)
        $timing_id = DB::table('assign_to_timings')->insertGetId(['assignment_id' => $this->assignment_2->id,
            'available_from' => '2026-11-20 16:00:00',
            'due' => '2026-12-04 07:59:00',
            'created_at' => now(),
            'updated_at' => now()]);
        DB::table('assign_to_groups')->insert(['assign_to_timing_id' => $timing_id,
            'group' => 'course',
            'group_id' => $this->course->id,
            'created_at' => now(),
            'updated_at' => now()]);
    }

    private function launch(string $context_id, string $title, string $canvas_course_id, string $resource_link_id,
                            ?string $canvas_assignment_id = null, ?int $assignment_id = null): LtiLaunch
    {
        $jwt_body['https://purl.imsglobal.org/spec/lti/claim/context'] = ['id' => $context_id, 'title' => $title];
        $jwt_body['https://purl.imsglobal.org/spec/lti-ags/claim/endpoint'] = [
            'lineitems' => "https://school.instructure.com/api/lti/courses/$canvas_course_id/line_items",
            'lineitem' => "https://school.instructure.com/api/lti/courses/$canvas_course_id/line_items/9"];
        $jwt_body['https://purl.imsglobal.org/spec/lti/claim/resource_link'] = ['id' => $resource_link_id, 'title' => 'Points A (ADAPT)'];
        if ($canvas_assignment_id) {
            $jwt_body['https://purl.imsglobal.org/spec/lti/claim/custom'] = ['canvas_assignment_id' => $canvas_assignment_id];
        }
        return LtiLaunch::create(['launch_id' => (string)Str::uuid(),
            'user_id' => $this->instructor->id,
            'assignment_id' => $assignment_id,
            'jwt_body' => json_encode($jwt_body)]);
    }

    private function asInstructorFrom(LtiLaunch $launch, string $canvas_assignment_name = 'Points A (ADAPT)')
    {
        return $this->actingAs($this->instructor)
            ->withSession(['lms_launch_id' => $launch->launch_id,
                'lms_assignment_name' => $canvas_assignment_name,
                'lms_course_name' => 'Copy test']);
    }

    private function link(LtiLaunch $launch, Assignment $assignment, string $resource_link_id, bool $confirmed = false)
    {
        return $this->asInstructorFrom($launch)
            ->postJson("/api/lti/link-assignment-to-lms/$assignment->id",
                ['lms_resource_link_id' => $resource_link_id, 'confirmed' => $confirmed]);
    }

    /** Points A is linked in the Canvas course "Canvas test" (context ctx-old, Canvas course 100). */
    private function usedInOldCanvasCourse(): void
    {
        DB::table('assignments')->where('id', $this->assignment->id)
            ->update(['lms_resource_link_id' => 'rl-old', 'lms_assignment_name' => 'Points A (ADAPT)']);
        $this->launch('ctx-old', 'Canvas test', '100', 'rl-old', null, $this->assignment->id);
    }

    private function events(): array
    {
        return DB::table('lti_link_events')->orderBy('id')->pluck('action')->toArray();
    }

    #[Test]
    public function sharing_a_current_course_with_a_second_canvas_course_needs_the_instructor_s_confirmation()
    {
        $this->usedInOldCanvasCourse();
        $launch = $this->launch('ctx-new', 'Copy test', '200', 'rl-new');
        $response = $this->link($launch, $this->assignment_2, 'rl-new')
            ->assertJson(['type' => 'confirm_needed', 'action' => 'share']);
        $this->assertStringContainsString('Chem 101 is already used with the Canvas course Canvas test', $response->json('message'));
        $this->assertStringContainsString('separate sections', $response->json('message'));
        $this->assertNull($this->assignment_2->fresh()->lms_resource_link_id);

        $this->link($launch, $this->assignment_2, 'rl-new', true)->assertJson(['type' => 'success']);
        $this->assertEquals('rl-new', $this->assignment_2->fresh()->lms_resource_link_id);
        $this->assertEquals(['share'], $this->events());
    }

    #[Test]
    public function an_ended_course_used_with_another_canvas_course_cannot_be_linked()
    {
        $this->usedInOldCanvasCourse();
        DB::table('courses')->where('id', $this->course->id)->update(['end_date' => now()->subMonth()]);
        $launch = $this->launch('ctx-new', 'Copy test', '200', 'rl-new');
        foreach ([false, true] as $confirmed) {
            $response = $this->link($launch, $this->assignment_2, 'rl-new', $confirmed)
                ->assertJson(['type' => 'link_refused']);
            $this->assertStringContainsString("this is last term's ADAPT course", $response->json('message'));
        }
        $this->assertNull($this->assignment_2->fresh()->lms_resource_link_id);
        $this->assertEquals([], $this->events());
    }

    #[Test]
    public function a_link_cannot_be_moved_from_another_canvas_course()
    {
        $this->usedInOldCanvasCourse();
        $launch = $this->launch('ctx-new', 'Copy test', '200', 'rl-new');
        foreach ([false, true] as $confirmed) {
            $response = $this->link($launch, $this->assignment, 'rl-new', $confirmed)
                ->assertJson(['type' => 'link_refused']);
            $this->assertStringContainsString("Links can't be moved from one Canvas course to another", $response->json('message'));
        }
        $this->assertEquals('rl-old', $this->assignment->fresh()->lms_resource_link_id);
    }

    #[Test]
    public function a_link_can_be_moved_within_the_same_canvas_course_once_confirmed()
    {
        $this->usedInOldCanvasCourse();
        $launch = $this->launch('ctx-old', 'Canvas test', '100', 'rl-recreated');
        $response = $this->link($launch, $this->assignment, 'rl-recreated')
            ->assertJson(['type' => 'confirm_needed', 'action' => 'move']);
        $this->assertStringContainsString('no longer used', $response->json('message'));
        $this->link($launch, $this->assignment, 'rl-recreated', true)->assertJson(['type' => 'success']);
        $this->assertEquals('rl-recreated', $this->assignment->fresh()->lms_resource_link_id);
        $this->assertEquals(['move'], $this->events());
    }

    #[Test]
    public function a_course_linked_to_another_canvas_course_through_the_api_cannot_be_used()
    {
        DB::table('courses')->where('id', $this->course->id)->update(['lms_course_id' => '100']);
        $launch = $this->launch('ctx-new', 'Copy test', '200', 'rl-new');
        foreach ([false, true] as $confirmed) {
            $response = $this->link($launch, $this->assignment, 'rl-new', $confirmed)
                ->assertJson(['type' => 'link_refused']);
            $this->assertStringContainsString('through the Canvas API', $response->json('message'));
        }
        $this->assertNull($this->assignment->fresh()->lms_resource_link_id);
    }

    #[Test]
    public function the_same_canvas_course_and_assignment_link_without_a_warning()
    {
        DB::table('courses')->where('id', $this->course->id)->update(['lms_course_id' => '100']);
        DB::table('assignments')->where('id', $this->assignment->id)->update(['lms_assignment_id' => '555']);
        $launch = $this->launch('ctx-old', 'Canvas test', '100', 'rl-1', '555');
        $this->link($launch, $this->assignment, 'rl-1')->assertJson(['type' => 'success']);
        $this->assertEquals('rl-1', $this->assignment->fresh()->lms_resource_link_id);
        $this->assertEquals('555', (string)$this->assignment->fresh()->lms_assignment_id);
        $this->assertEquals([], $this->events());
    }

    #[Test]
    public function a_fresh_course_links_without_a_warning()
    {
        $launch = $this->launch('ctx-new', 'Copy test', '200', 'rl-new');
        $this->link($launch, $this->assignment, 'rl-new')->assertJson(['type' => 'success']);
    }

    #[Test]
    public function the_link_page_is_told_which_courses_and_assignments_can_be_used()
    {
        $this->usedInOldCanvasCourse();
        $other_course = factory(Course::class)->create(['user_id' => $this->instructor->id, 'lms' => 1]);
        $launch = $this->launch('ctx-new', 'Copy test', '200', 'rl-new');
        $response = $this->asInstructorFrom($launch, 'Points B (ADAPT)')
            ->getJson('/api/lti/link-check')
            ->assertJson(['type' => 'success', 'canvas_course' => 'Copy test', 'canvas_assignment_name' => 'Points B']);
        $this->assertEquals('share', $response->json("courses.{$this->course->id}.action"));
        $this->assertEquals('Canvas test', $response->json("courses.{$this->course->id}.other"));
        $this->assertFalse($response->json("courses.{$this->course->id}.here"));
        $this->assertEquals('ok', $response->json("courses.$other_course->id.action"));
        $this->assertEquals('refuse', $response->json("assignments.{$this->assignment->id}.action"));
        $this->assertEquals('Points A (ADAPT)', $response->json("assignments.{$this->assignment->id}.elsewhere"));
        $this->assertNull($response->json("assignments.{$this->assignment_2->id}"));
    }

    #[Test]
    public function one_click_copies_an_lti_course_for_this_canvas_course_and_links_the_assignment()
    {
        $this->usedInOldCanvasCourse();
        $launch = $this->launch('ctx-new', 'Copy test', '200', 'rl-new');
        $response = $this->asInstructorFrom($launch)
            ->postJson("/api/lti/copy-course-for-canvas/{$this->course->id}")
            ->assertJson(['type' => 'success']);
        $copy = Course::find($response->json('course_id'));
        $this->assertNotEquals($this->course->id, $copy->id);
        $this->assertEquals('Chem 101 (Copy test)', $copy->name);
        $this->assertEquals(1, $copy->lms);
        $this->assertNull($copy->lms_course_id);
        $copied = Assignment::find($response->json('assignment_id'));
        $this->assertEquals($copy->id, $copied->course_id);
        $this->assertEquals('Points A', $copied->name);
        $this->assertEquals('rl-new', $copied->lms_resource_link_id);
        $this->assertEquals($copied->id, $launch->fresh()->assignment_id);
        //the original is untouched
        $this->assertEquals('rl-old', $this->assignment->fresh()->lms_resource_link_id);
        $this->assertEquals(['copy'], $this->events());
    }

    #[Test]
    public function one_click_copies_an_api_course_and_matches_the_copied_canvas_assignments()
    {
        DB::table('courses')->where('id', $this->course->id)->update(['lms_course_id' => '100', 'lms_course_name' => 'Canvas test']);
        DB::table('assignments')->where('id', $this->assignment->id)->update(['lms_assignment_id' => '555']);
        $this->canvas_responses['GET /api/v1/courses/200/assignments'] = [
            ['id' => 777, 'name' => 'Points A (ADAPT)', 'assignment_group_id' => 1],
            ['id' => 778, 'name' => 'Points B (ADAPT)', 'assignment_group_id' => 1]];
        $launch = $this->launch('ctx-new', 'Copy test', '200', 'rl-new', '777');
        $response = $this->asInstructorFrom($launch)
            ->postJson("/api/lti/copy-course-for-canvas/{$this->course->id}")
            ->assertJson(['type' => 'success']);
        $this->assertStringContainsString('2 of 2 assignments were matched', $response->json('message'));
        $copy = Course::find($response->json('course_id'));
        $this->assertEquals('200', (string)$copy->lms_course_id);
        $this->assertEquals(0, $copy->lms_sync_enabled);
        $by_name = Assignment::where('course_id', $copy->id)->pluck('lms_assignment_id', 'name')->toArray();
        $this->assertEquals(['Points A' => '777', 'Points B' => '778'], array_map('strval', $by_name));
        $this->assertEquals('rl-new', Assignment::find($response->json('assignment_id'))->lms_resource_link_id);
        //the original keeps its Canvas course
        $this->assertEquals('100', (string)$this->course->fresh()->lms_course_id);
        $this->assertEquals('555', (string)$this->assignment->fresh()->lms_assignment_id);
    }

    #[Test]
    public function no_second_copy_when_the_canvas_course_is_already_linked()
    {
        DB::table('courses')->where('id', $this->course->id)->update(['lms_course_id' => '100']);
        $linked = factory(Course::class)->create(['user_id' => $this->instructor->id, 'lms' => 1,
            'lms_course_id' => '200', 'name' => 'Chem 101 Import']);
        $launch = $this->launch('ctx-new', 'Copy test', '200', 'rl-new', '777');
        $courses_before = Course::count();
        $response = $this->asInstructorFrom($launch)
            ->postJson("/api/lti/copy-course-for-canvas/{$this->course->id}")
            ->assertJson(['type' => 'error']);
        $this->assertStringContainsString("already linked to your ADAPT course $linked->name", $response->json('message'));
        $this->assertEquals($courses_before, Course::count());
    }

    #[Test]
    public function only_the_owner_can_copy_a_course_for_canvas()
    {
        $other = factory(\App\User::class)->create();
        $launch = $this->launch('ctx-new', 'Copy test', '200', 'rl-new');
        $this->actingAs($other)
            ->withSession(['lms_launch_id' => $launch->launch_id])
            ->postJson("/api/lti/copy-course-for-canvas/{$this->course->id}")
            ->assertJson(['type' => 'error', 'message' => 'You can only copy your own courses.']);
    }

    #[Test]
    public function an_imported_course_s_assignments_are_not_linked_to_the_original_s_canvas_assignments()
    {
        DB::table('assignments')->where('id', $this->assignment->id)
            ->update(['lms_assignment_id' => '555', 'previous_lms_assignment_id' => '554']);
        $result = $this->course->fresh()->import($this->instructor, ['action' => 'import', 'import_as_beta' => 0]);
        $this->assertEquals('success', $result['type'], json_encode($result));
        $copy = Course::orderByDesc('id')->first();
        $copied = Assignment::where('course_id', $copy->id)->where('name', 'Points A')->first();
        $this->assertNull($copied->lms_assignment_id);
        $this->assertNull($copied->previous_lms_assignment_id);
    }
}
