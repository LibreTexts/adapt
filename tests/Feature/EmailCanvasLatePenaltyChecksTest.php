<?php

namespace Tests\Feature;

use App\Assignment;
use App\Console\Commands\LMS\emailCanvasLatePenaltyChecks;
use App\Course;
use App\Enrollment;
use App\Mail\CanvasLatePenaltyCheck;
use App\Question;
use App\Section;
use App\Services\LatePenaltyRecalculator;
use App\Traits\Test as TestHelpers;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * email:canvasLatePenaltyChecks: one email per instructor, listing the assignments whose due dates came from Canvas
 * and whose late penalties would change, sent once per change.
 *
 * Same late scenario as LatePenaltyRecalculationControllerTest: 10% per 1 day, a 10-point question, submitted
 * Jan 10, 2026 at 1:00pm UTC against a due date of Jan 9 at 12:00pm (20% late, so 5 is stored as 4).
 */
class EmailCanvasLatePenaltyChecksTest extends TestCase
{
    use TestHelpers;

    private $instructor;
    private $student_user;
    private $course;

    public function setup(): void
    {
        parent::setUp();
        LatePenaltyRecalculator::$askInstructorsAfterDueDateChanges = true;
        Mail::fake();
        $this->instructor = factory(User::class)->create(['email' => 'prof@school.edu']);
        $this->student_user = factory(User::class)->create(['role' => 3]);
        $this->course = factory(Course::class)->create(['user_id' => $this->instructor->id, 'name' => 'Physics 101']);
        $section = factory(Section::class)->create(['course_id' => $this->course->id]);
        factory(Enrollment::class)->create(['user_id' => $this->student_user->id,
            'section_id' => $section->id,
            'course_id' => $this->course->id]);
    }

    public function tearDown(): void
    {
        LatePenaltyRecalculator::$askInstructorsAfterDueDateChanges = false;
        parent::tearDown();
    }

    /**
     * An assignment with one late submission (scored with a 20% penalty), flagged by the Canvas sync.
     */
    private function lateAssignment(string $name, string $due): Assignment
    {
        $assignment = factory(Assignment::class)->create([
            'course_id' => $this->course->id,
            'name' => $name,
            'lms_assignment_id' => (string)rand(1000, 9999),
            'late_policy' => 'deduction',
            'late_deduction_percent' => 10,
            'late_deduction_application_period' => '1 day',
            'assessment_type' => 'delayed',
            'scoring_type' => 'p',
        ]);
        $question = factory(Question::class)->create(['page_id' => rand(1, 1000000000), 'technology' => 'webwork']);
        DB::table('assignment_question')->insert(['assignment_id' => $assignment->id,
            'question_id' => $question->id,
            'points' => 10,
            'order' => 1,
            'open_ended_submission_type' => '0']);
        $this->assignUserToAssignment($assignment->id, 'course', $this->course->id, $this->student_user->id);
        DB::table('assign_to_timings')->where('assignment_id', $assignment->id)->update(['due' => Carbon::parse($due, 'UTC')]);

        $submitted_at = Carbon::parse('2026-01-10 13:00:00', 'UTC');
        $response = json_encode(['score' => ['result' => 0.5, 'answers' => ['AnSwEr0001' => ['score' => 0.5]]]]);
        DB::table('submissions')->insert(['user_id' => $this->student_user->id,
            'assignment_id' => $assignment->id,
            'question_id' => $question->id,
            'submission' => $response,
            'score' => 4,
            'submission_count' => 1,
            'answered_correctly_at_least_once' => 0,
            'created_at' => $submitted_at,
            'updated_at' => $submitted_at]);
        DB::table('submission_histories')->insert(['user_id' => $this->student_user->id,
            'assignment_id' => $assignment->id,
            'question_id' => $question->id,
            'submission' => $response,
            'created_at' => $submitted_at,
            'updated_at' => $submitted_at]);
        DB::table('scores')->insert(['user_id' => $this->student_user->id,
            'assignment_id' => $assignment->id,
            'score' => 4,
            'created_at' => now(),
            'updated_at' => now()]);
        DB::table('canvas_assignment_sync_states')->insert(['assignment_id' => $assignment->id,
            'lms_assignment_id' => $assignment->lms_assignment_id,
            'late_penalty_check_at' => now()->subMinutes(10),
            'created_at' => now(),
            'updated_at' => now()]);
        return $assignment;
    }

    #[Test]
    public function one_email_lists_every_affected_assignment_of_the_instructor()
    {
        //the due date moved after the submission, so its 20% penalty would go away
        $hw1 = $this->lateAssignment('HW 1', '2026-01-10 14:00:00');
        $hw2 = $this->lateAssignment('HW 2', '2026-01-10 14:00:00');

        $this->artisan('email:canvasLatePenaltyChecks')->assertExitCode(0);

        Mail::assertSent(CanvasLatePenaltyCheck::class, 1);
        Mail::assertSent(CanvasLatePenaltyCheck::class, function (CanvasLatePenaltyCheck $mail) {
            return $mail->hasTo('prof@school.edu')
                && array_column($mail->assignments, 'assignment_name') === ['HW 1', 'HW 2']
                && $mail->assignments[0]['num_students'] === 1
                && $mail->assignments[0]['course_name'] === 'Physics 101'
                && str_ends_with($mail->assignments[0]['url'], "/instructors/courses/{$this->course->id}/assignments");
        });
        $this->assertEquals(2, DB::table('canvas_assignment_sync_states')->whereNotNull('late_penalty_emailed_at')->count());
        //the question on the assignments page is still waiting for the instructor
        $this->assertEquals(2, DB::table('canvas_assignment_sync_states')->whereNotNull('late_penalty_check_at')->count());
    }

