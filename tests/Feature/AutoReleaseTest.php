<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use App\Assignment;
use App\AssignmentGroup;
use App\AssignToTiming;
use App\AutoRelease;
use App\Course;
use App\User;
use Carbon\Carbon;
use Tests\TestCase;

class AutoReleaseTest extends TestCase
{
    public function setup(): void
    {

        parent::setUp();
        $user = factory(User::class)->create();
        $this->course = factory(Course::class)->create(['user_id' => $user->id]);
        $this->assignment = factory(Assignment::class)->create([
            'course_id' => $this->course->id,
            'shown' => 0,
            'show_scores' => 0,
            'solutions_released' => 0,
            'students_can_view_assignment_statistics' => 0]);
    }


    #[Test]
    public function global_update_options_only_include_assignment_groups_used_in_the_course()
    {
        $exam = $this->_assignmentGroupId('Exam');
        $lab = $this->_assignmentGroupId('Lab');
        $this->assignment->update(['assignment_group_id' => $exam]);

        $options = $this->actingAs(User::find($this->course->user_id))
            ->getJson("/api/auto-release/global-release-auto-update-options/course/{$this->course->id}")
            ->assertJson(['type' => 'success'])
            ->json('global_auto_release_update_options');

        $values = array_column($options, 'value');
        $this->assertContains($this->assignment->id, $values);
        $this->assertContains("assignment-group-$exam", $values);
        $this->assertNotContains("assignment-group-$lab", $values);
        $this->assertContains(-1, $values);
    }

    #[Test]
    public function global_update_by_assignment_group_only_updates_that_group_in_that_course()
    {
        $exam = $this->_assignmentGroupId('Exam');
        $homework = $this->_assignmentGroupId('Homework');
        $user = User::find($this->course->user_id);
        $other_course = factory(Course::class)->create(['user_id' => $user->id]);
        $off = ['shown' => 0, 'show_scores' => 0, 'solutions_released' => 0, 'students_can_view_assignment_statistics' => 0];

        $this->assignment->update(['assignment_group_id' => $exam]);
        $exam_2 = factory(Assignment::class)->create($off + ['course_id' => $this->course->id, 'assignment_group_id' => $exam, 'order' => 2]);
        $homework_1 = factory(Assignment::class)->create($off + ['course_id' => $this->course->id, 'assignment_group_id' => $homework, 'order' => 3]);
        $other_course_exam = factory(Assignment::class)->create($off + ['course_id' => $other_course->id, 'assignment_group_id' => $exam]);
        $in_group = [$this->assignment->id, $exam_2->id];
        $not_in_group = [$homework_1->id, $other_course_exam->id];
        foreach (array_merge($in_group, $not_in_group) as $assignment_id) {
            AutoRelease::create(['type' => 'assignment', 'type_id' => $assignment_id, 'shown' => '1 day', 'shown_activated' => 0]);
        }

        foreach (['manual', 'auto'] as $setting) {
            $this->actingAs($user)
                ->patchJson("/api/auto-release/global-update/course/{$this->course->id}", [
                    'update_item' => "assignment-group-$exam",
                    'update_name' => 'Assignment Group: Exam',
                    'setting' => $setting,
                    'value' => 1])
                ->assertJson(['type' => 'success',
                    'message' => "The '$setting' setting has been turned on for all assignments in the assignment group Exam."]);
        }

        foreach ($in_group as $assignment_id) {
            $this->assertDatabaseHas('assignments', ['id' => $assignment_id, 'shown' => 1, 'show_scores' => 1, 'solutions_released' => 1]);
            $this->assertDatabaseHas('auto_releases', ['type_id' => $assignment_id, 'type' => 'assignment', 'shown_activated' => 1]);
        }
        foreach ($not_in_group as $assignment_id) {
            $this->assertDatabaseHas('assignments', ['id' => $assignment_id, 'shown' => 0, 'show_scores' => 0, 'solutions_released' => 0]);
            $this->assertDatabaseHas('auto_releases', ['type_id' => $assignment_id, 'type' => 'assignment', 'shown_activated' => 0]);
        }
    }

