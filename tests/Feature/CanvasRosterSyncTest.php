<?php

namespace Tests\Feature;

use App\Enrollment;
use App\Section;
use App\Services\Canvas\CanvasAssignmentSync;
use App\Services\Canvas\CanvasRosterSync;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Canvas as the roster (App\Services\Canvas\CanvasRosterSync): matching sections, placing students in their Canvas
 * sections, and students removed from the Canvas course waiting for the instructor.
 */
class CanvasRosterSyncTest extends TestCase
{
    use DatabaseTransactions;
    use CanvasSyncSetup;

    /** @var Section */
    private $lab;

    /** @var array Canvas students by id, with their enrollments */
    private $roster;

    public function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Cache::flush();
        $this->setUpCanvasCourse();
        $this->lab = factory(Section::class)->create(['course_id' => $this->course->id, 'name' => 'Tuesday lab']);
        //every ADAPT section has its test student
        foreach ([$this->section, $this->lab] as $section) {
            $fake = factory(User::class)->create(['role' => 3, 'fake_student' => 1]);
            factory(Enrollment::class)->create(['user_id' => $fake->id, 'section_id' => $section->id, 'course_id' => $this->course->id]);
        }
        $lti_registration_id = DB::table('lti_schools')->where('school_id', $this->course->school_id)->value('lti_registration_id');
        foreach ([[$this->student_1, '900'], [$this->student_2, '901']] as [$student, $canvas_user_id]) {
            DB::table('canvas_users')->insert(['user_id' => $student->id,
                'lti_registration_id' => $lti_registration_id,
                'canvas_user_id' => $canvas_user_id,
                'created_at' => now(),
                'updated_at' => now()]);
        }
        $this->canvas_responses['GET /api/v1/courses/100/sections'] = [['id' => 70, 'name' => 'Section A'], ['id' => 71, 'name' => 'CHEM 101-02 Fall 2026']];
        $this->roster = ['900' => $this->canvasStudent(900, 70), '901' => $this->canvasStudent(901, 71)];
        $this->useRoster();
    }

    private function canvasStudent(int $id, int $section_id, string $state = 'active'): array
    {
        return ['id' => $id, 'enrollments' => [['type' => 'StudentEnrollment', 'enrollment_state' => $state, 'course_section_id' => $section_id]]];
    }

    private function useRoster(): void
    {
        $this->canvas_responses['GET /api/v1/courses/100/users'] = array_values($this->roster);
    }

    private function sectionOf(User $student): int
    {
        return (int)DB::table('enrollments')->where('course_id', $this->course->id)->where('user_id', $student->id)->value('section_id');
    }

    private function sync(): array
    {
        return (new CanvasAssignmentSync())->syncCourse($this->course->fresh());
    }

    #[Test]
    public function the_matching_screen_shows_both_sides_with_name_matches_suggested()
    {
        $data = $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/sections")
            ->assertJson(['type' => 'success'])
            ->json();
        $adapt = collect($data['adapt_sections'])->keyBy('name');
        $this->assertEquals('70', $adapt['Section A']['suggested_canvas_section_id'] ?? $adapt['Section A']['canvas_section_id']);
        $this->assertNull($adapt['Tuesday lab']['canvas_section_id']);
        $this->assertEquals(1, collect($data['canvas_sections'])->firstWhere('id', '71')['students']);
        //Tuesday lab, and the CHEM section with a student in it
        $this->assertEquals(2, $data['unmatched']);
    }

    #[Test]
    public function students_are_moved_to_the_section_matched_with_their_canvas_section()
    {
        //before matching: nobody moves
        $this->sync();
        $this->assertEquals($this->section->id, $this->sectionOf($this->student_2));

        $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/sections",
                ['pairs' => [$this->section->id => '70', $this->lab->id => '71'], 'unpaired_canvas_section_ids' => []])
            ->assertJson(['type' => 'success']);
        $this->sync();
        $this->assertEquals($this->lab->id, $this->sectionOf($this->student_2));
        $this->assertEquals($this->section->id, $this->sectionOf($this->student_1));
        //matched, the lab takes its Canvas section's name
        $this->assertEquals('CHEM 101-02 Fall 2026', $this->lab->fresh()->name);
        $this->assertEquals(1, DB::table('canvas_roster_changes')->where('kind', 'moved')->where('to_section', 'CHEM 101-02 Fall 2026')->count());

        //shown under Recent changes, and nothing left to match
        $changes = $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/changes")
            ->json('changes');
        $this->assertEquals('roster_moved', $changes[0]['direction']);
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['sections_unmatched' => 0]);

        //stable
        $this->sync();
        $this->assertEquals(1, DB::table('canvas_roster_changes')->where('kind', 'moved')->count());
    }

    #[Test]
    public function a_canvas_section_can_be_matched_with_only_one_adapt_section()
    {
        $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/sections",
                ['pairs' => [$this->section->id => '71', $this->lab->id => '71']])
            ->assertJson(['type' => 'error']);
    }

    #[Test]
    public function sections_left_unmatched_are_not_paired_automatically_or_asked_about_again()
    {
        $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/sections",
                ['pairs' => [$this->section->id => null, $this->lab->id => null], 'unpaired_canvas_section_ids' => ['70', '71']])
            ->assertJson(['type' => 'success']);
        $this->sync();
        $this->assertNull(DB::table('sections')->where('id', $this->section->id)->value('lms_section_id'));
        $this->assertEquals(0, (new CanvasRosterSync())->sectionMatching($this->course->fresh())['unmatched']);
    }

    #[Test]
    public function concluded_and_deactivated_students_are_left_alone_and_removed_ones_wait_for_the_instructor()
    {
        $this->roster['900'] = $this->canvasStudent(900, 70, 'completed');
        $this->roster['901'] = $this->canvasStudent(901, 71, 'inactive');
        $this->useRoster();
        $this->sync();
        $this->assertEquals(0, DB::table('canvas_roster_pending')->count());

        unset($this->roster['901']);
        $this->useRoster();
        $this->sync();
        $this->sync();
        $this->assertEquals(1, DB::table('canvas_roster_pending')->where('user_id', $this->student_2->id)->count());
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['pending_removals' => 1]);
        $removals = $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/pending")
            ->json('removals');
        $this->assertEquals($this->student_2->id, $removals[0]['user_id']);
        //nothing changed in ADAPT
        $this->assertEquals(1, DB::table('enrollments')->where('user_id', $this->student_2->id)->count());

        //back in the Canvas course: no longer waiting
        $this->roster['901'] = $this->canvasStudent(901, 71);
        $this->useRoster();
        $this->sync();
        $this->assertEquals(0, DB::table('canvas_roster_pending')->count());
    }

    #[Test]
    public function an_empty_roster_never_flags_everyone()
    {
        $this->roster = [];
        $this->useRoster();
        $this->sync();
        $this->assertEquals(0, DB::table('canvas_roster_pending')->count());
    }

    #[Test]
    public function keeping_a_removed_student_is_remembered()
    {
        unset($this->roster['901']);
        $this->useRoster();
        $this->sync();
        $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/removed", ['user_id' => $this->student_2->id, 'decision' => 'keep'])
            ->assertJson(['type' => 'success']);
        $this->sync();
        $this->assertEquals(0, DB::table('canvas_roster_pending')->count());
        $this->assertEquals(1, DB::table('enrollments')->where('user_id', $this->student_2->id)->count());
    }

    #[Test]
    public function unenrolling_a_removed_student_takes_them_out_of_the_adapt_course()
    {
        unset($this->roster['901']);
        $this->useRoster();
        $this->sync();
        $this->actingAs(factory(User::class)->create(['role' => 2]))
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/removed", ['user_id' => $this->student_2->id, 'decision' => 'unenroll'])
            ->assertJson(['type' => 'error']);
        $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/removed", ['user_id' => $this->student_2->id, 'decision' => 'unenroll'])
            ->assertJson(['type' => 'success']);
        $this->assertEquals(0, DB::table('enrollments')->where('course_id', $this->course->id)->where('user_id', $this->student_2->id)->count());
        $this->assertEquals(0, DB::table('assign_to_users')->where('user_id', $this->student_2->id)->count());
        $this->assertEquals(1, DB::table('canvas_roster_changes')->where('kind', 'unenrolled')->count());
    }

    #[Test]
    public function a_new_student_is_placed_in_their_canvas_section_at_launch()
    {
        DB::table('sections')->where('id', $this->section->id)->update(['lms_section_id' => '70']);
        DB::table('sections')->where('id', $this->lab->id)->update(['lms_section_id' => '71']);
        $this->canvas_responses['GET /api/v1/courses/100/users/lti_1_3_id%3Asub-3'] = $this->canvasStudent(903, 71);
        $this->canvas_responses['GET /api/v1/courses/100/users/904'] = $this->canvasStudent(904, 99);

        $this->assertEquals($this->lab->id, CanvasRosterSync::launchSection($this->course->fresh(), 'lti_1_3_id:sub-3')->id);
        //a Canvas section with no ADAPT section: the course's first section, as without the sync
        $this->assertNull(CanvasRosterSync::launchSection($this->course->fresh(), '904'));
        $this->course->update(['lms_sync_enabled' => 0]);
        $this->assertNull(CanvasRosterSync::launchSection($this->course->fresh(), 'lti_1_3_id:sub-3'));
    }

    #[Test]
    public function moving_a_student_on_the_students_page_still_works()
    {
        $this->actingAs($this->instructor)
            ->patchJson("/api/enrollments/{$this->course->id}/{$this->student_1->id}", ['section_id' => $this->lab->id])
            ->assertJson(['type' => 'success']);
        $this->assertEquals($this->lab->id, $this->sectionOf($this->student_1));
    }

    #[Test]
    public function a_student_in_a_section_matched_to_canvas_is_moved_in_canvas_not_on_the_students_page()
    {
        DB::table('sections')->where('id', $this->section->id)->update(['lms_section_id' => '70']);
        $response = $this->actingAs($this->instructor)
            ->patchJson("/api/enrollments/{$this->course->id}/{$this->student_1->id}", ['section_id' => $this->lab->id])
            ->assertJson(['type' => 'error']);
        $this->assertStringContainsString('in Canvas', $response->json('message'));
        $this->assertEquals($this->section->id, $this->sectionOf($this->student_1));

        $this->actingAs($this->instructor)
            ->getJson("/api/enrollments/{$this->course->id}/details")
            ->assertJson(['canvas_roster' => ['sync_on' => true, 'matched_section_ids' => [$this->section->id]]]);
    }

    #[Test]
    public function with_the_sync_off_students_can_be_moved_between_matched_sections()
    {
        DB::table('sections')->where('id', $this->section->id)->update(['lms_section_id' => '70']);
        $this->course->update(['lms_sync_enabled' => 0]);
        $this->actingAs($this->instructor)
            ->patchJson("/api/enrollments/{$this->course->id}/{$this->student_1->id}", ['section_id' => $this->lab->id])
            ->assertJson(['type' => 'success']);
    }

    #[Test]
    public function a_student_still_in_the_canvas_course_is_not_unenrolled_on_the_students_page()
    {
        $this->canvas_responses['GET /api/v1/courses/100/users/900'] = $this->canvasStudent(900, 70);
        $name = "{$this->student_1->first_name} {$this->student_1->last_name}";
        $response = $this->actingAs($this->instructor)
            ->deleteJson("/api/enrollments/{$this->section->id}/{$this->student_1->id}", ['confirmation' => $name])
            ->assertJson(['type' => 'error']);
        $this->assertStringContainsString('still in the Canvas course', $response->json('message'));
        $this->assertEquals(1, DB::table('enrollments')->where('course_id', $this->course->id)->where('user_id', $this->student_1->id)->count());
    }

    #[Test]
    public function a_student_no_longer_in_the_canvas_course_can_be_unenrolled_on_the_students_page()
    {
        //no fake for /users/901: Canvas answers 404, as for someone not in the course
        $name = "{$this->student_2->first_name} {$this->student_2->last_name}";
        $this->actingAs($this->instructor)
            ->deleteJson("/api/enrollments/{$this->section->id}/{$this->student_2->id}", ['confirmation' => $name])
            ->assertJson(['type' => 'success']);
        $this->assertEquals(0, DB::table('enrollments')->where('course_id', $this->course->id)->where('user_id', $this->student_2->id)->count());
    }

    #[Test]
    public function a_student_whose_canvas_enrollment_has_ended_can_be_unenrolled_on_the_students_page()
    {
        $this->canvas_responses['GET /api/v1/courses/100/users/900'] = $this->canvasStudent(900, 70, 'completed');
        $name = "{$this->student_1->first_name} {$this->student_1->last_name}";
        $this->actingAs($this->instructor)
            ->deleteJson("/api/enrollments/{$this->section->id}/{$this->student_1->id}", ['confirmation' => $name])
            ->assertJson(['type' => 'success']);
    }

    #[Test]
    public function if_canvas_can_not_be_checked_the_student_is_not_unenrolled()
    {
        $this->canvas_error = [502, '<html>Bad Gateway</html>'];
        $name = "{$this->student_1->first_name} {$this->student_1->last_name}";
        $response = $this->actingAs($this->instructor)
            ->deleteJson("/api/enrollments/{$this->section->id}/{$this->student_1->id}", ['confirmation' => $name])
            ->assertJson(['type' => 'error']);
        $this->assertStringContainsString("couldn't check", $response->json('message'));
    }

    #[Test]
    public function a_canvas_section_with_no_adapt_section_can_be_added_to_adapt_when_matching()
    {
        $this->actingAs($this->instructor)
            ->postJson("/api/canvas-sync/courses/{$this->course->id}/sections",
                ['pairs' => [$this->section->id => '70', $this->lab->id => ''],
                    'unpaired_canvas_section_ids' => [],
                    'add_in_adapt_canvas_section_ids' => ['71']])
            ->assertJson(['type' => 'success']);
        $new_section = DB::table('sections')->where('course_id', $this->course->id)->where('lms_section_id', '71')->first();
        $this->assertNotNull($new_section);
        $this->assertEquals('CHEM 101-02 Fall 2026', $new_section->name);
        //like any ADAPT section: it has its own test student
        $this->assertEquals(1, DB::table('enrollments')
            ->join('users', 'users.id', '=', 'enrollments.user_id')
            ->where('enrollments.section_id', $new_section->id)
            ->where('users.fake_student', 1)
            ->count());
        //and the Canvas section's students are placed in it at the next sync
        $this->sync();
        $this->assertEquals($new_section->id, $this->sectionOf($this->student_2));
    }

    #[Test]
    public function the_trash_icon_is_only_offered_for_students_adapt_knows_are_not_in_canvas()
    {
        //both students are matched to Canvas users: removed in Canvas first
        $response = $this->actingAs($this->instructor)->getJson("/api/enrollments/{$this->course->id}/details");
        $this->assertEquals([], $response->json('canvas_roster.unenrollable_user_ids'));

        //the sync found student 2 removed from the Canvas course
        DB::table('canvas_roster_pending')->insert(['course_id' => $this->course->id, 'user_id' => $this->student_2->id,
            'canvas_user_id' => '901', 'created_at' => now(), 'updated_at' => now()]);
        $response = $this->actingAs($this->instructor)->getJson("/api/enrollments/{$this->course->id}/details");
        $this->assertEquals([$this->student_2->id], $response->json('canvas_roster.unenrollable_user_ids'));
    }

    #[Test]
    public function the_students_page_lists_canvas_students_who_have_not_opened_adapt()
    {
        $this->roster['905'] = ['id' => 905, 'name' => 'Zoe New', 'sortable_name' => 'New, Zoe', 'email' => 'zoe@school.edu',
            'enrollments' => [['type' => 'StudentEnrollment', 'enrollment_state' => 'active', 'course_section_id' => 71]]];
        $this->roster['907'] = ['id' => 907, 'name' => 'Old Gone', 'email' => 'old@school.edu',
            'enrollments' => [['type' => 'StudentEnrollment', 'enrollment_state' => 'completed', 'course_section_id' => 70]]];
        $this->useRoster();
        $students = $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/not-started")
            ->assertJson(['type' => 'success'])
            ->json('students');
        $this->assertEquals(['Zoe New'], array_column($students, 'name'));
        $this->assertEquals('CHEM 101-02 Fall 2026', $students[0]['sections']);

        //only the course's instructor
        $this->actingAs(factory(User::class)->create(['role' => 2]))
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/not-started")
            ->assertJson(['type' => 'error']);
    }

    #[Test]
    public function a_student_matched_before_but_no_longer_enrolled_has_not_started()
    {
        //e.g. their ADAPT section was deleted: still matched to their Canvas user, but not in the course
        DB::table('enrollments')->where('course_id', $this->course->id)->where('user_id', $this->student_2->id)->delete();
        $students = $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/not-started")
            ->assertJson(['type' => 'success'])
            ->json('students');
        $this->assertContains('CHEM 101-02 Fall 2026', array_column($students, 'sections'));
        $this->assertCount(1, $students);
    }

    #[Test]
    public function the_not_started_list_is_not_offered_when_adapt_cannot_read_the_canvas_roster()
    {
        DB::table('lti_registrations')->update(['canvas_sync_ready' => 0]);
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/not-started")
            ->assertJson(['type' => 'unavailable']);
    }

    #[Test]
    public function without_enrollments_from_canvas_nobody_is_moved_or_flagged()
    {
        //"Allow Include Parameters" is off on the key: Canvas drops include[]=enrollments
        DB::table('sections')->where('id', $this->lab->id)->update(['lms_section_id' => '71']);
        $this->canvas_responses['GET /api/v1/courses/100/users'] = [['id' => 900], ['id' => 901]];
        (new CanvasRosterSync())->syncRoster($this->course->fresh(), new \App\Services\Canvas\CanvasCourseContext($this->course->fresh()));
        $this->assertEquals($this->section->id, $this->sectionOf($this->student_2));
        $this->assertEquals(0, DB::table('canvas_roster_pending')->count());
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/not-started")
            ->assertJson(['type' => 'error']);
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/sections")
            ->assertJson(['type' => 'error']);
    }

    #[Test]
    public function a_matched_section_takes_its_canvas_name_and_follows_renames_in_canvas()
    {
        DB::table('sections')->where('id', $this->lab->id)->update(['lms_section_id' => '71']);
        $this->sync();
        $this->assertEquals('CHEM 101-02 Fall 2026', $this->lab->fresh()->name);
        $this->assertEquals(1, DB::table('canvas_roster_changes')->where('kind', 'renamed')
            ->where('from_section', 'Tuesday lab')->where('to_section', 'CHEM 101-02 Fall 2026')->count());

        //renamed in Canvas: picked up when the Sections page checks Canvas
        $this->canvas_responses['GET /api/v1/courses/100/sections'] = [['id' => 70, 'name' => 'Section A'], ['id' => 71, 'name' => 'Lab 2']];
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/sections")
            ->assertJson(['type' => 'success']);
        $this->assertEquals('Lab 2', $this->lab->fresh()->name);

        //shown under Recent changes
        $changes = collect($this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/changes")
            ->json('changes'));
        $this->assertTrue($changes->contains(function ($change) {
            return $change['direction'] === 'roster_renamed' && $change['from'] === 'CHEM 101-02 Fall 2026' && $change['to'] === 'Lab 2';
        }));

        //unmatched sections keep their own names
        $extra = factory(Section::class)->create(['course_id' => $this->course->id, 'name' => 'Extended time']);
        $this->sync();
        $this->assertEquals('Extended time', $extra->fresh()->name);
    }

    #[Test]
    public function markup_in_a_canvas_section_name_is_removed()
    {
        DB::table('sections')->where('id', $this->lab->id)->update(['lms_section_id' => '71']);
        $this->canvas_responses['GET /api/v1/courses/100/sections'] = [['id' => 70, 'name' => 'Section A'],
            ['id' => 71, 'name' => '<img src=x onerror=alert(1)>Lab <b>2</b>']];
        $this->sync();
        $this->assertEquals('Lab 2', $this->lab->fresh()->name);
    }

    #[Test]
    public function plain_names_keep_their_characters()
    {
        $this->assertEquals('Café & Co: a < b', \App\Services\Canvas\CanvasCourseContext::plainName("  Café &amp; Co:   a < b "));
    }

    #[Test]
    public function two_sections_that_already_have_the_same_canvas_name_are_numbered()
    {
        //both Canvas sections were renamed to the same name, and both ADAPT sections already had it
        DB::table('sections')->where('id', $this->lab->id)->update(['lms_section_id' => '71', 'name' => 'Section A']);
        DB::table('sections')->where('id', $this->section->id)->update(['name' => 'Section A']);
        $this->canvas_responses['GET /api/v1/courses/100/sections'] = [['id' => 70, 'name' => 'Section A'], ['id' => 71, 'name' => 'Section A']];
        $this->sync();
        $older = $this->section->id < $this->lab->id ? $this->section : $this->lab;
        $newer = $this->section->id < $this->lab->id ? $this->lab : $this->section;
        $this->assertEquals('Section A', $older->fresh()->name);
        $this->assertEquals('Section A (2)', $newer->fresh()->name);
        //and it stays that way
        $this->sync();
        $this->assertEquals('Section A', $older->fresh()->name);
        $this->assertEquals('Section A (2)', $newer->fresh()->name);
    }

    #[Test]
    public function a_canvas_name_another_adapt_section_has_gets_a_number()
    {
        DB::table('sections')->where('id', $this->lab->id)->update(['lms_section_id' => '71']);
        $this->canvas_responses['GET /api/v1/courses/100/sections'] = [['id' => 70, 'name' => 'Section A'], ['id' => 71, 'name' => 'Section A']];
        $this->sync();
        $this->assertEquals('Section A', $this->section->fresh()->name);
        $this->assertEquals('Section A (2)', $this->lab->fresh()->name);
    }

    #[Test]
    public function names_are_left_alone_with_the_sync_off()
    {
        DB::table('sections')->where('id', $this->lab->id)->update(['lms_section_id' => '71']);
        $this->course->update(['lms_sync_enabled' => 0]);
        (new CanvasRosterSync())->sectionMatching($this->course->fresh());
        $this->assertEquals('Tuesday lab', $this->lab->fresh()->name);
    }
}