    #[Test]
    public function each_change_is_emailed_only_once()
    {
        $hw1 = $this->lateAssignment('HW 1', '2026-01-10 14:00:00');
        $this->artisan('email:canvasLatePenaltyChecks');
        $this->artisan('email:canvasLatePenaltyChecks');
        Mail::assertSent(CanvasLatePenaltyCheck::class, 1);

        //Canvas changes the dates again
        DB::table('canvas_assignment_sync_states')->where('assignment_id', $hw1->id)->update(['late_penalty_check_at' => now()->addMinute()]);
        $this->artisan('email:canvasLatePenaltyChecks');
        Mail::assertSent(CanvasLatePenaltyCheck::class, 2);
    }

    #[Test]
    public function nothing_is_sent_when_no_scores_would_change_and_the_flag_is_cleared()
    {
        //the same due date the score was calculated with
        $hw1 = $this->lateAssignment('HW 1', '2026-01-09 12:00:00');
        $this->artisan('email:canvasLatePenaltyChecks');
        Mail::assertNothingSent();
        $this->assertNull(DB::table('canvas_assignment_sync_states')->where('assignment_id', $hw1->id)->value('late_penalty_check_at'));
    }

    #[Test]
    public function nothing_is_sent_once_the_instructor_has_been_asked_in_adapt()
    {
        $hw1 = $this->lateAssignment('HW 1', '2026-01-10 14:00:00');
        DB::table('canvas_assignment_sync_states')->update(['late_penalty_check_at' => null]);
        $this->artisan('email:canvasLatePenaltyChecks');
        Mail::assertNothingSent();
    }

    #[Test]
    public function emails_can_be_switched_off()
    {
        $this->lateAssignment('HW 1', '2026-01-10 14:00:00');
        emailCanvasLatePenaltyChecks::$sendEmails = false;
        try {
            $this->artisan('email:canvasLatePenaltyChecks');
        } finally {
            emailCanvasLatePenaltyChecks::$sendEmails = true;
        }
        Mail::assertNothingSent();
    }

    #[Test]
    public function changes_waiting_for_the_instructor_and_points_adapt_kept_are_in_the_same_email_once()
    {
        $assignment = factory(Assignment::class)->create(['course_id' => $this->course->id, 'name' => 'HW 3', 'lms_assignment_id' => '777']);
        DB::table('canvas_sync_pending')->insert(['course_id' => $this->course->id,
            'assignment_id' => $assignment->id,
            'item' => 'base',
            'adapt_value' => json_encode(['unlock_at' => null, 'due_at' => '2026-11-27 07:59']),
            'canvas_value' => json_encode(['unlock_at' => null, 'due_at' => '2026-12-04 07:59']),
            'created_at' => now(),
            'updated_at' => now()]);
        DB::table('canvas_sync_changes')->insert(['course_id' => $this->course->id,
            'assignment_id' => $assignment->id,
            'item' => 'points',
            'direction' => 'refused',
            'from_value' => json_encode(20),
            'to_value' => json_encode(10),
            'note' => 'Students have already submitted, so ADAPT kept its points.',
            'created_at' => now(),
            'updated_at' => now()]);

        $this->artisan('email:canvasLatePenaltyChecks')->assertExitCode(0);
        $this->artisan('email:canvasLatePenaltyChecks')->assertExitCode(0);

        Mail::assertSent(CanvasLatePenaltyCheck::class, 1);
        Mail::assertSent(CanvasLatePenaltyCheck::class, function (CanvasLatePenaltyCheck $mail) {
            return $mail->hasTo('prof@school.edu')
                && $mail->assignments === []
                && count($mail->pending) === 1
                && $mail->pending[0]['label'] === 'Dates for everyone'
                && str_contains($mail->pending[0]['canvas'], 'Dec')
                && count($mail->refused) === 1
                && $mail->refused[0]['canvas'] === '20'
                && $mail->refused[0]['adapt'] === '10';
        });
        $this->assertNotNull(DB::table('canvas_sync_pending')->value('emailed_at'));
        $this->assertNotNull(DB::table('canvas_sync_changes')->value('emailed_at'));

        //Canvas changes it again: emailed again
        DB::table('canvas_sync_pending')->update(['emailed_at' => null]);
        $this->artisan('email:canvasLatePenaltyChecks');
        Mail::assertSent(CanvasLatePenaltyCheck::class, 2);
    }

    #[Test]
    public function students_removed_in_canvas_are_in_the_email_once()
    {
        $student = factory(\App\User::class)->create(['role' => 3, 'first_name' => 'Cara', 'last_name' => 'Cole']);
        DB::table('canvas_roster_pending')->insert(['course_id' => $this->course->id,
            'user_id' => $student->id,
            'canvas_user_id' => '902',
            'created_at' => now(),
            'updated_at' => now()]);
        $this->artisan('email:canvasLatePenaltyChecks')->assertExitCode(0);
        $this->artisan('email:canvasLatePenaltyChecks')->assertExitCode(0);
        Mail::assertSent(CanvasLatePenaltyCheck::class, 1);
        Mail::assertSent(CanvasLatePenaltyCheck::class, function (CanvasLatePenaltyCheck $mail) {
            return count($mail->removed) === 1 && $mail->removed[0]['student_name'] === 'Cara Cole';
        });
    }
}
