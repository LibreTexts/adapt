<?php

namespace Tests\Feature;

use App\Assignment;
use App\Course;
use App\Enrollment;
use App\Grader;
use App\GradeLog;
use App\Question;
use App\Section;
use App\Submission;
use App\SubmissionFile;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Grade Tracking: each score a person changes is logged (Open Grader, gradebook overrides, the regrader, total
 * overrides and uploads), and only the course's instructors can read the log.
 */
class GradeTrackingTest extends TestCase
{
    use \App\Traits\Test;

    private $instructor;
    private $co_instructor;
    private $grader;
    private $course;
    private $section;
    private $assignment;
    private $question;
    private $student;
    private $other_student;

    public function setup(): void
    {
        parent::setUp();
        $this->instructor = factory(User::class)->create(['role' => 2, 'first_name' => 'Delmar', 'last_name' => 'Larsen']);
        $this->co_instructor = factory(User::class)->create(['role' => 2]);
        $this->course = factory(Course::class)->create(['user_id' => $this->instructor->id, 'name' => 'Chem 110B']);
        DB::table('courses')->where('id', $this->course->id)->update(['lms' => 0]);
        DB::table('co_instructors')->insert(['course_id' => $this->course->id, 'user_id' => $this->co_instructor->id,
            'status' => 'accepted', 'created_at' => now(), 'updated_at' => now()]);
        $this->section = factory(Section::class)->create(['course_id' => $this->course->id]);
        $this->grader = factory(User::class)->create(['role' => 4, 'first_name' => 'Gary', 'last_name' => 'Grader']);
        Grader::create(['user_id' => $this->grader->id, 'section_id' => $this->section->id]);
        $this->assignment = factory(Assignment::class)->create(['course_id' => $this->course->id, 'name' => 'Chapter 6']);
        DB::table('assignments')->where('id', $this->assignment->id)->update(['graders_can_see_student_names' => 1]);
        $this->question = factory(Question::class)->create(['technology' => 'h5p', 'technology_id' => 1464, 'page_id' => 98765431]);
        DB::table('assignment_question')->insert([
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id,
            'open_ended_submission_type' => 'file',
            'order' => 4,
            'points' => 10]);
        $this->student = $this->studentWithSubmissions('Ana', 'Ruiz', 6, 1);
        $this->other_student = $this->studentWithSubmissions('Ben', 'Chen', 3, 2);
    }

    private function studentWithSubmissions(string $first, string $last, float $auto_graded, float $open_ended): User
    {
        $student = factory(User::class)->create(['role' => 3, 'first_name' => $first, 'last_name' => $last]);
        factory(Enrollment::class)->create(['user_id' => $student->id, 'section_id' => $this->section->id, 'course_id' => $this->course->id]);
        $this->assignUserToAssignment($this->assignment->id, 'course', $this->course->id, $student->id);
        factory(Submission::class)->create([
            'user_id' => $student->id,
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id,
            'submission' => json_encode(['result' => ['score' => ['raw' => $auto_graded, 'max' => 10]]]),
            'score' => $auto_graded,
            'show_solution' => 0,
            'answered_correctly_at_least_once' => 0,
            'submission_count' => 1]);
        SubmissionFile::create([
            'type' => 'q',
            'user_id' => $student->id,
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id,
            'submission' => 'fake_1.pdf',
            'original_filename' => 'orig_fake_1.pdf',
            'score' => $open_ended,
            'date_submitted' => Carbon::now()]);
        return $student;
    }

    private function logs()
    {
        return DB::table('grade_logs')->orderBy('id')->get();
    }

    private function grade(User $as, User $student, float $auto_graded, float $open_ended)
    {
        return $this->actingAs($as)->postJson('/api/grading', [
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id,
            'user_id' => $student->id,
            'text_feedback_editor' => 'plain',
            'question_submission_score' => $auto_graded,
            'file_submission_score' => $open_ended,
            'textFeedback' => '']);
    }

    private function assertLogged($log, User $student, ?int $question_id, string $method, $old, $new, User $by)
    {
        $this->assertEquals([$this->course->id, $this->assignment->id, $question_id, $student->id, $method, $by->id],
            [$log->course_id, $log->assignment_id, $log->question_id, $log->student_user_id, $log->method, $log->changed_by_user_id]);
        $this->assertSame([$old === null ? null : number_format($old, 2, '.', ''), $new === null ? null : number_format($new, 2, '.', '')],
            [$log->old_score, $log->new_score]);
    }

    /************************ what gets logged ************************/

