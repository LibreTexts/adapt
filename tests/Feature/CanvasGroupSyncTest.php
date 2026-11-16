<?php

namespace Tests\Feature;

use App\DiscussionGroup;
use App\Services\Canvas\CanvasGroupSync;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Discuss-it groups taken from a Canvas group set (App\Services\Canvas\CanvasGroupSync).  Canvas group set 40 has
 * "Team 10" (group 2, with student 901) and "Team 2" (group 1, with student 900).
 */
class CanvasGroupSyncTest extends TestCase
{
    use CanvasSyncSetup;

    public function setup(): void
    {
        parent::setUp();
        Bus::fake();
        $this->setUpCanvasCourse();
        DB::table('canvas_users')->insert([
            ['user_id' => $this->student_1->id, 'lti_registration_id' => DB::table('lti_schools')->value('lti_registration_id'), 'canvas_user_id' => '900', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $this->student_2->id, 'lti_registration_id' => DB::table('lti_schools')->value('lti_registration_id'), 'canvas_user_id' => '901', 'created_at' => now(), 'updated_at' => now()]]);
        DB::table('assignment_question')
            ->where('assignment_id', $this->assignment->id)
            ->where('question_id', $this->question_2->id)
            ->update(['discuss_it_settings' => json_encode(['number_of_groups' => 1])]);
        $this->canvas_responses['GET /api/v1/courses/100/group_categories'] = [['id' => 40, 'name' => 'Project teams', 'groups_count' => 2]];
        $this->canvas_responses['GET /api/v1/group_categories/40/groups'] = [['id' => 2, 'name' => 'Team 10'], ['id' => 1, 'name' => 'Team 2']];
        $this->canvas_responses['GET /api/v1/groups/1/users'] = [['id' => 900]];
        $this->canvas_responses['GET /api/v1/groups/2/users'] = [['id' => 901]];
    }

    /**
     * A real student comment on question 2 (discussions need the question's media upload).
     */
    private function studentComments($student): void
    {
        $media_upload_id = DB::table('question_media_uploads')->insertGetId(['question_id' => $this->question_2->id,
            'original_filename' => 'video.mp4',
            'size' => 500,
            's3_key' => 'abc123.mp4',
            'transcript' => '',
            'question_revision_id' => 0,
            'created_at' => now(),
            'updated_at' => now()]);
        $discussion_id = DB::table('discussions')->insertGetId(['assignment_id' => $this->assignment->id,
            'question_id' => $this->question_2->id,
            'media_upload_id' => $media_upload_id,
            'user_id' => $this->instructor->id,
            'created_at' => now(),
            'updated_at' => now()]);
        DB::table('discussion_comments')->insert(['discussion_id' => $discussion_id,
            'user_id' => $student->id,
            'posted_in_assignment_id' => $this->assignment->id,
            'text' => 'My comment',
            'created_at' => now(),
            'updated_at' => now()]);
    }

    private function groupOf($user): ?int
    {
        $group = DB::table('discussion_groups')
            ->where('assignment_id', $this->assignment->id)
            ->where('question_id', $this->question_2->id)
            ->where('user_id', $user->id)
            ->value('group');
        return $group === null ? null : (int)$group;
    }

    #[Test]
    public function the_instructor_can_list_the_course_group_sets()
    {
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/assignments/{$this->assignment->id}/group-sets")
            ->assertJson(['type' => 'success', 'group_sets' => [['id' => '40', 'name' => 'Project teams', 'groups_count' => 2,
                'group_names' => ['Team 2', 'Team 10']]]]);
    }

    #[Test]
    public function choosing_a_group_set_makes_one_group_per_canvas_group_and_places_students()
    {
        $this->actingAs($this->instructor)
            ->patchJson("/api/canvas-sync/assignments/{$this->assignment->id}/questions/{$this->question_2->id}/group-set",
                ['lms_group_category_id' => '40'])
            ->assertJson(['type' => 'success', 'number_of_groups' => 2,
                'groups' => [['group' => 1, 'name' => 'Team 2'], ['group' => 2, 'name' => 'Team 10']]]);

        $settings = json_decode(DB::table('assignment_question')
            ->where('assignment_id', $this->assignment->id)
            ->where('question_id', $this->question_2->id)
            ->value('discuss_it_settings'), true);
        $this->assertEquals(2, $settings['number_of_groups']);
        $this->assertEquals(1, $this->groupOf($this->student_1));
        $this->assertEquals(2, $this->groupOf($this->student_2));
    }

    #[Test]
    public function a_student_opening_the_question_goes_to_their_canvas_group()
    {
        (new CanvasGroupSync())->bind($this->assignment, $this->question_2->id, '40');
        DB::table('discussion_groups')->where('user_id', $this->student_2->id)->delete();

        $this->assertEquals(2, (new DiscussionGroup())->store($this->assignment->id, $this->question_2->id, $this->student_2->id));
    }