    #[Test]
    public function global_update_for_an_assignment_group_not_in_the_course_returns_an_error()
    {
        $this->assignment->update(['assignment_group_id' => $this->_assignmentGroupId('Exam')]);
        $this->actingAs(User::find($this->course->user_id))
            ->patchJson("/api/auto-release/global-update/course/{$this->course->id}", [
                'update_item' => 'assignment-group-' . $this->_assignmentGroupId('Lab'),
                'setting' => 'manual',
                'value' => 1])
            ->assertJson(['type' => 'error', 'message' => 'There are no assignments in your course with that assignment group.']);
    }

    #[Test]
    public function global_update_for_a_single_assignment_still_works()
    {
        $this->actingAs(User::find($this->course->user_id))
            ->patchJson("/api/auto-release/global-update/course/{$this->course->id}", [
                'update_item' => $this->assignment->id,
                'update_name' => 'First Assignment',
                'setting' => 'manual',
                'value' => 1])
            ->assertJson(['type' => 'success', 'message' => "The 'manual' setting has been turned on for the assignment First Assignment."]);
        $this->assertDatabaseHas('assignments', ['id' => $this->assignment->id, 'shown' => 1]);
    }

    #[Test]
    public function immediate_releases_are_exactly_what_the_command_releases_once_auto_is_on()
    {
        $user = User::find($this->course->user_id);
        $timings = ['shown' => '1 day'];
        foreach (['show_scores', 'solutions_released', 'students_can_view_assignment_statistics'] as $key) {
            $timings[$key] = '1 hour';
            $timings["{$key}_after"] = 'due date';
        }
        $off = ['shown' => 0, 'show_scores' => 0, 'solutions_released' => 0, 'students_can_view_assignment_statistics' => 0, 'course_id' => $this->course->id];
        $past = $this->assignment;
        $past->update(['name' => 'Past', 'solutions_released' => 1]);
        $open = factory(Assignment::class)->create($off + ['name' => 'Open', 'order' => 2]);
        $future = factory(Assignment::class)->create($off + ['name' => 'Future', 'order' => 3]);
        $past_clicker = factory(Assignment::class)->create($off + ['name' => 'Clicker', 'order' => 4, 'assessment_type' => 'clicker']);
        $past_no_timings = factory(Assignment::class)->create($off + ['name' => 'No timings', 'order' => 5]);
        $one_section_still_open = factory(Assignment::class)->create(['name' => 'Two sections', 'order' => 6, 'shown' => 1] + $off);
        foreach ([[$past, -60, -50], [$open, -1, 5], [$future, 10, 20], [$past_clicker, -60, -50], [$past_no_timings, -60, -50],
                     [$one_section_still_open, -60, -50], [$one_section_still_open, -60, 5]] as [$assignment, $available_from, $due]) {
            $assignToTiming = new AssignToTiming();
            $assignToTiming->assignment_id = $assignment->id;
            $assignToTiming->available_from = Carbon::now()->addDays($available_from);
            $assignToTiming->due = Carbon::now()->addDays($due);
            $assignToTiming->save();
        }
        foreach ([$past, $open, $future, $past_clicker, $one_section_still_open] as $assignment) {
            AutoRelease::create($timings + ['type' => 'assignment', 'type_id' => $assignment->id]);
        }

        $immediate_releases = $this->actingAs($user)
            ->getJson("/api/auto-release/global-update/course/{$this->course->id}/immediate-releases?update_item=-1")
            ->assertJson(['type' => 'success'])
            ->json('immediate_releases');
        $this->assertEquals([
            ['id' => $past->id, 'name' => 'Past', 'keys' => ['shown', 'show_scores', 'students_can_view_assignment_statistics'], 'items' => ['Assignment', 'Scores', 'Statistics']],
            ['id' => $open->id, 'name' => 'Open', 'keys' => ['shown'], 'items' => ['Assignment']]
        ], $immediate_releases);

        //just checking doesn't change anything
        $this->assertEquals(0, $past->fresh()->shown);

        $this->actingAs($user)
            ->patchJson("/api/auto-release/global-update/course/{$this->course->id}", ['update_item' => -1, 'setting' => 'auto', 'value' => 1])
            ->assertJson(['type' => 'success']);
        $this->artisan('process:autoRelease');
        $keys = ['shown', 'show_scores', 'solutions_released', 'students_can_view_assignment_statistics'];
        $this->assertEquals([1, 1, 1, 1], array_values($past->fresh()->only($keys)));
        $this->assertEquals([1, 0, 0, 0], array_values($open->fresh()->only($keys)));
        $this->assertEquals([0, 0, 0, 0], array_values($future->fresh()->only($keys)));
        $this->assertEquals([0, 0, 0, 0], array_values($past_clicker->fresh()->only($keys)));
        $this->assertEquals([0, 0, 0, 0], array_values($past_no_timings->fresh()->only($keys)));
        $this->assertEquals([1, 0, 0, 0], array_values($one_section_still_open->fresh()->only($keys)));
    }

