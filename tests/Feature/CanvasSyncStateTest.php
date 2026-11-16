<?php

namespace Tests\Feature;

use App\Assignment;
use App\Services\Canvas\CanvasAssignmentSync;
use App\Services\Canvas\CanvasSyncState;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The comparison and merge rules of the two-way Canvas sync, without a database or Canvas.
 */
class CanvasSyncStateTest extends TestCase
{
    private function _canvasAssignment(array $overrides = [], array $fields = []): array
    {
        return array_merge(['id' => 555,
            'published' => true,
            'only_visible_to_overrides' => false,
            'unlock_at' => '2026-11-20T16:00:00Z',
            'due_at' => '2026-11-27T07:59:59Z',
            'points_possible' => 10,
            'updated_at' => '2026-11-16T10:00:00Z',
            'overrides' => $overrides], $fields);
    }

    private function _courseTiming(string $available_from = '2026-11-20 16:00:00', string $due = '2026-11-27 07:59:00'): array
    {
        return ['group' => 'course', 'group_id' => 1, 'available_from' => $available_from, 'due' => $due];
    }

    #[Test]
    public function canvas_seconds_and_adapt_minutes_compare_equal()
    {
        $this->assertSame('2026-11-27 07:59', CanvasSyncState::normalizeDate('2026-11-27T07:59:59Z'));
        $this->assertSame('2026-11-27 07:59', CanvasSyncState::normalizeDate('2026-11-27 07:59:00'));
        $this->assertSame('2026-11-27 07:59', CanvasSyncState::normalizeDate('2026-11-26T23:59:59-08:00'));
        $this->assertNull(CanvasSyncState::normalizeDate(null));
        $this->assertSame('2026-11-27T07:59:00Z', CanvasSyncState::toIso('2026-11-27 07:59'));
    }

    #[Test]
    public function identical_assignments_have_identical_states()
    {
        $canvas = CanvasSyncState::fromCanvas($this->_canvasAssignment(), [], []);
        $adapt = CanvasSyncState::fromAdapt(true, [$this->_courseTiming()], [], [], 10.0);
        $this->assertSame($adapt['state'], $canvas['state']);
        $this->assertSame([], CanvasSyncState::changedKeys($adapt['state'], $canvas['state']));
    }

    #[Test]
    public function only_managed_sections_and_students_are_compared()
    {
        $canvas = CanvasSyncState::fromCanvas($this->_canvasAssignment([
            ['id' => 1, 'course_section_id' => 70, 'due_at' => '2026-11-28T07:59:00Z', 'unlock_at' => null],
            ['id' => 2, 'course_section_id' => 71, 'due_at' => '2026-11-29T07:59:00Z', 'unlock_at' => null],
            ['id' => 3, 'student_ids' => [900, 901], 'due_at' => '2026-11-30T07:59:00Z', 'unlock_at' => null]]),
            [70], [900]);
        $this->assertArrayHasKey('section:70', $canvas['state']);
        $this->assertArrayNotHasKey('section:71', $canvas['state']);
        $this->assertArrayHasKey('student:900', $canvas['state']);
        $this->assertArrayNotHasKey('student:901', $canvas['state']);
    }

    #[Test]
    public function group_overrides_become_student_dates_but_a_students_own_override_comes_first()
    {
        $canvas = CanvasSyncState::fromCanvas($this->_canvasAssignment([
            ['id' => 1, 'group_id' => 40, 'due_at' => '2026-12-01T07:59:00Z', 'unlock_at' => null],
            ['id' => 2, 'student_ids' => [900], 'due_at' => '2026-12-05T07:59:00Z', 'unlock_at' => null]]),
            [], [900, 901], ['40' => ['900', '901']]);
        $this->assertSame('2026-12-05 07:59', $canvas['state']['student:900']['due_at']);
        $this->assertSame('2026-12-01 07:59', $canvas['state']['student:901']['due_at']);
        $this->assertSame(['student:901'], $canvas['group_derived']);
    }

    #[Test]
    public function assigned_only_to_sections_has_no_base_dates()
    {
        $canvas = CanvasSyncState::fromCanvas($this->_canvasAssignment([], ['only_visible_to_overrides' => true]), [], []);
        $this->assertNull($canvas['state']['base']);
        $adapt = CanvasSyncState::fromAdapt(true, [['group' => 'section', 'group_id' => 5,
            'available_from' => '2026-11-20 16:00:00', 'due' => '2026-11-27 07:59:00']], [5 => '70'], []);
        $this->assertNull($adapt['state']['base']);
        $this->assertArrayHasKey('section:70', $adapt['state']);
    }