    #[Test]
    public function the_open_grader_logs_each_score_it_changes_and_who_changed_it()
    {
        $this->grade($this->grader, $this->student, 8, 1)->assertJson(['type' => 'success']);
        $logs = $this->logs();
        $this->assertCount(1, $logs); //the open-ended score didn't change
        $this->assertLogged($logs[0], $this->student, $this->question->id, GradeLog::OPEN_GRADER_AUTO_GRADED, 6, 8, $this->grader);

        $this->grade($this->instructor, $this->student, 8, 1.5)->assertJson(['type' => 'success']);
        $logs = $this->logs();
        $this->assertCount(2, $logs);
        $this->assertLogged($logs[1], $this->student, $this->question->id, GradeLog::OPEN_GRADER_OPEN_ENDED, 1, 1.5, $this->instructor);

        //saving again without changes logs nothing (the Open Grader says nothing was updated)
        $this->grade($this->instructor, $this->student, 8, 1.5)->assertJson(['type' => 'info']);
        $this->assertCount(2, $this->logs());
    }

    #[Test]
    public function a_failed_open_grader_save_logs_nothing()
    {
        $this->grade($this->instructor, $this->student, 9, 5)->assertJson(['type' => 'error']); //over 10 points
        $this->assertCount(0, $this->logs());
    }

    #[Test]
    public function gradebook_question_overrides_are_logged_from_the_score_it_replaced()
    {
        $override = function ($score) {
            return $this->actingAs($this->instructor)->patchJson('/api/submission-score-overrides', [
                'assignment_id' => $this->assignment->id,
                'question_id' => $this->question->id,
                'student_user_id' => $this->student->id,
                'first_last' => 'Ana Ruiz',
                'question_title' => 'Q4',
                'score' => $score]);
        };
        $override(9)->assertJson(['type' => 'success']);
        $override(9.5)->assertJson(['type' => 'success']);
        $override(7)->assertJson(['type' => 'success']); //the student's own score: the override goes away
        $logs = $this->logs();
        $this->assertCount(3, $logs);
        $this->assertLogged($logs[0], $this->student, $this->question->id, GradeLog::QUESTION_OVERRIDE, 7, 9, $this->instructor);
        $this->assertLogged($logs[1], $this->student, $this->question->id, GradeLog::QUESTION_OVERRIDE, 9, 9.5, $this->instructor);
        $this->assertLogged($logs[2], $this->student, $this->question->id, GradeLog::QUESTION_OVERRIDE_REMOVED, 9.5, 7, $this->instructor);

        $override(10)->assertJson(['type' => 'success']);
        $this->actingAs($this->instructor)
            ->deleteJson("/api/submission-score-overrides/{$this->assignment->id}/{$this->question->id}/{$this->student->id}")
            ->assertJson(['type' => 'success']);
        $logs = $this->logs();
        $this->assertCount(5, $logs);
        $this->assertLogged($logs[4], $this->student, $this->question->id, GradeLog::QUESTION_OVERRIDE_REMOVED, 10, 7, $this->instructor);
    }

    #[Test]
    public function the_regrader_logs_each_student_it_changes()
    {
        foreach (['submissions' => GradeLog::REGRADER_AUTO_GRADED, 'submission-files' => GradeLog::REGRADER_OPEN_ENDED] as $endpoint => $method) {
            DB::table('grade_logs')->delete();
            $this->actingAs($this->instructor)->patchJson("/api/$endpoint/{$this->assignment->id}/{$this->question->id}/scores", [
                'new_score' => 3,
                'apply_to' => 1,
                'user_ids' => [$this->student->id, $this->other_student->id],
                'type' => 'Auto-graded'])->assertJson(['type' => 'success']);
            $logs = $this->logs();
            $old = $endpoint === 'submissions' ? [6, 3] : [1, 2];
            //Ben's auto-graded score was already 3, so only Ana's changes there
            $expected = $endpoint === 'submissions' ? 1 : 2;
            $this->assertCount($expected, $logs, $endpoint);
            $this->assertLogged($logs[0], $this->student, $this->question->id, $method, $old[0], 3, $this->instructor);
        }
    }

    #[Test]
    public function assignment_total_overrides_and_uploads_are_logged()
    {
        $this->actingAs($this->instructor)->patchJson("/api/scores/{$this->assignment->id}/{$this->student->id}", ['score' => 12])
            ->assertJson(['type' => 'success']);
        $this->actingAs($this->instructor)->patchJson("/api/scores/override-scores/{$this->assignment->id}", ['overrideScores' => [
            ['user_id' => $this->student->id, 'override_score' => 14],
            ['user_id' => $this->other_student->id, 'override_score' => '']]])
            ->assertJson(['type' => 'success']);
        $logs = $this->logs();
        $this->assertCount(2, $logs);
        $this->assertLogged($logs[0], $this->student, null, GradeLog::TOTAL_OVERRIDE, null, 12, $this->instructor);
        $this->assertLogged($logs[1], $this->student, null, GradeLog::TOTAL_UPLOAD, 12, 14, $this->instructor);
    }

    /************************ reading the log ************************/

    private function seedLog(): void
    {
        $this->grade($this->grader, $this->student, 8, 1)->assertJson(['type' => 'success']);
        $this->grade($this->instructor, $this->other_student, 4, 2)->assertJson(['type' => 'success']);
        $this->actingAs($this->instructor)->patchJson("/api/scores/{$this->assignment->id}/{$this->student->id}", ['score' => 12]);
    }