    #[Test]
    public function immediate_releases_can_be_limited_to_an_assignment_group_or_a_single_assignment()
    {
        $exam = $this->_assignmentGroupId('Exam');
        $this->assignment->update(['assignment_group_id' => $exam]);
        $homework = factory(Assignment::class)->create(['course_id' => $this->course->id, 'shown' => 0, 'order' => 2,
            'assignment_group_id' => $this->_assignmentGroupId('Homework')]);
        foreach ([$this->assignment, $homework] as $assignment) {
            AutoRelease::create(['type' => 'assignment', 'type_id' => $assignment->id, 'shown' => '1 day']);
            $assignToTiming = new AssignToTiming();
            $assignToTiming->assignment_id = $assignment->id;
            $assignToTiming->available_from = Carbon::now()->subDays(60);
            $assignToTiming->due = Carbon::now()->subDays(50);
            $assignToTiming->save();
        }
        foreach (["assignment-group-$exam" => $this->assignment->id, $homework->id => $homework->id] as $update_item => $expected_id) {
            $immediate_releases = $this->actingAs(User::find($this->course->user_id))
                ->getJson("/api/auto-release/global-update/course/{$this->course->id}/immediate-releases?update_item=$update_item")
                ->json('immediate_releases');
            $this->assertEquals([$expected_id], array_column($immediate_releases, 'id'));
        }
    }

    #[Test]
    public function non_owner_cannot_get_immediate_releases()
    {
        $this->actingAs(factory(User::class)->create());
        foreach ([-1, $this->assignment->id, 'assignment-group-1'] as $update_item) {
            $this->getJson("/api/auto-release/global-update/course/{$this->course->id}/immediate-releases?update_item=$update_item")
                ->assertJson(['type' => 'error', 'message' => 'You are not allowed to globally update the auto-releases for this course.']);
        }
    }

    #[Test]
    public function non_owner_cannot_do_global_auto_release_for_an_assignment_group()
    {
        $this->actingAs(factory(User::class)->create())
            ->patchJson("/api/auto-release/global-update/course/{$this->course->id}", [
                'update_item' => 'assignment-group-' . $this->assignment->assignment_group_id,
                'setting' => 'manual',
                'value' => 1])
            ->assertJson(['message' => 'You are not allowed to globally update the auto-releases for this course.']);
    }

    #[Test]
    public function non_owner_cannot_do_global_auto_release_for_course()
    {
        $user_2 = factory(User::class)->create();
        $this->actingAs($user_2)
            ->patchJson("/api/auto-release/global-update/course/{$this->course->id}", ['update_item' => -1])
            ->assertJson(['message' => 'You are not allowed to globally update the auto-releases for this course.']);
    }