    #[Test]
    public function the_side_that_changed_wins()
    {
        $agreed = CanvasSyncState::fromAdapt(false, [$this->_courseTiming()], [], [], 10.0)['state'];

        //published in Canvas, ADAPT untouched -> ADAPT shows it
        $canvas = CanvasSyncState::fromCanvas($this->_canvasAssignment(), [], [])['state'];
        $merge = CanvasSyncState::merge($agreed, $canvas, $agreed, CanvasSyncState::ADAPT_WINS);
        $this->assertTrue($merge['merged']['published']);
        $this->assertSame(CanvasSyncState::CANVAS_WINS, $merge['winners']['published']);

        //due date changed in ADAPT, Canvas untouched -> Canvas gets it, even with Canvas as the tie breaker
        $adapt = CanvasSyncState::fromAdapt(false, [$this->_courseTiming('2026-11-20 16:00:00', '2026-12-04 07:59:00')], [], [], 10.0)['state'];
        $canvas_unpublished = CanvasSyncState::fromCanvas($this->_canvasAssignment([], ['published' => false]), [], [])['state'];
        $merge = CanvasSyncState::merge($adapt, $canvas_unpublished, $agreed, CanvasSyncState::CANVAS_WINS);
        $this->assertSame('2026-12-04 07:59', $merge['merged']['base']['due_at']);
        $this->assertSame(CanvasSyncState::ADAPT_WINS, $merge['winners']['base']);
    }

    #[Test]
    public function both_changed_uses_the_tie_breaker_and_agreeing_changes_need_nothing()
    {
        $agreed = CanvasSyncState::fromAdapt(true, [$this->_courseTiming()], [], [], 10.0)['state'];
        $adapt = CanvasSyncState::fromAdapt(true, [$this->_courseTiming('2026-11-20 16:00:00', '2026-12-04 07:59:00')], [], [], 10.0)['state'];
        $canvas = CanvasSyncState::fromCanvas($this->_canvasAssignment([], ['due_at' => '2026-12-11T07:59:00Z']), [], [])['state'];
        $this->assertSame('2026-12-11 07:59', CanvasSyncState::merge($adapt, $canvas, $agreed, CanvasSyncState::CANVAS_WINS)['merged']['base']['due_at']);
        $this->assertSame('2026-12-04 07:59', CanvasSyncState::merge($adapt, $canvas, $agreed, CanvasSyncState::ADAPT_WINS)['merged']['base']['due_at']);

        $same_change = CanvasSyncState::fromCanvas($this->_canvasAssignment([], ['due_at' => '2026-12-04T07:59:00Z']), [], [])['state'];
        $merge = CanvasSyncState::merge($adapt, $same_change, $agreed, CanvasSyncState::CANVAS_WINS);
        $this->assertSame('agree', $merge['winners']['base']);
    }

    #[Test]
    public function a_removed_override_is_removed_on_the_other_side()
    {
        $agreed = CanvasSyncState::fromAdapt(true, [$this->_courseTiming(),
            ['group' => 'user', 'group_id' => 12, 'available_from' => '2026-11-20 16:00:00', 'due' => '2026-12-04 07:59:00']],
            [], [12 => '900'], 10.0)['state'];
        $adapt = $agreed;
        $canvas = CanvasSyncState::fromCanvas($this->_canvasAssignment(), [], ['900'])['state'];
        $merge = CanvasSyncState::merge($adapt, $canvas, $agreed, CanvasSyncState::ADAPT_WINS);
        $this->assertArrayNotHasKey('student:900', $merge['merged']);
        $this->assertSame(['student:900'], CanvasSyncState::changedKeys($adapt, $merge['merged']));
    }

