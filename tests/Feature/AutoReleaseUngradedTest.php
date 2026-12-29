<?php

namespace Tests\Feature;

use App\Assignment;
use App\AssignToTiming;
use App\AutoRelease;
use App\Course;
use App\Enrollment;
use App\Mail\AutoReleaseStalled;
use App\Question;
use App\Section;
use App\SubmissionFile;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AutoReleaseUngradedTest extends TestCase
{
    private $user;
    private $course;
    private $section;
    private $student;

    public function setup(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        Storage::fake('s3'); //the submission file factory writes to both
        $this->user = factory(User::class)->create();
        $this->course = factory(Course::class)->create(['user_id' => $this->user->id]);
        $this->section = factory(Section::class)->create(['course_id' => $this->course->id]);
        $this->student = $this->_enrolledStudent();
    }

    #[Test]
    public function scores_and_statistics_are_held_and_the_instructor_is_emailed_once_if_submissions_need_grading()
    {
        $assignment = $this->_pastDueAssignment();
        $this->_submission($assignment);

        $this->artisan('process:autoRelease');
        $this->_assertReleased($assignment, 0, 1, 0); //solutions don't depend on the grading
        Mail::assertSent(AutoReleaseStalled::class, 1);
        Mail::assertSent(AutoReleaseStalled::class, function ($mail) use ($assignment) {
            $html = $mail->render();
            return $mail->hasTo($this->user->email)
                && $mail->hasFrom('adapt@noreply.libretexts.org')
                && $mail->hasReplyTo('adapt@noreply.libretexts.org')
                && strpos($html, 'https://commons.libretexts.org/support/contact') !== false
                && $mail->assignments[0]['num_to_grade'] === 1
                && $mail->assignments[0]['items'] === 'Scores and Statistics'
                && strpos($html, "/assignments/$assignment->id/grading") !== false
                && strpos($html, "/instructors/courses/{$this->course->id}/assignments") !== false;
        });

        $this->artisan('process:autoRelease');
        Mail::assertSent(AutoReleaseStalled::class, 1);
    }

    #[Test]
    public function held_items_stay_held_after_grading_until_they_are_manually_released()
    {
        $assignment = $this->_pastDueAssignment();
        $submission = $this->_submission($assignment);
        $this->artisan('process:autoRelease');
        $this->_grade($submission);

        $this->artisan('process:autoRelease');
        $this->_assertReleased($assignment, 0, 1, 0);

        $this->actingAs($this->user)
            ->patchJson("/api/assignments/$assignment->id/show-scores", ['deactivate_auto_release' => 0])
            ->assertJson(['type' => 'success']);
        $this->_assertReleased($assignment, 1, 1, 0);
    }

    #[Test]
    public function graded_assignments_are_released_as_usual()
    {
        $assignment = $this->_pastDueAssignment();
        $this->_grade($this->_submission($assignment));
        $this->artisan('process:autoRelease');
        $this->_assertReleased($assignment, 1, 1, 1);
        Mail::assertNothingSent();
    }

    #[Test]
    public function submissions_which_do_not_need_grading_do_not_hold_the_release()
    {
        $assignment = $this->_pastDueAssignment();
        //student view and formative students, students no longer in the course, and questions without an upload
        $this->_submission($assignment, $this->_enrolledStudent(['fake_student' => 1]));
        $this->_submission($assignment, $this->_enrolledStudent(['formative_student' => 1]));
        $this->_submission($assignment, factory(User::class)->create(['role' => 3]));
        $this->_submission($assignment, $this->student, ['type' => 'no upload']);
        $this->artisan('process:autoRelease');
        $this->_assertReleased($assignment, 1, 1, 1);
        Mail::assertNothingSent();
    }

    #[Test]
    public function one_email_is_sent_per_course()
    {
        foreach (['First', 'Second'] as $key => $name) {
            $this->_submission($this->_pastDueAssignment(['name' => $name, 'order' => $key + 1]));
        }
        $this->artisan('process:autoRelease');
        Mail::assertSent(AutoReleaseStalled::class, 1);
        Mail::assertSent(AutoReleaseStalled::class, function ($mail) {
            return array_column($mail->assignments, 'name') === ['First', 'Second'];
        });
    }

    #[Test]
    public function moving_the_due_date_or_turning_auto_off_and_on_gives_a_fresh_start()
    {
        $assignment = $this->_pastDueAssignment();
        $submission = $this->_submission($assignment);
        $this->artisan('process:autoRelease');

        AssignToTiming::where('assignment_id', $assignment->id)->update(['due' => Carbon::now()->addDay()]);
        $this->artisan('process:autoRelease');
        $this->assertDatabaseHas('auto_releases', ['type_id' => $assignment->id,
            'show_scores_stalled_at' => null,
            'students_can_view_assignment_statistics_stalled_at' => null]);

        AssignToTiming::where('assignment_id', $assignment->id)->update(['due' => Carbon::now()->subDay()]);
        $this->artisan('process:autoRelease');
        Mail::assertSent(AutoReleaseStalled::class, 2);

        $this->_grade($submission);
        for ($i = 0; $i < 2; $i++) {
            $this->actingAs($this->user)
                ->patchJson("/api/auto-release/activated/$assignment->id", ['property' => 'show_scores']);
        }
        $this->artisan('process:autoRelease');
        $this->_assertReleased($assignment, 1, 1, 0);
    }

    #[Test]
    public function only_a_new_timing_clears_the_hold_when_the_properties_are_saved()
    {
        $assignment = $this->_pastDueAssignment();
        $this->_submission($assignment);
        $this->artisan('process:autoRelease');
        $data = ['late_policy' => 'not accepted',
            'auto_release_shown' => null,
            'auto_release_show_scores' => '1 hour',
            'auto_release_show_scores_after' => 'due date',
            'auto_release_solutions_released' => '1 hour',
            'auto_release_solutions_released_after' => 'due date',
            'auto_release_students_can_view_assignment_statistics' => '2 hours',
            'auto_release_students_can_view_assignment_statistics_after' => 'due date'];
        (new AutoRelease())->handleUpdateOrCreate($data, 'assignment', $assignment->id, 'delayed');
        $auto_release = AutoRelease::where('type_id', $assignment->id)->first();
        $this->assertNotNull($auto_release->show_scores_stalled_at);
        $this->assertNull($auto_release->students_can_view_assignment_statistics_stalled_at);
    }

    #[Test]
    public function the_assignments_page_gets_the_number_to_grade_and_what_is_on_hold()
    {
        $assignment = $this->_pastDueAssignment();
        $this->_submission($assignment);
        foreach ([false, true] as $stalled) {
            $response = $this->actingAs($this->user)
                ->getJson("/api/assignments/courses/{$this->course->id}")
                ->assertJson(['type' => 'success'])
                ->json('assignments.0');
            $this->assertEquals(1, $response['num_to_grade']);
            $this->assertSame($stalled, $response['auto_release_stalled_show_scores']);
            $this->assertSame($stalled, $response['auto_release_stalled_students_can_view_assignment_statistics']);
            $this->artisan('process:autoRelease');
        }
    }

    #[Test]
    public function the_grader_knows_which_questions_need_grading()
    {
        $assignment = $this->_pastDueAssignment();
        $graded = $this->_submission($assignment);
        $this->_grade($graded);
        $ungraded = $this->_submission($assignment);
        foreach ([$graded, $ungraded] as $key => $submission) {
            DB::table('assignment_question')->insert(['assignment_id' => $assignment->id,
                'question_id' => $submission->question_id,
                'points' => 10,
                'order' => $key + 1,
                'open_ended_submission_type' => 'file']);
        }
        $url = "/api/assignments/$assignment->id/get-info-for-grading";
        $questions = $this->actingAs($this->user)->getJson($url)->assertJson(['type' => 'success'])->json('questions');
        $this->assertSame([false, true], array_column($questions, 'needs_grading'));

        //a grader only gets their own sections' students
        $grader = factory(User::class)->create(['role' => 4]);
        $other_section = factory(Section::class)->create(['course_id' => $this->course->id]);
        DB::table('graders')->insert(['user_id' => $grader->id, 'section_id' => $other_section->id]);
        $questions = $this->actingAs($grader)->getJson($url)->assertJson(['type' => 'success'])->json('questions');
        $this->assertSame([false, false], array_column($questions, 'needs_grading'));
    }

    #[Test]
    public function the_global_update_warnings_separate_what_is_released_from_what_is_held()
    {
        $ungraded = $this->_pastDueAssignment(['name' => 'Ungraded', 'order' => 1]);
        $this->_submission($ungraded);
        $graded = $this->_pastDueAssignment(['name' => 'Graded', 'order' => 2]);
        $response = $this->actingAs($this->user)
            ->getJson("/api/auto-release/global-update/course/{$this->course->id}/immediate-releases?update_item=-1")
            ->assertJson(['type' => 'success'])
            ->json();
        $this->assertEquals([
            ['id' => $ungraded->id, 'name' => 'Ungraded', 'keys' => ['solutions_released'], 'items' => ['Solutions']],
            ['id' => $graded->id, 'name' => 'Graded', 'keys' => ['show_scores', 'solutions_released', 'students_can_view_assignment_statistics'], 'items' => ['Scores', 'Solutions', 'Statistics']]
        ], $response['immediate_releases']);
        $this->assertEquals([
            ['id' => $ungraded->id, 'name' => 'Ungraded', 'keys' => ['show_scores', 'students_can_view_assignment_statistics'], 'items' => ['Scores', 'Statistics'], 'num_to_grade' => 1]
        ], $response['held_releases']);
        $this->assertEquals([['id' => $ungraded->id, 'name' => 'Ungraded', 'num_to_grade' => 1]], $response['ungraded_assignments']);
    }

    private function _pastDueAssignment(array $data = []): Assignment
    {
        $assignment = factory(Assignment::class)->create($data + ['course_id' => $this->course->id,
                'assessment_type' => 'delayed',
                'shown' => 1,
                'show_scores' => 0,
                'solutions_released' => 0,
                'students_can_view_assignment_statistics' => 0]);
        $auto_release = ['type' => 'assignment', 'type_id' => $assignment->id];
        foreach (['show_scores', 'solutions_released', 'students_can_view_assignment_statistics'] as $key) {
            $auto_release[$key] = '1 hour';
            $auto_release["{$key}_after"] = 'due date';
            $auto_release["{$key}_activated"] = 1;
        }
        AutoRelease::create($auto_release);
        $assignToTiming = new AssignToTiming();
        $assignToTiming->assignment_id = $assignment->id;
        $assignToTiming->available_from = Carbon::now()->subDays(3);
        $assignToTiming->due = Carbon::now()->subDays(2);
        $assignToTiming->save();
        DB::table('assign_to_groups')->insert(['assign_to_timing_id' => $assignToTiming->id,
            'group' => 'course',
            'group_id' => $this->course->id]);
        return $assignment;
    }

    private function _enrolledStudent(array $data = []): User
    {
        $student = factory(User::class)->create($data + ['role' => 3]);
        factory(Enrollment::class)->create(['user_id' => $student->id,
            'section_id' => $this->section->id,
            'course_id' => $this->course->id]);
        return $student;
    }

    private function _submission(Assignment $assignment, ?User $student = null, array $data = []): SubmissionFile
    {
        return factory(SubmissionFile::class)->create($data + ['assignment_id' => $assignment->id,
                'user_id' => ($student ?? $this->student)->id,
                'question_id' => factory(Question::class)->create(['page_id' => rand(1, 100000000)])->id,
                'type' => 'q']);
    }

    private function _grade(SubmissionFile $submission): void
    {
        $submission->update(['score' => 5, 'date_graded' => Carbon::now()]);
    }

    private function _assertReleased(Assignment $assignment, int $scores, int $solutions, int $statistics): void
    {
        $this->assertDatabaseHas('assignments', ['id' => $assignment->id,
            'show_scores' => $scores,
            'solutions_released' => $solutions,
            'students_can_view_assignment_statistics' => $statistics]);
    }
}