    #[Test]
    public function the_discuss_it_settings_report_the_group_set()
    {
        (new CanvasGroupSync())->bind($this->assignment, $this->question_2->id, '40');
        $binding = CanvasGroupSync::binding($this->assignment->id, $this->question_2->id);
        $this->assertEquals('40', $binding->lms_group_category_id);
        $this->assertEquals('Project teams', $binding->lms_group_category_name);
    }

    #[Test]
    public function the_group_set_cannot_be_chosen_once_students_have_commented()
    {
        $this->studentComments($this->student_1);

        $result = (new CanvasGroupSync())->bind($this->assignment, $this->question_2->id, '40');
        $this->assertEquals('error', $result['type']);
        $this->assertNull(CanvasGroupSync::binding($this->assignment->id, $this->question_2->id));
    }

    #[Test]
    public function changes_to_the_canvas_groups_are_picked_up_but_commenters_stay_put()
    {
        (new CanvasGroupSync())->bind($this->assignment, $this->question_2->id, '40');
        //in Canvas, both students swap groups; student_1 has already commented
        $this->canvas_responses['GET /api/v1/groups/1/users'] = [['id' => 901]];
        $this->canvas_responses['GET /api/v1/groups/2/users'] = [['id' => 900]];
        $this->studentComments($this->student_1);

        //refreshed hourly
        DB::table('canvas_group_sets')->update(['synced_at' => now()->subHours(2)]);
        (new CanvasGroupSync())->refreshCourse($this->course->fresh());

        $this->assertEquals(1, $this->groupOf($this->student_1));
        $this->assertEquals(1, $this->groupOf($this->student_2));
        $this->assertStringContainsString('left in their ADAPT group', CanvasGroupSync::binding($this->assignment->id, $this->question_2->id)->message);

        //listed under Recent changes: student_2 moved, student_1 kept
        $changes = collect($this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/changes")
            ->json('changes'))->where('label', 'Discuss-it groups');
        $this->assertTrue($changes->contains(function ($change) {
            return $change['direction'] === 'to_adapt' && strpos($change['note'], '1 student was put in their Canvas group') !== false;
        }));
        $this->assertTrue($changes->contains(function ($change) {
            return $change['direction'] === 'kept_adapt' && strpos($change['note'], 'after commenting') !== false;
        }));

        //and in Status, under the assignment
        $this->assertStatusNote('after commenting');

        //not logged again while nothing changes
        DB::table('canvas_group_sets')->update(['synced_at' => now()->subHours(2)]);
        (new CanvasGroupSync())->refreshCourse($this->course->fresh());
        $this->assertEquals(1, DB::table('canvas_sync_changes')->where('direction', 'kept_adapt')->count());
    }

    private function assertStatusNote(string $text): void
    {
        $assignment = collect($this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->json('assignments'))->firstWhere('id', $this->assignment->id);
        $this->assertNotNull($assignment);
        $this->assertTrue(collect($assignment['warnings'])->contains(function ($warning) use ($text) {
            return strpos($warning, 'Discuss-it groups, question') === 0 && strpos($warning, $text) !== false;
        }));
    }

    #[Test]
    public function renaming_canvas_groups_renames_the_discussion_groups_and_keeps_everyone_in_place()
    {
        (new CanvasGroupSync())->bind($this->assignment, $this->question_2->id, '40');
        $this->studentComments($this->student_1);
        //"Team 2" becomes "Team Zebra", which now sorts after "Team 10"
        $this->canvas_responses['GET /api/v1/group_categories/40/groups'] = [['id' => 2, 'name' => 'Team 10'], ['id' => 1, 'name' => 'Team Zebra']];
        DB::table('canvas_group_sets')->update(['synced_at' => now()->subHours(2)]);
        (new CanvasGroupSync())->refreshCourse($this->course->fresh());

        $binding = CanvasGroupSync::binding($this->assignment->id, $this->question_2->id);
        $this->assertEquals([['group' => 1, 'lms_group_id' => '1', 'name' => 'Team Zebra'], ['group' => 2, 'lms_group_id' => '2', 'name' => 'Team 10']],
            json_decode($binding->groups, true));
        $this->assertNull($binding->message);
        $this->assertEquals(1, $this->groupOf($this->student_1));
        $this->assertEquals(2, $this->groupOf($this->student_2));
        $renames = DB::table('canvas_sync_changes')->where('item', "groups:{$this->question_2->id}")
            ->where('direction', 'to_adapt')->get();
        $this->assertCount(1, $renames);
        $this->assertEquals('Team Zebra', json_decode($renames[0]->to_value));
        $this->assertEquals('Team 2', json_decode($renames[0]->from_value));
    }