    #[Test]
    public function the_course_and_assignment_logs_show_who_changed_what()
    {
        $this->seedLog();
        $rows = $this->actingAs($this->instructor)->getJson("/api/grade-logs/course/{$this->course->id}")
            ->assertJson(['type' => 'success', 'total' => 3])->json('rows');
        //newest first
        $this->assertEquals(['Assignment total', 'Question #4', 'Question #4'], array_column($rows, 'question'));
        $this->assertEquals(['Assignment total override', 'Open Grader (auto-graded)', 'Open Grader (auto-graded)'], array_column($rows, 'method'));
        //the Open Grader save above made Ana's total 8 + 1
        $this->assertEquals(['9', '12'], [$rows[0]['old_score'], $rows[0]['new_score']]);
        $this->assertEquals(['Ana Ruiz', 'Delmar Larsen', 'Chapter 6'], [$rows[0]['student'], $rows[0]['changed_by'], $rows[0]['assignment']]);
        $this->assertEquals('Gary Grader', $rows[2]['changed_by']);

        $this->actingAs($this->co_instructor)->getJson("/api/grade-logs/assignment/{$this->assignment->id}")
            ->assertJson(['type' => 'success', 'total' => 3]);
    }

    #[Test]
    public function the_log_can_be_filtered_sorted_and_paged()
    {
        $this->seedLog();
        $url = "/api/grade-logs/assignment/{$this->assignment->id}";
        $this->actingAs($this->instructor);
        $this->getJson("$url?student_user_id={$this->other_student->id}")->assertJson(['total' => 1]);
        $this->getJson("$url?changed_by_user_id={$this->grader->id}")->assertJson(['total' => 1]);
        $this->getJson("$url?method=" . GradeLog::TOTAL_OVERRIDE)->assertJson(['total' => 1]);
        $this->getJson("$url?question_id=total")->assertJson(['total' => 1]);
        $this->getJson("$url?question_id={$this->question->id}")->assertJson(['total' => 2]);
        $this->getJson("$url?from=2001-01-01&to=2001-12-31")->assertJson(['total' => 0]);

        $sorted = $this->getJson("$url?sort_by=student&sort_desc=0")->json('rows');
        $this->assertEquals(['Ben Chen', 'Ana Ruiz', 'Ana Ruiz'], array_column($sorted, 'student'));
        $page = $this->getJson("$url?per_page=25&page=2")->assertJson(['total' => 3]);
        $this->assertCount(0, $page->json('rows'));

        $filters = $this->getJson($url)->json('filters');
        $this->assertEquals(['Ben Chen', 'Ana Ruiz'], array_column($filters['students'], 'text')); //by last name
        $this->assertEquals(['Gary Grader', 'Delmar Larsen'], array_column($filters['changed_by'], 'text'));
        $this->assertEquals(['Question #4', 'Assignment total'], array_reverse(array_column($filters['questions'], 'text')));
        $this->assertEquals([['value' => $this->assignment->id, 'text' => 'Chapter 6']],
            $this->getJson("/api/grade-logs/course/{$this->course->id}")->json('filters.assignments'));
    }

    #[Test]
    public function the_log_downloads_as_a_csv()
    {
        $this->seedLog();
        $response = $this->actingAs($this->instructor)->get("/api/grade-logs/course/{$this->course->id}?download=1&sort_desc=0");
        $response->assertOk();
        $this->assertStringContainsString('filename="Chem 110B - Grade Tracking.csv"', $response->headers->get('Content-Disposition'));
        $lines = array_map('str_getcsv', array_values(array_filter(explode("\n", substr($response->streamedContent(), 3)))));
        $this->assertEquals(['Date', 'Assignment', 'Question', 'Student First Name', 'Student Last Name', 'Student Email',
            'Changed By', 'Method', 'Original Score', 'New Score'], $lines[0]);
        $this->assertCount(4, $lines);
        $this->assertEquals(['Chapter 6', 'Question #4', 'Ana', 'Ruiz'], array_slice($lines[1], 1, 4));
        $this->assertEquals(['Gary Grader', 'Open Grader (auto-graded)', '6', '8'], array_slice($lines[1], 6, 4));
        $this->assertEquals(['9', '12'], array_slice($lines[3], 8, 2));
    }

    #[Test]
    public function only_the_courses_instructors_can_see_the_log()
    {
        $this->seedLog();
        $other_instructor = factory(User::class)->create(['role' => 2]);
        foreach ([$this->grader, $this->student, $other_instructor] as $user) {
            $this->actingAs($user)->getJson("/api/grade-logs/course/{$this->course->id}")->assertJson(['type' => 'error']);
            $this->actingAs($user)->getJson("/api/grade-logs/assignment/{$this->assignment->id}")->assertJson(['type' => 'error']);
            $this->actingAs($user)->get("/api/grade-logs/course/{$this->course->id}?download=1")->assertJson(['type' => 'error']);
        }
    }
}
