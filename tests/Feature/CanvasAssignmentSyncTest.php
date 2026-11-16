<?php

namespace Tests\Feature;

use App\Jobs\ProcessCanvasAssignmentSync;
use App\LmsAPI;
use App\Services\Canvas\CanvasAssignmentSync;
use App\Services\LatePenaltyRecalculator;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The two-way sync of shown/published, dates and points (App\Services\Canvas\CanvasAssignmentSync) against a fake
 * Canvas: changes from Canvas waiting for the instructor, their decisions, the first-sync choice, plus the hooks that
 * start the sync and the instructor's endpoints.
 */
class CanvasAssignmentSyncTest extends TestCase
{
    use CanvasSyncSetup;

    public function setup(): void
    {
        parent::setUp();
        Bus::fake();
        $this->setUpCanvasCourse();
    }

    public function tearDown(): void
    {
        LatePenaltyRecalculator::$askInstructorsAfterDueDateChanges = false;
        parent::tearDown();
    }

    private function sync(): array
    {
        $result = (new CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $this->assertEquals('success', $result['type'], json_encode($result));
        return $result['results'][$this->assignment->id];
    }

    /**
     * After the first sync, a change made "now" in Canvas.
     */
    private function changeInCanvas(array $fields): void
    {
        $this->canvas_assignment = array_merge($this->canvas_assignment, $fields, ['updated_at' => now()->addMinute()->toIso8601String()]);
    }

    #[Test]
    public function an_assignment_without_questions_is_worth_0_in_canvas()
    {
        DB::table('assignment_question')->where('assignment_id', $this->assignment->id)->delete();
        $this->canvas_assignment['points_possible'] = 100;
        $this->sync();
        $this->assertEquals(0, $this->canvas_assignment['points_possible']);
    }

    #[Test]
    public function the_first_sync_makes_canvas_match_adapt()
    {
        $this->canvas_assignment['published'] = false;
        $this->canvas_assignment['due_at'] = '2026-11-28T07:59:59Z';
        $this->canvas_assignment['points_possible'] = 100;
        $this->canvas_assignment['overrides'] = [['id' => 1, 'student_ids' => [901, 999], 'due_at' => '2026-12-01T07:59:00Z', 'unlock_at' => null]];

        $result = $this->sync();

        $this->assertEquals([], $result['pulled']);
        $this->assertTrue($this->canvas_assignment['published']);
        $this->assertEquals('2026-11-27T07:59:00Z', $this->canvas_assignment['due_at']);
        $this->assertEquals(10, $this->canvas_assignment['points_possible']);
        //student_2 (901) is in ADAPT and has no dates of their own there; 999 isn't in ADAPT, so is left alone
        $this->assertEquals([999], $this->canvas_assignment['overrides'][0]['student_ids']);
        $this->assertEquals(2, DB::table('canvas_users')->count());
        $this->assertEquals('70', DB::table('sections')->where('id', $this->section->id)->value('lms_section_id'));
    }

    #[Test]
    public function nothing_is_written_when_nothing_changed()
    {
        $this->sync();
        $this->canvas_requests = [];
        $result = $this->sync();
        $this->assertEquals([], $result['pushed']);
        $this->assertEquals([], $result['pulled']);
        $this->assertEquals([], $this->canvasWrites());
    }

    private function decide(string $decision, ?array $items = null)
    {
        return $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/pending",
                ['assignment_id' => $this->assignment->id, 'decision' => $decision, 'items' => $items]);
    }

    #[Test]
    public function dates_changed_in_canvas_wait_for_the_instructor_and_are_copied_once_accepted()
    {
        $this->sync();
        $this->changeInCanvas(['due_at' => '2026-12-04T07:59:59Z']);
        $this->canvas_assignment['overrides'][] = ['id' => 50, 'student_ids' => [901], 'due_at' => '2026-12-10T07:59:59Z', 'unlock_at' => null];
        $this->canvas_requests = [];

        //held: nothing changes on either side
        $result = $this->sync();
        $this->assertEqualsCanonicalizing(['base', 'student:901'], $result['held']);
        $this->assertEquals([], $result['pulled']);
        $this->assertEquals([], $this->canvasWrites());
        $this->assertEquals('2026-11-27 07:59:00', $this->adaptTiming('course')->due);
        $this->assertEquals(2, DB::table('canvas_sync_pending')->count());
        //held changes stay held, without being recorded twice or emailed again
        DB::table('canvas_sync_pending')->update(['emailed_at' => now()]);
        $this->sync();
        $this->assertEquals(2, DB::table('canvas_sync_pending')->count());
        $this->assertEquals(0, DB::table('canvas_sync_pending')->whereNull('emailed_at')->count());

        //the instructor sees them in words
        $pending = $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/pending")
            ->assertJson(['type' => 'success'])
            ->json('assignments.0.changes');
        $labels = array_column($pending, 'label');
        $this->assertContains('Dates for everyone', $labels);
        $this->assertContains("Dates for {$this->student_2->first_name} {$this->student_2->last_name}", $labels);
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['pending_total' => 2, 'assignments' => [['id' => $this->assignment->id, 'pending' => 2]]]);