    #[Test]
    public function auto_release_for_course_cannot_be_updated_by_non_owner()
    {
        $user_2 = factory(User::class)->create();
        $this->actingAs($user_2)
            ->patchJson("/api/courses/auto-release/{$this->course->id}")
            ->assertJson(['message' => 'You are not allowed to set the auto-release for this course.']);
    }

    #[Test]
    public function compare_assignment_to_course_default_can_only_be_done_by_instructor()
    {
        $user_2 = factory(User::class)->create(['role' => 3]);
        $this->actingAs($user_2)
            ->getJson("/api/auto-release/compare-to-default/assignment/{$this->assignment->id}/course/{$this->course->id}")
            ->assertJson(['message' => 'You are not allowed to compare the assignment auto-release to the default course auto-release.']);

    }

    #[Test]
    public function correctly_updates_shown_when_past_earliest_assign_to()
    {
        //show 30 minutes before it becomes available.
        //Now it's 1pm.  Available at 1:20pm
        $autoRelease = new AutoRelease();
        $autoRelease->shown = '30 minutes';
        $autoRelease->type = 'assignment';
        $autoRelease->type_id = $this->assignment->id;
        $this->_activateAll($autoRelease);
        $autoRelease->save();


        $assignToTiming = new AssignToTiming();
        $assignToTiming->assignment_id = $this->assignment->id;
        $assignToTiming->available_from = Carbon::now()->add('20 minutes');
        $assignToTiming->due = Carbon::now()->addHours();
        $assignToTiming->save();

        $assignToTiming = new AssignToTiming();
        $assignToTiming->assignment_id = $this->assignment->id;
        $assignToTiming->available_from = Carbon::now()->add('10 minutes');
        $assignToTiming->due = Carbon::now()->addHours();
        $assignToTiming->save();
        $this->artisan('process:autoRelease');
        $this->assertDatabaseHas('assignments', ['shown' => 1]);

    }

    #[Test]
    public function does_not_update_shown_when_not_past_earliest_assign_to()
    {
        //show 30 minutes before it becomes available.
        //Now it's 1pm.  Available at 2pm

        $autoRelease = new AutoRelease();
        $autoRelease->shown = '30 minutes';
        $autoRelease->type = 'assignment';
        $autoRelease->type_id = $this->assignment->id;
        $this->_activateAll($autoRelease);
        $autoRelease->save();

        $assignToTiming = new AssignToTiming();
        $assignToTiming->assignment_id = $this->assignment->id;
        $assignToTiming->available_from = Carbon::now()->addHours();
        $assignToTiming->due = Carbon::now()->addHours();
        $assignToTiming->save();

        $assignToTiming = new AssignToTiming();
        $assignToTiming->assignment_id = $this->assignment->id;
        $assignToTiming->available_from = Carbon::now()->addHours();
        $assignToTiming->due = Carbon::now()->addHours();
        $assignToTiming->save();
        $this->artisan('process:autoRelease');
        $this->assertDatabaseHas('assignments', ['shown' => 0]);


    }

    #[Test]
    public function correctly_updates_post_releases_when_past_latest_due()
    {
        //release solutions 30 minutes after last due
        //Now it's 1pm.  Latest due 12pm.  Release solutions at 12:30pm


        $autoRelease = new AutoRelease();
        $autoRelease->show_scores = '30 minutes';
        $autoRelease->solutions_released = '30 minutes';
        $autoRelease->students_can_view_assignment_statistics = '30 minutes';
        $autoRelease->type = 'assignment';
        $autoRelease->type_id = $this->assignment->id;
        $this->_activateAll($autoRelease);
        $autoRelease->save();


        $assignToTiming = new AssignToTiming();
        $assignToTiming->assignment_id = $this->assignment->id;
        $assignToTiming->available_from = Carbon::now()->subHours();
        $assignToTiming->due = Carbon::now()->subHours();
        $assignToTiming->save();

        $assignToTiming = new AssignToTiming();
        $assignToTiming->assignment_id = $this->assignment->id;
        $assignToTiming->available_from = Carbon::now()->subHours();
        $assignToTiming->due = Carbon::now()->subHours();
        $assignToTiming->save();
        $this->artisan('process:autoRelease');
        $this->assertDatabaseHas('assignments', ['show_scores' => 1,
            'solutions_released' => 1,
            'students_can_view_assignment_statistics' => 1]);

    }