    #[Test]
    public function groups_added_in_canvas_after_comments_are_noted_in_status_and_recent_changes()
    {
        (new CanvasGroupSync())->bind($this->assignment, $this->question_2->id, '40');
        $this->studentComments($this->student_1);
        $this->canvas_responses['GET /api/v1/group_categories/40/groups'] = [['id' => 2, 'name' => 'Team 10'], ['id' => 1, 'name' => 'Team 2'], ['id' => 3, 'name' => 'Team 3']];
        DB::table('canvas_group_sets')->update(['synced_at' => now()->subHours(2)]);
        (new CanvasGroupSync())->refreshCourse($this->course->fresh());

        $binding = CanvasGroupSync::binding($this->assignment->id, $this->question_2->id);
        $this->assertCount(2, json_decode($binding->groups, true));
        $this->assertStringContainsString('ADAPT kept the old groups', $binding->message);
        $this->assertEquals(1, DB::table('canvas_sync_changes')->where('item', "groups:{$this->question_2->id}")->where('direction', 'kept_adapt')->count());
        $this->assertStatusNote('ADAPT kept the old groups');
    }

    #[Test]
    public function only_the_course_owner_can_choose_a_group_set()
    {
        $other_instructor = factory(\App\User::class)->create();
        $this->actingAs($other_instructor)
            ->patchJson("/api/canvas-sync/assignments/{$this->assignment->id}/questions/{$this->question_2->id}/group-set",
                ['lms_group_category_id' => '40'])
            ->assertJson(['type' => 'error']);
        $this->assertNull(CanvasGroupSync::binding($this->assignment->id, $this->question_2->id));
    }

    #[Test]
    public function a_student_moved_in_canvas_is_in_the_new_group_when_they_open_the_question()
    {
        (new CanvasGroupSync())->bind($this->assignment, $this->question_2->id, '40');
        $this->assertEquals(2, $this->groupOf($this->student_2));
        //in Canvas, student_2 moves from Team 10 (group 2) to Team 2 (group 1); no hourly sync has run
        $this->canvas_responses['GET /api/v1/groups/1/users'] = [['id' => 900], ['id' => 901]];
        $this->canvas_responses['GET /api/v1/groups/2/users'] = [];
        $this->actingAs($this->student_2)
            ->getJson("/api/discussion-groups/assignment/{$this->assignment->id}/question/{$this->question_2->id}")
            ->assertJson(['type' => 'success', 'group' => 1]);
        $this->assertEquals(1, $this->groupOf($this->student_2));

        //Canvas is asked at most every few minutes for the set, however many students open the question
        $this->canvas_responses['GET /api/v1/groups/1/users'] = [['id' => 900]];
        $this->canvas_responses['GET /api/v1/groups/2/users'] = [['id' => 901]];
        $this->actingAs($this->student_2)
            ->getJson("/api/discussion-groups/assignment/{$this->assignment->id}/question/{$this->question_2->id}")
            ->assertJson(['group' => 1]);
        $this->travel(CanvasGroupSync::REFRESH_ON_OPEN_SECONDS + 1)->seconds();
        $this->actingAs($this->student_2)
            ->getJson("/api/discussion-groups/assignment/{$this->assignment->id}/question/{$this->question_2->id}")
            ->assertJson(['group' => 2]);
    }

    #[Test]
    public function a_student_who_has_commented_is_not_moved_when_they_open_the_question()
    {
        (new CanvasGroupSync())->bind($this->assignment, $this->question_2->id, '40');
        $this->studentComments($this->student_2);
        $this->canvas_responses['GET /api/v1/groups/1/users'] = [['id' => 900], ['id' => 901]];
        $this->canvas_responses['GET /api/v1/groups/2/users'] = [];
        $this->actingAs($this->student_2)
            ->getJson("/api/discussion-groups/assignment/{$this->assignment->id}/question/{$this->question_2->id}")
            ->assertJson(['group' => 2]);
    }

    #[Test]
    public function the_instructor_can_refresh_the_groups_from_canvas_right_away()
    {
        (new CanvasGroupSync())->bind($this->assignment, $this->question_2->id, '40');
        $this->canvas_responses['GET /api/v1/groups/1/users'] = [['id' => 900], ['id' => 901]];
        $this->canvas_responses['GET /api/v1/groups/2/users'] = [];
        $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/assignments/{$this->assignment->id}/questions/{$this->question_2->id}/group-set/refresh")
            ->assertJson(['type' => 'success', 'message' => '1 student was put in their Canvas group.',
                'group_set' => ['id' => '40', 'groups' => [['group' => 1, 'name' => 'Team 2'], ['group' => 2, 'name' => 'Team 10']]]]);
        $this->assertEquals(1, $this->groupOf($this->student_2));
        $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/assignments/{$this->assignment->id}/questions/{$this->question_2->id}/group-set/refresh")
            ->assertJson(['type' => 'success', 'message' => 'Everyone is already in their Canvas group.']);
    }
}