        //accepted
        $this->decide('accept')->assertJson(['type' => 'success']);
        $this->assertEquals('2026-12-04 07:59:00', $this->adaptTiming('course')->due);
        $user_timing = $this->adaptTiming('user');
        $this->assertEquals($this->student_2->id, $user_timing->group_id);
        $this->assertEquals('2026-12-10 07:59:00', $user_timing->due);
        $this->assertEquals($user_timing->id, DB::table('assign_to_users')->where('user_id', $this->student_2->id)->value('assign_to_timing_id'));
        $this->assertEquals($this->adaptTiming('course')->id, DB::table('assign_to_users')->where('user_id', $this->student_1->id)->value('assign_to_timing_id'));
        $this->assertEquals([], $this->canvasWrites());
        $this->assertEquals(0, DB::table('canvas_sync_pending')->count());
        $this->assertEquals(2, DB::table('canvas_sync_changes')->where('direction', 'to_adapt')->count());

        //recorded under "Recent changes", and marked on the assignment for the week
        $changes = $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/changes")
            ->assertJson(['type' => 'success'])
            ->json('changes');
        $this->assertEquals('to_adapt', $changes[0]['direction']);
        $this->assertEquals('You accepted this change from Canvas.', $changes[0]['note']);
        $this->assertNotNull($this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->json('assignments.0.recent_from_canvas'));
    }

    #[Test]
    public function a_canvas_available_until_date_before_adapts_new_due_date_is_cleared()
    {
        $this->sync();
        $this->canvas_assignment['lock_at'] = '2026-12-15T07:59:59Z';
        DB::table('assign_to_timings')->where('id', $this->adaptTiming('course')->id)
            ->update(['due' => '2027-03-29 16:00:00', 'updated_at' => now()->addMinutes(5)]);
        $result = $this->sync();
        $this->assertEquals([], $result['failed']);
        $this->assertEquals('2027-03-29T16:00:00Z', $this->canvas_assignment['due_at']);
        $this->assertNull($this->canvas_assignment['lock_at']);
        $this->assertEquals(1, DB::table('canvas_sync_changes')->where('item', 'lock_at')->count());

        //a later "Available until" is left alone
        $this->canvas_assignment['lock_at'] = '2027-06-01T07:59:59Z';
        DB::table('assign_to_timings')->where('id', $this->adaptTiming('course')->id)
            ->update(['due' => '2027-04-05 16:00:00', 'updated_at' => now()->addMinutes(10)]);
        $this->sync();
        $this->assertEquals('2027-06-01T07:59:59Z', $this->canvas_assignment['lock_at']);
    }

    #[Test]
    public function the_sync_stops_when_canvas_leaves_out_the_overrides()
    {
        //"Allow Include Parameters" is off on the key: Canvas drops include[]=overrides without saying so
        unset($this->canvas_assignment['overrides']);
        DB::table('assign_to_timings')->where('id', $this->adaptTiming('course')->id)
            ->update(['due' => '2027-01-29 16:00:00', 'updated_at' => now()->addMinutes(5)]);
        $result = (new CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $this->assertEquals('error', $result['type']);
        $this->assertStringContainsString('Allow Include Parameters', $this->course->fresh()->lms_sync_error);
        $this->assertEquals([], $this->canvasWrites());
    }

    #[Test]
    public function keeping_adapts_sets_canvas_back()
    {
        $this->sync();
        $this->changeInCanvas(['due_at' => '2026-12-04T07:59:59Z']);
        $this->sync();
        $this->assertEquals(1, DB::table('canvas_sync_pending')->count());

        $this->decide('keep_adapt')->assertJson(['type' => 'success']);
        $this->assertEquals('2026-11-27T07:59:00Z', $this->canvas_assignment['due_at']);
        $this->assertEquals('2026-11-27 07:59:00', $this->adaptTiming('course')->due);
        $this->assertEquals(0, DB::table('canvas_sync_pending')->count());
        $this->assertEquals(1, DB::table('canvas_sync_changes')->where('direction', 'kept_adapt')->count());

        //and it stays that way
        $this->canvas_requests = [];
        $this->sync();
        $this->assertEquals([], $this->canvasWrites());
    }

    #[Test]
    public function a_change_made_in_adapt_while_a_canvas_change_waits_wins_and_the_wait_is_dropped()
    {
        $this->sync();
        $this->changeInCanvas(['due_at' => '2026-12-04T07:59:59Z']);
        $this->sync();
        DB::table('assign_to_timings')->where('id', $this->adaptTiming('course')->id)
            ->update(['due' => '2026-12-31 07:59:00', 'updated_at' => now()->addMinutes(5)]);
        $this->sync();
        $this->assertEquals('2026-12-31T07:59:00Z', $this->canvas_assignment['due_at']);
        $this->assertEquals(0, DB::table('canvas_sync_pending')->count());
        $this->assertEquals(1, DB::table('canvas_sync_changes')->where('direction', 'dropped')->count());
    }

    #[Test]
    public function a_beta_assignment_s_dates_from_canvas_wait_for_the_instructor_like_any_other()
    {
        //Beta instructors set their own dates in ADAPT, so Canvas date changes are theirs to accept too
        $alpha = factory(\App\Assignment::class)->create(['course_id' => $this->course->id]);
        DB::table('beta_assignments')->insert(['id' => $this->assignment->id, 'alpha_assignment_id' => $alpha->id,
            'created_at' => now(), 'updated_at' => now()]);
        $this->sync();
        $this->changeInCanvas(['due_at' => '2026-12-04T07:59:59Z']);
        $this->sync();
        $this->assertEquals(1, DB::table('canvas_sync_pending')->where('item', 'base')->count());

        $this->decide('accept')->assertJson(['type' => 'success']);
        $this->assertEquals('2026-12-04 07:59:00', $this->adaptTiming('course')->due);
    }

    #[Test]
    public function only_the_course_owner_can_decide_on_changes_from_canvas()
    {
        $this->sync();
        $this->changeInCanvas(['due_at' => '2026-12-04T07:59:59Z']);
        $this->sync();
        $this->actingAs(factory(\App\User::class)->create())
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/pending",
                ['assignment_id' => $this->assignment->id, 'decision' => 'accept'])
            ->assertJson(['type' => 'error']);
        $this->assertEquals(1, DB::table('canvas_sync_pending')->count());
    }

    #[Test]
    public function points_changed_in_canvas_wait_and_scale_the_questions_when_accepted()
    {
        $this->sync();
        $this->changeInCanvas(['points_possible' => 7]);
        $result = $this->sync();
        $this->assertEquals(['points'], $result['held']);
        $this->decide('accept')->assertJson(['type' => 'success']);
        $points = DB::table('assignment_question')->where('assignment_id', $this->assignment->id)->orderBy('order')->pluck('points')->map(function ($points) {
            return (float)$points;
        })->toArray();
        //4 and 6, scaled to add up to exactly 7
        $this->assertEqualsWithDelta([2.8, 4.2], $points, 0.0001);
        $this->canvas_requests = [];
        $this->sync();
        $this->assertEquals([], $this->canvasWrites());
    }

    #[Test]
    public function points_changed_in_adapt_go_to_canvas_without_waiting()
    {
        $this->sync();
        //(the agreed points are read back from the database, where 10.0 becomes 10)
        DB::table('assignment_question')->where('assignment_id', $this->assignment->id)->update(['points' => 10]);
        $result = $this->sync();
        $this->assertEquals([], $result['held']);
        $this->assertEquals(20, $this->canvas_assignment['points_possible']);
        $this->assertEquals(0, DB::table('canvas_sync_pending')->count());
    }

    #[Test]
    public function keeping_adapts_points_sets_canvas_back_and_stays()
    {
        $this->sync();
        $this->changeInCanvas(['points_possible' => 7]);
        $this->sync();
        $this->assertEquals(1, DB::table('canvas_sync_pending')->where('item', 'points')->count());
        $this->decide('keep_adapt')->assertJson(['type' => 'success']);
        $this->assertEquals(10, $this->canvas_assignment['points_possible']);
        $this->assertEquals(0, DB::table('canvas_sync_pending')->count());
        $this->canvas_requests = [];
        $this->sync();
        $this->assertEquals([], $this->canvasWrites());
        $this->assertEquals(0, DB::table('canvas_sync_pending')->count());
    }

    #[Test]
    public function stored_points_compare_equal_to_fresh_ones()
    {
        $this->assertSame(10.0, \App\Services\Canvas\CanvasSyncState::decodeState('{"points": 10}')['points']);
        $this->assertSame(['unlock_at' => null, 'due_at' => '2026-11-27 07:59'],
            \App\Services\Canvas\CanvasSyncState::canonicalValue(['due_at' => '2026-11-27 07:59']));
        $this->assertSame(true, \App\Services\Canvas\CanvasSyncState::canonicalValue(true));
    }

    #[Test]
    public function points_changed_in_canvas_after_students_submit_are_not_taken_and_canvas_is_set_back()
    {
        $this->sync();
        DB::table('submissions')->insert(['user_id' => $this->student_1->id,
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->question_1->id,
            'submission' => '{}',
            'score' => 2,
            'submission_count' => 1,
            'answered_correctly_at_least_once' => 0,
            'created_at' => now(),
            'updated_at' => now()]);
        $this->changeInCanvas(['points_possible' => 20]);
        $this->sync();
        $this->assertEquals(10, $this->canvas_assignment['points_possible']);
        $this->assertEquals(10, (float)DB::table('assignment_question')->where('assignment_id', $this->assignment->id)->sum('points'));
        $this->assertEquals(0, DB::table('canvas_sync_pending')->count());
        $this->assertStringContainsString('doesn\'t allow points to change after that (in ADAPT or Canvas)', DB::table('canvas_sync_changes')->where('direction', 'refused')->value('note'));

        //the assignments page shows it once, until the instructor closes the alert
        $refused = $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['type' => 'success'])
            ->json('refused_points');
        $this->assertCount(1, $refused);
        $this->assertEquals($this->assignment->id, $refused[0]['assignment_id']);
        $this->assertEquals('20', $refused[0]['canvas_points']);
        $this->assertEquals('10', $refused[0]['adapt_points']);
        $this->assertStringContainsString('already submitted', $refused[0]['reason']);
        //only the course's owner can close it
        $this->actingAs($this->student_1)
            ->patchJson("/api/canvas-sync/courses/{$this->course->id}/refused-points-alert", ['ids' => $refused[0]['ids']])
            ->assertJson(['type' => 'error']);
        $this->actingAs($this->instructor)
            ->patchJson("/api/canvas-sync/courses/{$this->course->id}/refused-points-alert", ['ids' => $refused[0]['ids']])
            ->assertJson(['type' => 'success']);
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['refused_points' => []]);
        //still in Recent changes
        $this->assertEquals(1, DB::table('canvas_sync_changes')->where('direction', 'refused')->count());
    }

    #[Test]
    public function points_changed_in_canvas_for_a_question_weight_assignment_scale_questions_and_scores()
    {
        //before the fixture's "available on" (2026-11-20 16:00 UTC): not open
        $this->travelTo(\Carbon\Carbon::parse('2026-11-19 12:00:00', 'UTC'));
        //the instructor's Canvas token was just refreshed, as far as the travelled clock knows
        DB::table('lms_access_tokens')->update(['updated_at' => now()]);
        DB::table('assignments')->where('id', $this->assignment->id)->update(['points_per_question' => 'question weight', 'total_points' => 10]);
        $this->sync();
        DB::table('scores')->insert(['user_id' => $this->student_1->id, 'assignment_id' => $this->assignment->id, 'score' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $this->changeInCanvas(['points_possible' => 20]);
        $this->sync();
        $this->decide('accept')->assertJson(['type' => 'success']);
        $this->assertEquals(20, (float)DB::table('assignments')->where('id', $this->assignment->id)->value('total_points'));
        $this->assertEquals(20, (float)DB::table('assignment_question')->where('assignment_id', $this->assignment->id)->sum('points'));
        //the same percentage
        $this->assertEquals(10, (float)DB::table('scores')->where('assignment_id', $this->assignment->id)->value('score'));
    }

    #[Test]
    public function points_changed_in_canvas_for_an_open_question_weight_assignment_are_refused()
    {
        //between the fixture's "available on" (2026-11-20 16:00 UTC) and due (2026-11-27 07:59 UTC): open
        $this->travelTo(\Carbon\Carbon::parse('2026-11-22 12:00:00', 'UTC'));
        //the instructor's Canvas token was just refreshed, as far as the travelled clock knows
        DB::table('lms_access_tokens')->update(['updated_at' => now()]);
        DB::table('assignments')->where('id', $this->assignment->id)->update(['points_per_question' => 'question weight', 'total_points' => 10]);
        $this->sync();
        $this->changeInCanvas(['points_possible' => 20]);
        $this->sync();
        $this->assertEquals(10, (float)DB::table('assignments')->where('id', $this->assignment->id)->value('total_points'));
        $this->assertEquals(10, $this->canvas_assignment['points_possible']);
        $this->assertEquals(0, DB::table('canvas_sync_pending')->count());
        $this->assertStringContainsString('is open', DB::table('canvas_sync_changes')->where('direction', 'refused')->value('note'));
    }

    #[Test]
    public function turning_the_sync_on_shows_the_differences_and_follows_the_instructors_first_sync_choice()
    {
        $this->course->update(['lms_sync_enabled' => 0]);
        $this->canvas_assignment['due_at'] = '2026-12-04T07:59:59Z';
        $this->canvas_assignment['published'] = false;

        $preview = $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/first-sync-preview")
            ->assertJson(['type' => 'success'])
            ->json('assignments');
        $this->assertCount(1, $preview);
        $this->assertEqualsCanonicalizing(['published', 'base'], array_column($preview[0]['differences'], 'item'));
        $this->assertEquals([], $this->canvasWrites());

        $this->actingAs($this->instructor)
            ->patchJson("/api/canvas-sync/courses/{$this->course->id}", ['enabled' => true, 'first_winner' => 'canvas'])
            ->assertJson(['type' => 'success']);
        Bus::assertDispatched(ProcessCanvasAssignmentSync::class);
        $this->sync();
        //the choice was the confirmation: copied straight away, nothing waiting
        $this->assertEquals('2026-12-04 07:59:00', $this->adaptTiming('course')->due);
        $this->assertEquals(0, $this->assignment->fresh()->shown);
        $this->assertEquals(0, DB::table('canvas_sync_pending')->count());
        $this->assertEquals([], $this->canvasWrites());
    }

    #[Test]
    public function turning_the_sync_back_on_lists_what_changed_since_for_assignments_synced_before()
    {
        $this->sync();
        $this->course->update(['lms_sync_enabled' => 0]);
        //changed in ADAPT while the sync was off
        DB::table('assign_to_timings')->where('assignment_id', $this->assignment->id)->update(['due' => '2026-12-11 07:59:00', 'updated_at' => now()]);
        DB::table('assignments')->where('id', $this->assignment->id)->update(['updated_at' => now()]);

        $data = $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/first-sync-preview")
            ->assertJson(['type' => 'success'])
            ->json();
        $this->assertEquals([], $data['assignments']);
        $this->assertCount(1, $data['already_synced']);
        $this->assertEquals([['base', 'to_canvas']], array_map(function ($difference) {
            return [$difference['item'], $difference['outcome']];
        }, $data['already_synced'][0]['differences']));
    }

    #[Test]
    public function a_canvas_assignment_adapt_created_always_starts_by_matching_adapt()
    {
        $this->course->update(['lms_sync_enabled' => 0]);
        DB::table('canvas_created_by_adapt')->insert(['lms_course_id' => '100', 'lms_assignment_id' => '555', 'created_at' => now(), 'updated_at' => now()]);
        //Canvas creates assignments unpublished
        $this->canvas_assignment['published'] = false;

        $data = $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/first-sync-preview")
            ->json();
        $this->assertEquals([], $data['assignments']);
        $this->assertTrue($data['already_synced'][0]['created_in_adapt']);
        $this->assertEquals('to_canvas', $data['already_synced'][0]['differences'][0]['outcome']);

        //even with "Make ADAPT match Canvas" for the rest
        $this->actingAs($this->instructor)
            ->patchJson("/api/canvas-sync/courses/{$this->course->id}", ['enabled' => true, 'first_winner' => 'canvas']);
        $this->sync();
        $this->assertTrue($this->canvas_assignment['published']);
        $this->assertEquals(1, $this->assignment->fresh()->shown);
    }

    #[Test]
    public function an_assignment_s_page_can_list_what_waits_for_the_instructor_s_ok()
    {
        DB::table('canvas_sync_pending')->insert(['course_id' => $this->course->id, 'assignment_id' => $this->assignment->id,
            'item' => 'points', 'adapt_value' => '10', 'canvas_value' => '20', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/assignments/{$this->assignment->id}/pending")
            ->assertJson(['type' => 'success', 'course_id' => $this->course->id, 'changes' => [['item' => 'points', 'canvas' => '20']]]);
        //anyone else: nothing
        $this->actingAs(factory(\App\User::class)->create(['role' => 2]))
            ->getJson("/api/canvas-sync/assignments/{$this->assignment->id}/pending")
            ->assertJson(['type' => 'success', 'changes' => []]);
    }

    #[Test]
    public function renaming_in_adapt_renames_the_canvas_assignment()
    {
        $this->sync();
        $this->assignment->update(['name' => 'Week 3 homework']);
        $result = $this->sync();
        $this->assertContains('name', $result['pushed']);
        $this->assertEquals('Week 3 homework (ADAPT)', $this->canvas_assignment['name']);
        $this->assertEquals('name', DB::table('canvas_sync_changes')->where('assignment_id', $this->assignment->id)->orderByDesc('id')->value('item'));
    }

    #[Test]
    public function a_name_changed_in_canvas_waits_and_accepting_renames_the_assignment_in_adapt()
    {
        $this->sync();
        $this->changeInCanvas(['name' => 'Homework, Canvas wording']);
        $this->canvas_requests = [];
        $this->sync();
        //held: both keep their names
        $this->assertEquals([], $this->canvasWrites());
        $this->assertEquals(1, DB::table('canvas_sync_pending')->where('item', 'name')->count());
        $this->assertNotEquals('Homework, Canvas wording', $this->assignment->fresh()->name);
        //still held at the next sync
        $this->sync();
        $this->assertEquals(1, DB::table('canvas_sync_pending')->where('item', 'name')->count());

        $this->decide('accept', ['name'])->assertJson(['type' => 'success']);
        $this->assertEquals('Homework, Canvas wording', $this->assignment->fresh()->name);
        //Canvas gets ADAPT's "(ADAPT)" back, so relinking still finds it
        $this->assertEquals('Homework, Canvas wording (ADAPT)', $this->canvas_assignment['name']);
        $this->assertEquals(0, DB::table('canvas_sync_pending')->count());
        $this->canvas_requests = [];
        $this->sync();
        $this->assertEquals([], $this->canvasWrites());
    }

    #[Test]
    public function keeping_adapt_s_name_sets_canvas_back()
    {
        $this->sync();
        $original = $this->canvas_assignment['name'];
        $this->changeInCanvas(['name' => 'Homework, Canvas wording']);
        $this->sync();
        $this->decide('keep_adapt', ['name'])->assertJson(['type' => 'success']);
        $this->assertEquals($original, $this->canvas_assignment['name']);
        $this->assertEquals(0, DB::table('canvas_sync_pending')->count());
        $this->canvas_requests = [];
        $this->sync();
        $this->assertEquals([], $this->canvasWrites());
    }

    #[Test]
    public function renaming_in_adapt_while_a_canvas_rename_waits_wins()
    {
        $this->sync();
        $this->changeInCanvas(['name' => 'Homework, Canvas wording']);
        $this->sync();
        DB::table('assignments')->where('id', $this->assignment->id)->update(['name' => 'Week 3 homework', 'updated_at' => now()->addMinutes(5)]);
        $this->sync();
        $this->assertEquals('Week 3 homework (ADAPT)', $this->canvas_assignment['name']);
        $this->assertEquals(0, DB::table('canvas_sync_pending')->count());
    }

    #[Test]
    public function a_beta_assignment_s_name_changed_in_canvas_is_set_back()
    {
        $alpha = factory(\App\Assignment::class)->create(['course_id' => $this->course->id]);
        DB::table('beta_assignments')->insert(['id' => $this->assignment->id, 'alpha_assignment_id' => $alpha->id,
            'created_at' => now(), 'updated_at' => now()]);
        $this->sync();
        $original = $this->canvas_assignment['name'];
        $this->changeInCanvas(['name' => 'Homework, Canvas wording']);
        $this->sync();
        $this->assertEquals($original, $this->canvas_assignment['name']);
        $this->assertEquals(0, DB::table('canvas_sync_pending')->count());
        $this->assertEquals('refused', DB::table('canvas_sync_changes')->where('item', 'name')->orderByDesc('id')->value('direction'));

        //the same rename found again (e.g. Canvas still showing it): listed once
        $this->changeInCanvas(['name' => 'Homework, Canvas wording']);
        $this->sync();
        $this->assertEquals($original, $this->canvas_assignment['name']);
        $this->assertEquals(1, DB::table('canvas_sync_changes')->where('item', 'name')->where('direction', 'refused')->count());
    }

    #[Test]
    public function make_adapt_match_canvas_takes_canvas_s_name()
    {
        $this->canvas_assignment['name'] = 'Named in Canvas';
        CanvasAssignmentSync::setFirstWinner($this->course, 'canvas');
        $this->sync();
        $this->assertEquals('Named in Canvas', $this->assignment->fresh()->name);
        $this->assertEquals('Named in Canvas (ADAPT)', $this->canvas_assignment['name']);
    }

    private function betaCopy(): \App\Assignment
    {
        $this->course->update(['alpha' => 1]);
        $beta_course = factory(\App\Course::class)->create(['user_id' => $this->instructor->id,
            'lms_course_id' => '200', 'lms_sync_enabled' => 1]);
        $beta = factory(\App\Assignment::class)->create(['course_id' => $beta_course->id, 'name' => $this->assignment->name]);
        DB::table('beta_assignments')->insert(['id' => $beta->id, 'alpha_assignment_id' => $this->assignment->id,
            'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$this->question_1, 4, 1], [$this->question_2, 6, 2]] as [$question, $points, $order]) {
            DB::table('assignment_question')->insert(['assignment_id' => $beta->id, 'question_id' => $question->id,
                'points' => $points, 'order' => $order, 'open_ended_submission_type' => '0']);
        }
        return $beta;
    }

    #[Test]
    public function points_changed_in_canvas_for_an_alpha_assignment_can_be_accepted_and_change_its_beta_copies()
    {
        $beta = $this->betaCopy();
        $this->sync();
        $this->changeInCanvas(['points_possible' => 20]);
        $this->sync();
        $this->assertEquals(1, DB::table('canvas_sync_pending')->where('item', 'points')->count());
        $this->decide('accept', ['points'])->assertJson(['type' => 'success']);
        foreach ([$this->assignment->id, $beta->id] as $assignment_id) {
            $this->assertEquals([8.0, 12.0], DB::table('assignment_question')->where('assignment_id', $assignment_id)
                ->orderBy('order')->pluck('points')->map(function ($points) {
                    return (float)$points;
                })->toArray());
        }
        //the Beta course sends the new points to its own Canvas course
        Bus::assertDispatched(\App\Jobs\ProcessCanvasAssignmentSync::class, function ($job) use ($beta) {
            [$course_id, $assignment_ids] = (function () {
                return [$this->course_id, $this->assignment_ids];
            })->call($job);
            return $course_id === $beta->course_id && $assignment_ids === [$beta->id];
        });
    }

    #[Test]
    public function points_changed_in_canvas_for_an_alpha_assignment_are_refused_once_a_beta_copy_has_a_submission()
    {
        $beta = $this->betaCopy();
        $this->sync();
        DB::table('submissions')->insert(['user_id' => $this->student_1->id,
            'assignment_id' => $beta->id,
            'question_id' => $this->question_1->id,
            'submission' => '{}',
            'score' => 2,
            'submission_count' => 1,
            'answered_correctly_at_least_once' => 0,
            'created_at' => now(),
            'updated_at' => now()]);
        $this->changeInCanvas(['points_possible' => 20]);
        $this->sync();
        $this->assertEquals(10, $this->canvas_assignment['points_possible']);
        $this->assertEquals(0, DB::table('canvas_sync_pending')->count());
        $this->assertStringContainsString('one of its Beta copies', DB::table('canvas_sync_changes')->where('direction', 'refused')->value('note'));
        $this->assertEquals(4.0, (float)DB::table('assignment_question')->where('assignment_id', $beta->id)->orderBy('order')->value('points'));
    }

    #[Test]
    public function points_changed_in_canvas_for_a_question_weight_alpha_assignment_with_beta_copies_are_refused()
    {
        $this->betaCopy();
        DB::table('assignments')->where('id', $this->assignment->id)->update(['points_per_question' => 'question weight', 'total_points' => 10]);
        //closed, so only the Alpha rule applies
        $this->travelTo(\Carbon\Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        DB::table('lms_access_tokens')->update(['updated_at' => now()]);
        $this->sync();
        $this->changeInCanvas(['points_possible' => 20]);
        $this->sync();
        $this->assertEquals(10, $this->canvas_assignment['points_possible']);
        $this->assertStringContainsString('Beta copies', DB::table('canvas_sync_changes')->where('direction', 'refused')->value('note'));
    }

    #[Test]
    public function an_alpha_assignment_renamed_from_canvas_renames_its_beta_assignments()
    {
        $this->course->update(['alpha' => 1]);
        $beta = factory(\App\Assignment::class)->create(['course_id' => $this->course->id, 'name' => $this->assignment->name]);
        DB::table('beta_assignments')->insert(['id' => $beta->id, 'alpha_assignment_id' => $this->assignment->id,
            'created_at' => now(), 'updated_at' => now()]);
        $this->sync();
        $this->changeInCanvas(['name' => 'Homework, Canvas wording']);
        $this->sync();
        $this->decide('accept', ['name'])->assertJson(['type' => 'success']);
        $this->assertEquals('Homework, Canvas wording', $beta->fresh()->name);
    }

    #[Test]
    public function dates_changed_in_adapt_are_copied_to_canvas_as_overrides()
    {
        $this->sync();
        $timing_id = DB::table('assign_to_timings')->insertGetId(['assignment_id' => $this->assignment->id,
            'available_from' => '2026-11-20 16:00:00',
            'due' => '2026-12-11 07:59:00',
            'created_at' => now(),
            'updated_at' => now()]);
        DB::table('assign_to_groups')->insert(['assign_to_timing_id' => $timing_id, 'group' => 'section', 'group_id' => $this->section->id]);

        $result = $this->sync();

        $this->assertEquals(['section:70'], $result['pushed']);
        $override = collect($this->canvas_assignment['overrides'])->firstWhere('course_section_id', '70');
        $this->assertNotNull($override);
        $this->assertEquals('2026-12-11T07:59:00Z', $override['due_at']);
    }

    #[Test]
    public function published_in_canvas_shows_in_adapt_and_shown_in_adapt_publishes_in_canvas()
    {
        $this->sync();
        $this->changeInCanvas(['published' => false]);
        $this->sync();
        $this->assertEquals(0, $this->assignment->fresh()->shown);

        DB::table('assignments')->where('id', $this->assignment->id)->update(['shown' => 1, 'updated_at' => now()->addMinutes(5)]);
        $this->sync();
        $this->assertTrue($this->canvas_assignment['published']);
    }

    #[Test]
    public function a_change_canvas_refuses_is_recorded_and_not_retried_until_something_changes()
    {
        $this->sync();
        DB::table('assignments')->where('id', $this->assignment->id)->update(['shown' => 0, 'updated_at' => now()->addMinutes(5)]);
        $this->canvas_refuses_updates = true;

        $result = $this->sync();
        $this->assertArrayHasKey('published', $result['failed']);
        $this->assertStringContainsString('unpublish', DB::table('canvas_assignment_sync_states')->value('last_error'));

        $this->canvas_requests = [];
        $this->sync();
        $this->assertEquals([], $this->canvasWrites());
    }

    #[Test]
    public function due_dates_from_canvas_flag_the_assignment_for_a_late_penalty_check()
    {
        LatePenaltyRecalculator::$askInstructorsAfterDueDateChanges = true;
        DB::table('assignments')->where('id', $this->assignment->id)->update(['late_policy' => 'deduction',
            'late_deduction_percent' => 10,
            'late_deduction_application_period' => '1 day']);
        $this->sync();
        $this->changeInCanvas(['due_at' => '2026-12-04T07:59:59Z']);
        $this->sync();
        $this->assertNull(DB::table('canvas_assignment_sync_states')->value('late_penalty_check_at'));
        //accepting the new due date asks about late penalties straight away
        $this->decide('accept')->assertJson(['type' => 'success', 'late_penalty_check' => true]);
        $this->assertNotNull(DB::table('canvas_assignment_sync_states')->value('late_penalty_check_at'));

        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['type' => 'success', 'assignments' => [['id' => $this->assignment->id, 'late_penalty_check' => true]]]);
        $this->actingAs($this->instructor)
            ->patchJson("/api/canvas-sync/assignments/{$this->assignment->id}/late-penalty-check-done")
            ->assertJson(['type' => 'success']);
        $this->assertNull(DB::table('canvas_assignment_sync_states')->value('late_penalty_check_at'));
    }

    #[Test]
    public function due_dates_from_canvas_do_not_flag_an_assignment_without_late_deductions()
    {
        LatePenaltyRecalculator::$askInstructorsAfterDueDateChanges = true;
        $this->sync();
        $this->changeInCanvas(['due_at' => '2026-12-04T07:59:59Z']);
        $this->sync();
        $this->decide('accept')->assertJson(['type' => 'success', 'late_penalty_check' => false]);
        $this->assertNull(DB::table('canvas_assignment_sync_states')->value('late_penalty_check_at'));
    }

    #[Test]
    public function courses_without_the_sync_are_left_alone()
    {
        $this->course->update(['lms_sync_enabled' => 0]);
        $result = (new CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $this->assertEquals('skipped', $result['type']);
        $this->assertEquals([], $this->canvas_requests);
    }

    #[Test]
    public function a_canvas_that_is_not_ready_is_not_synced_and_the_instructor_is_told_why()
    {
        DB::table('lti_registrations')->update(['canvas_sync_ready' => 0]);
        $result = (new CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $this->assertEquals('skipped', $result['type']);
        $this->assertEquals([], $this->canvas_requests);
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['ready' => false, 'needs_permission' => true])
            ->assertJsonFragment(['sync_error' => "Your school's Canvas administrator hasn't enabled ADAPT's sync permissions yet."]);
    }

    #[Test]
    public function a_token_without_the_sync_scopes_is_reported_and_cleared_once_it_works()
    {
        $this->canvas_error = [401, [['message' => 'Insufficient scopes on access token.']]];
        $result = (new CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $this->assertEquals('error', $result['type']);
        $this->assertStringContainsString('Give ADAPT permission', $this->course->fresh()->lms_sync_error);
        //so the instructor is offered "Give ADAPT permission"
        $this->assertEquals(0, DB::table('lms_access_tokens')->value('sync_scopes'));
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['needs_permission' => true]);

        DB::table('lms_access_tokens')->update(['sync_scopes' => 1]);
        $this->canvas_error = null;
        $this->sync();
        $this->assertNull($this->course->fresh()->lms_sync_error);
    }

    #[Test]
    public function the_sync_endpoints_are_requested_only_from_a_ready_canvas()
    {
        \Illuminate\Support\Facades\Storage::fake('s3');
        $url = $this->actingAs($this->instructor)->getJson("/api/lms-api/oauth-url/{$this->course->id}")->json('oauth_url');
        $this->assertStringContainsString('url:GET|/api/v1/courses/:course_id/sections', urldecode($url));

        DB::table('lti_registrations')->update(['canvas_sync_ready' => 0]);
        $url = $this->actingAs($this->instructor)->getJson("/api/lms-api/oauth-url/{$this->course->id}")->json('oauth_url');
        $this->assertStringContainsString('url:GET|/api/v1/courses', urldecode($url));
        $this->assertStringNotContainsString('url:GET|/api/v1/courses/:course_id/sections', urldecode($url));
    }

    #[Test]
    public function on_dev_only_the_staging_canvas_is_synced()
    {
        $environment = app()['env'];
        app()['env'] = 'dev';
        try {
            //this course's Canvas is https://canvas.instructure.com
            $result = (new CanvasAssignmentSync())->syncCourse($this->course->fresh());
            $this->assertEquals('skipped', $result['type']);
            $this->assertEquals([], $this->canvas_requests);

            DB::table('lti_registrations')->update(['iss' => 'https://staging-canvas.libretexts.org']);
            $result = (new CanvasAssignmentSync())->syncCourse($this->course->fresh());
            $this->assertEquals('success', $result['type']);
            $this->assertNotEquals([], $this->canvas_requests);
        } finally {
            app()['env'] = $environment;
        }
    }

    #[Test]
    public function creating_a_canvas_assignment_queues_a_sync_of_the_course_when_the_sync_is_on()
    {
        $this->canvas_responses['POST /api/v1/courses/100/assignments'] = ['id' => 556];
        $lti_registration = $this->course->getLtiRegistration();
        $result = (new LmsAPI())->createAssignment($lti_registration, $this->instructor->id, 100,
            ['name' => 'HW 2', 'total_points' => 10]);
        $this->assertEquals('success', $result['type']);
        Bus::assertDispatched(ProcessCanvasAssignmentSync::class);

        $this->course->update(['lms_sync_enabled' => 0]);
        Bus::fake();
        (new LmsAPI())->createAssignment($lti_registration, $this->instructor->id, 100, ['name' => 'HW 3', 'total_points' => 10]);
        Bus::assertNotDispatched(ProcessCanvasAssignmentSync::class);
    }

    #[Test]
    public function an_lms_update_from_adapt_queues_a_sync_instead_when_the_sync_is_on()
    {
        $lti_registration = $this->course->getLtiRegistration();
        $result = (new LmsAPI())->updateAssignment($lti_registration, $this->instructor->id, '100', '555', ['shown' => 1]);
        $this->assertEquals('success', $result['type']);
        Bus::assertDispatched(ProcessCanvasAssignmentSync::class);
        $this->assertEquals([], $this->canvas_requests);
    }

    #[Test]
    public function removing_a_question_sends_the_new_total_points_to_canvas_straight_away()
    {
        $this->actingAs($this->instructor)
            ->deleteJson("/api/assignments/{$this->assignment->id}/questions/{$this->question_2->id}")
            ->assertJson(['type' => 'info']);
        Bus::assertDispatched(ProcessCanvasAssignmentSync::class);

        //not when the course's sync is off
        $this->course->update(['lms_sync_enabled' => 0]);
        Bus::fake();
        $this->actingAs($this->instructor)
            ->deleteJson("/api/assignments/{$this->assignment->id}/questions/{$this->question_1->id}");
        Bus::assertNotDispatched(ProcessCanvasAssignmentSync::class);
    }

    #[Test]
    public function only_the_course_owner_can_see_or_change_the_sync()
    {
        $other_instructor = factory(\App\User::class)->create();
        $this->actingAs($other_instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['type' => 'error']);
        $this->actingAs($other_instructor)
            ->patchJson("/api/canvas-sync/courses/{$this->course->id}", ['enabled' => false])
            ->assertJson(['type' => 'error']);
        $this->assertEquals(1, $this->course->fresh()->lms_sync_enabled);

        $this->actingAs($this->instructor)
            ->patchJson("/api/canvas-sync/courses/{$this->course->id}", ['enabled' => false])
            ->assertJson(['type' => 'info']);
        $this->assertEquals(0, $this->course->fresh()->lms_sync_enabled);
    }

    #[Test]
    public function a_copied_assignment_gets_its_own_canvas_assignment()
    {
        $this->canvas_responses['POST /api/v1/courses/100/assignments'] = ['id' => 556, 'name' => 'copy (ADAPT)'];
        $this->actingAs($this->instructor)
            ->postJson("/api/assignments/{$this->assignment->id}/create-assignment-from-template", [
                'level' => 'properties_and_questions',
                'assign_to_groups' => 1])
            ->assertJson(['type' => 'success']);
        $copy = \App\Assignment::where('course_id', $this->course->id)->where('id', '<>', $this->assignment->id)->first();
        $this->assertEquals('556', (string)$copy->lms_assignment_id);
        $this->assertEquals('555', (string)$this->assignment->fresh()->lms_assignment_id);
        $create = collect($this->canvas_requests)->firstWhere('request', 'POST /api/v1/courses/100/assignments');
        $this->assertNotNull($create);
        //(a form: read back as assignment[name] or as a nested array)
        $fields = $create['data']['assignment'] ?? ['name' => $create['data']['assignment[name]'] ?? null,
                'points_possible' => $create['data']['assignment[points_possible]'] ?? null];
        $this->assertStringContainsString('copy', $fields['name']);
        $this->assertEquals(10, $fields['points_possible']);
    }

    #[Test]
    public function when_canvas_cant_create_the_copy_nothing_is_copied()
    {
        $this->canvas_error = [500, ['errors' => [['message' => 'Something went wrong']]]];
        $before = \App\Assignment::where('course_id', $this->course->id)->count();
        $this->actingAs($this->instructor)
            ->postJson("/api/assignments/{$this->assignment->id}/create-assignment-from-template", [
                'level' => 'properties_and_questions',
                'assign_to_groups' => 1])
            ->assertJson(['type' => 'error']);
        $this->assertEquals($before, \App\Assignment::where('course_id', $this->course->id)->count());
    }
}