    #[Test]
    public function correctly_does_not_update_if_final_submission_deadline_is_chosen_but_not_past()
    {
        //release solutions 30 minutes after last final submission deadline
        //Now it's 1pm.  Latest final submission deadline 12pm.  Release solutions at 12:30pm

        $autoRelease = new AutoRelease();
        $autoRelease->show_scores = '30 minutes';
        $autoRelease->solutions_released = '30 minutes';
        $autoRelease->students_can_view_assignment_statistics = '30 minutes';
        $autoRelease->students_can_view_assignment_statistics_after = 'final submission deadline';
        $autoRelease->type = 'assignment';
        $this->_activateAll($autoRelease);
        $autoRelease->type_id = $this->assignment->id;
        $autoRelease->save();


        $assignToTiming = new AssignToTiming();
        $assignToTiming->assignment_id = $this->assignment->id;
        $assignToTiming->available_from = Carbon::now()->subHours();
        $assignToTiming->due = Carbon::now()->subHours();
        $assignToTiming->save();

        $assignToTiming = new AssignToTiming();
        $assignToTiming->assignment_id = $this->assignment->id;
        $assignToTiming->available_from = Carbon::now()->subHours();
        $assignToTiming->due = Carbon::now()->subHours();
        $assignToTiming->final_submission_deadline = Carbon::now()->addHours();
        $assignToTiming->save();
        $this->artisan('process:autoRelease');
        $this->assertDatabaseHas('assignments', ['show_scores' => 1,
            'solutions_released' => 1,
            'students_can_view_assignment_statistics' => 0]);//not this since it's going by the final submission deadline

    }

    #[Test]
    public function does_not_update_post_releases_when_not_past_latest_due()
    {
        //release solutions 30 minutes after last due
        //Now it's 1pm.  Latest due 2pm.  Release solutions at 2:30pm


        $autoRelease = new AutoRelease();
        $autoRelease->show_scores = '30 minutes';
        $autoRelease->solutions_released = '30 minutes';
        $autoRelease->students_can_view_assignment_statistics = '30 minutes';
        $autoRelease->type = 'assignment';

        $this->_activateAll($autoRelease);
        $autoRelease->type_id = $this->assignment->id;
        $autoRelease->save();


        $assignToTiming = new AssignToTiming();
        $assignToTiming->assignment_id = $this->assignment->id;
        $assignToTiming->available_from = Carbon::now()->subHours();
        $assignToTiming->due = Carbon::now()->addHour();
        $assignToTiming->save();

        $assignToTiming = new AssignToTiming();
        $assignToTiming->assignment_id = $this->assignment->id;
        $assignToTiming->available_from = Carbon::now()->subHours();
        $assignToTiming->due = Carbon::now()->addHour();
        $assignToTiming->save();
        $this->artisan('process:autoRelease');
        $this->assertDatabaseHas('assignments', ['show_scores' => 0,
            'solutions_released' => 0,
            'students_can_view_assignment_statistics' => 0]);


    }

    private function _assignmentGroupId(string $assignment_group): int
    {
        return AssignmentGroup::firstOrCreate(['assignment_group' => $assignment_group, 'user_id' => 0, 'course_id' => 0])->id;
    }

    private function _activateAll($autoRelease)
    {
        $autoRelease->shown_activated = 1;
        $autoRelease->solutions_released_activated = 1;
        $autoRelease->show_scores_activated = 1;
        $autoRelease->students_can_view_assignment_statistics_activated = 1;
    }


}
