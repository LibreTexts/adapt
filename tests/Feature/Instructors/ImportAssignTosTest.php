<?php

namespace Tests\Feature\Instructors;

use App\Assignment;
use App\AssignToGroup;
use App\AssignToTiming;
use App\Course;
use App\Enrollment;
use App\Section;
use App\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ImportAssignTosTest extends TestCase
{
    private $user;
    private $course;
    private $section;
    private $student;
    private $assignment;

    public function setUp(): void
    {
        parent::setUp();
        $this->user = factory(User::class)->create(['time_zone' => 'America/Los_Angeles']);
        $this->course = factory(Course::class)->create(['user_id' => $this->user->id]);
        $this->section = factory(Section::class)->create(['course_id' => $this->course->id]);
        $this->student = factory(User::class)->create(['role' => 3]);
        factory(Enrollment::class)->create(['user_id' => $this->student->id,
            'section_id' => $this->section->id,
            'course_id' => $this->course->id]);
        $this->assignment = factory(Assignment::class)->create(['course_id' => $this->course->id]);
        //Tuesday, March 9, 9:00 AM and Friday, March 12, 1:10 PM in Los Angeles: before daylight saving starts on March 14
        $this->addAssignTo('section', $this->section->id, '2027-03-09 17:00:00', '2027-03-12 21:10:00', '1 hour');
        $this->addAssignTo('user', $this->student->id, '2027-03-10 17:00:00', '2027-03-13 07:59:00', null, '2027-03-13 20:00:00');
    }

    private function addAssignTo(string $group, int $group_id, string $available_from, string $due, ?string $time_limit = null, ?string $final_submission_deadline = null)
    {
        $assignToTiming = new AssignToTiming();
        $assignToTiming->assignment_id = $this->assignment->id;
        $assignToTiming->available_from = $available_from;
        $assignToTiming->due = $due;
        $assignToTiming->final_submission_deadline = $final_submission_deadline;
        $assignToTiming->time_limit = $time_limit;
        $assignToTiming->save();
        $assignToGroup = new AssignToGroup();
        $assignToGroup->assign_to_timing_id = $assignToTiming->id;
        $assignToGroup->group = $group;
        $assignToGroup->group_id = $group_id;
        $assignToGroup->save();
    }

    private function import(array $params = [], ?User $user = null)
    {
        return $this->actingAs($user ?: $this->user)
            ->getJson("/api/assign-tos/course/{$this->course->id}/import?" . http_build_query($params + ['assignment_id' => $this->assignment->id, 'shifting_method' => 'none']));
    }

    private function dates(array $assign_to): array
    {
        return ["{$assign_to['available_from_date']} {$assign_to['available_from_time']}", "{$assign_to['due_date']} {$assign_to['due_time']}"];
    }

    #[Test]
    public function assign_tos_can_be_imported_without_shifting()
    {
        $before = DB::table('assign_to_timings')->orderBy('id')->get()->toArray();
        $assign_tos = $this->import(['shifting_method' => 'none'])->assertJson(['type' => 'success'])->json('assign_tos');
        $this->assertCount(2, $assign_tos);
        $this->assertEquals(['2027-03-09 9:00 AM', '2027-03-12 1:10 PM'], $this->dates($assign_tos[0]));
        $this->assertEquals(['section_id' => $this->section->id], $assign_tos[0]['groups'][0]['value']);
        $this->assertEquals('1 hour', $assign_tos[0]['time_limit']);
        $this->assertNull($assign_tos[0]['final_submission_deadline_date']);
        $this->assertEquals(['user_id' => $this->student->id], $assign_tos[1]['groups'][0]['value']);
        $this->assertEquals('2027-03-13', $assign_tos[1]['final_submission_deadline_date']);
        $this->assertEquals('12:00 PM', $assign_tos[1]['final_submission_deadline_time']);
        $this->assertEquals($before, DB::table('assign_to_timings')->orderBy('id')->get()->toArray());
    }

    #[Test]
    public function shifting_by_a_period_keeps_the_time_of_day_when_daylight_saving_changes()
    {
        $assign_tos = $this->import(['shifting_method' => 'period of time', 'shift_by' => '7 days'])->json('assign_tos');
        $this->assertEquals(['2027-03-16 9:00 AM', '2027-03-19 1:10 PM'], $this->dates($assign_tos[0]));
        $assign_tos = $this->import(['shifting_method' => 'period of time', 'shift_by' => '-1 week'])->json('assign_tos');
        $this->assertEquals(['2027-03-02 9:00 AM', '2027-03-05 1:10 PM'], $this->dates($assign_tos[0]));
    }

    #[Test]
    public function a_new_first_open_date_shifts_everything_by_the_same_amount()
    {
        $assign_tos = $this->import(['shifting_method' => 'first open date', 'open_date' => '2027-03-16', 'open_time' => '10:00 AM'])->json('assign_tos');
        $this->assertEquals(['2027-03-16 10:00 AM', '2027-03-19 2:10 PM'], $this->dates($assign_tos[0]));
        $this->assertEquals('2027-03-17 10:00 AM', $this->dates($assign_tos[1])[0]);
    }

    #[Test]
    public function the_shift_must_be_valid()
    {
        foreach (['', 'ooga', '0 days'] as $shift_by) {
            $this->import(['shifting_method' => 'period of time', 'shift_by' => $shift_by])
                ->assertJsonValidationErrors(['shift_by' => 'Shift by should be a valid period of time such as 7 days or -1 week.']);
        }
        $this->import(['shifting_method' => 'first open date', 'open_date' => '', 'open_time' => 'h:mm A'])
            ->assertJsonValidationErrors(['open_date' => 'Please choose the first open date.',
                'open_time' => 'The first open time should be a valid time such as 9:00 AM.']);
        //what isn't being used can't block the import
        $this->import(['shifting_method' => 'none', 'shift_by' => 'ooga', 'open_time' => 'ooga'])
            ->assertJson(['type' => 'success']);
    }

    #[Test]
    public function all_of_the_errors_are_returned_at_once()
    {
        $this->import(['assignment_id' => '', 'shifting_method' => 'period of time', 'shift_by' => 'sdfsdf'])
            ->assertJsonValidationErrors(['assignment_id' => 'Please choose an assignment to import from.', 'shift_by']);
    }

    #[Test]
    public function the_assignment_must_be_in_the_course()
    {
        $other_course = factory(Course::class)->create(['user_id' => $this->user->id]);
        $other = factory(Assignment::class)->create(['course_id' => $other_course->id]);
        $this->import(['assignment_id' => $other->id])
            ->assertJsonValidationErrors(['assignment_id' => 'That assignment is not in this course.']);
    }

    #[Test]
    public function students_who_left_the_course_are_not_imported()
    {
        DB::table('enrollments')->where('user_id', $this->student->id)->delete();
        $response = $this->import()->assertJson(['type' => 'success'])->json();
        $this->assertCount(1, $response['assign_tos']);
        $this->assertEquals(["{$this->student->first_name} {$this->student->last_name}"], $response['groups_not_imported']);
    }

    #[Test]
    public function only_the_courses_own_non_clicker_assignments_with_assign_tos_are_listed()
    {
        $clicker = factory(Assignment::class)->create(['course_id' => $this->course->id, 'assessment_type' => 'clicker', 'order' => 2]);
        $other_course = factory(Course::class)->create(['user_id' => $this->user->id]);
        $other = factory(Assignment::class)->create(['course_id' => $other_course->id]);
        foreach ([$clicker, $other] as $assignment) {
            DB::table('assign_to_timings')->insert(['assignment_id' => $assignment->id, 'available_from' => '2027-03-09 17:00:00', 'due' => '2027-03-12 17:00:00']);
        }
        $assignments = $this->actingAs($this->user)
            ->getJson("/api/assign-tos/course/{$this->course->id}/assignments")
            ->assertJson(['type' => 'success'])
            ->json('assignments');
        $this->assertEquals([['id' => $this->assignment->id, 'name' => $this->assignment->name, 'first_open_date' => '2027-03-09 09:00:00']], $assignments);
    }

    #[Test]
    public function non_owners_cannot_import_assign_tos()
    {
        $message = 'You are not allowed to get the dates since you do not own this course.';
        foreach ([factory(User::class)->create(), $this->student] as $user) {
            $this->import([], $user)->assertJson(['type' => 'error', 'message' => $message]);
            $this->actingAs($user)
                ->getJson("/api/assign-tos/course/{$this->course->id}/assignments")
                ->assertJson(['type' => 'error', 'message' => $message]);
        }
    }
}