    #[Test]
    public function the_first_sync_follows_the_instructors_choice_and_points_merge_like_everything_else()
    {
        $adapt = CanvasSyncState::fromAdapt(false, [$this->_courseTiming()], [], [], 12.0)['state'];
        $canvas = CanvasSyncState::fromCanvas($this->_canvasAssignment(), [], [])['state'];
        //first sync, Canvas made to match ADAPT
        $merge = CanvasSyncState::merge($adapt, $canvas, null, CanvasSyncState::ADAPT_WINS);
        $this->assertFalse($merge['merged']['published']);
        $this->assertSame(12.0, $merge['merged']['points']);
        //first sync, ADAPT made to match Canvas
        $merge = CanvasSyncState::merge($adapt, $canvas, null, CanvasSyncState::CANVAS_WINS);
        $this->assertTrue($merge['merged']['published']);
        $this->assertSame(10.0, $merge['merged']['points']);
        $this->assertSame('canvas', $merge['winners']['points']);
        //later, only Canvas changed the points: Canvas's points win (CanvasAssignmentSync decides whether ADAPT takes them)
        $merge = CanvasSyncState::merge($adapt, $canvas, $adapt, CanvasSyncState::ADAPT_WINS);
        $this->assertSame(10.0, $merge['merged']['points']);
    }

    #[Test]
    public function students_with_the_same_dates_share_an_override()
    {
        $dates = ['unlock_at' => null, 'due_at' => '2026-12-04 07:59'];
        $other = ['unlock_at' => null, 'due_at' => '2026-12-05 07:59'];
        $groups = CanvasSyncState::studentOverrideGroups(['student:1' => $dates, 'student:2' => $dates, 'student:3' => $other, 'base' => $dates]);
        $this->assertCount(2, $groups);
        $this->assertSame(['1', '2'], $groups[0]['student_ids']);
    }

    #[Test]
    public function canvas_dates_become_assign_tos_in_the_assignment_form_shape()
    {
        $assignment = new Assignment();
        $assignment->course_id = 3;
        $assignment->late_policy = 'deduction';
        $timings = [['group' => 'course', 'group_id' => 3, 'available_from' => '2026-11-20 16:00:00', 'due' => '2026-11-27 07:59:00',
            'final_submission_deadline' => '2026-11-30 07:59:00', 'time_limit' => null, 'updated_at' => null],
            ['group' => 'user', 'group_id' => 44, 'available_from' => '2026-11-20 16:00:00', 'due' => '2026-12-27 07:59:00',
                'final_submission_deadline' => '2026-12-30 07:59:00', 'time_limit' => null, 'updated_at' => null]];
        $merged = ['published' => true,
            'base' => ['unlock_at' => '2026-11-21 16:00', 'due_at' => '2026-12-02 07:59'],
            'student:900' => ['unlock_at' => null, 'due_at' => '2026-12-09 07:59']];
        $result = (new CanvasAssignmentSync())->assignTosFromMerged($assignment, $timings, $merged, [], [12 => '900']);
        $this->assertNull($result['error']);
        $assign_tos = $result['assign_tos'];
        $this->assertCount(3, $assign_tos);
        //user 44 has no Canvas id, so keeps their ADAPT dates
        $this->assertSame([['value' => ['user_id' => 44]]], $assign_tos[0]['groups']);
        $this->assertSame('2026-12-27', $assign_tos[0]['due_date']);
        //user 12's unlock date comes from the course when Canvas has none; the final deadline moves up to the due date
        $this->assertSame([['value' => ['user_id' => 12]]], $assign_tos[1]['groups']);
        $this->assertSame('2026-11-20', $assign_tos[1]['available_from_date']);
        $this->assertSame('2026-12-09', $assign_tos[1]['final_submission_deadline_date']);
        //the course group, last
        $this->assertSame([['value' => ['course_id' => 3]]], $assign_tos[2]['groups']);
        $this->assertSame('2026-12-02', $assign_tos[2]['due_date']);
        $this->assertSame('07:59:00', $assign_tos[2]['due_time']);
        $this->assertSame('2026-12-02', $assign_tos[2]['final_submission_deadline_date']);
    }

    #[Test]
    public function canvas_cannot_leave_an_assignment_assigned_to_no_one()
    {
        $assignment = new Assignment();
        $assignment->course_id = 3;
        $assignment->late_policy = 'not accepted';
        $timings = [['group' => 'course', 'group_id' => 3, 'available_from' => '2026-11-20 16:00:00', 'due' => '2026-11-27 07:59:00',
            'final_submission_deadline' => null, 'time_limit' => null, 'updated_at' => null]];
        $result = (new CanvasAssignmentSync())->assignTosFromMerged($assignment, $timings, ['published' => true, 'base' => null], [], []);
        $this->assertNotNull($result['error']);
    }
}
