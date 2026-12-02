<?php

namespace Tests\Feature\Instructors;

use App\Assignment;
use App\Course;
use App\Enrollment;
use App\Grader;
use App\Section;
use App\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use App\Traits\Test as TestHelpers;

/**
 * Uploading assignment totals from the Assignment Gradebook: upload a csv (preview), then save the overrides.
 * Uses the same endpoints as the course gradebook's "Override assignment scores".
 */
class AssignmentScoresUploadTest extends TestCase
{
    use TestHelpers;

    private $instructor;
    private $course;
    private $section;
    private $assignment;
    private $student;
    private $student_2;

    public function setUp(): void
    {
        parent::setUp();
        $this->instructor = factory(User::class)->create();
        $this->course = factory(Course::class)->create(['user_id' => $this->instructor->id]);
        $this->section = factory(Section::class)->create(['course_id' => $this->course->id]);
        $this->assignment = factory(Assignment::class)->create(['course_id' => $this->course->id]);
        $this->student = factory(User::class)->create(['role' => 3, 'first_name' => 'Ada', 'last_name' => 'Lovelace']);
        $this->student_2 = factory(User::class)->create(['role' => 3, 'first_name' => 'Alan', 'last_name' => 'Turing']);
        foreach ([$this->student, $this->student_2] as $student) {
            factory(Enrollment::class)->create([
                'user_id' => $student->id,
                'section_id' => $this->section->id,
                'course_id' => $this->course->id
            ]);
        }
        DB::table('scores')->insert([
            'user_id' => $this->student->id,
            'assignment_id' => $this->assignment->id,
            'score' => '7',
            'created_at' => now(),
            'updated_at' => now()]);
    }

    private function csv(array $rows, array $header = ['User Id', 'Name', 'Score']): UploadedFile
    {
        $lines = [implode(',', $header)];
        foreach ($rows as $row) {
            $lines[] = implode(',', $row);
        }
        return UploadedFile::fake()->createWithContent('scores.csv', implode("\n", $lines) . "\n");
    }

    private function upload(User $user, UploadedFile $file)
    {
        return $this->actingAs($user)
            ->post("/api/scores/{$this->assignment->id}/upload-override-scores",
                ['overrideScoresFile' => $file, '_method' => 'put'],
                ['Accept' => 'application/json']);
    }

    private function defaultCsv(): UploadedFile
    {
        return $this->csv([
            [$this->student->id, 'Ada Lovelace', '9.5'],
            [$this->student_2->id, 'Alan Turing', '']]);
    }

    /************************ template ************************/

    #[Test]
    public function the_template_lists_students_last_name_first_in_gradebook_order()
    {
        // Zoe Adams sorts first by last name but last by first name
        $student_3 = factory(User::class)->create(['role' => 3, 'first_name' => 'Zoe', 'last_name' => 'Adams']);
        factory(Enrollment::class)->create([
            'user_id' => $student_3->id,
            'section_id' => $this->section->id,
            'course_id' => $this->course->id
        ]);
        foreach ([$this->student, $this->student_2, $student_3] as $student) {
            $this->assignUserToAssignment($this->assignment->id, 'course', $this->course->id, $student->id);
        }
        ob_start();
        $this->actingAs($this->instructor)
            ->get("/api/assignments/download-users-for-assignment-override/{$this->assignment->id}");
        $csv = ob_get_clean();
        $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", str_replace("\xEF\xBB\xBF", '', $csv)))));
        $this->assertEquals(['User Id', 'Name', 'Score'], $rows[0]);
        $names = array_column(array_slice($rows, 1), 1);
        $this->assertEquals(['Adams, Zoe', 'Lovelace, Ada', 'Turing, Alan'], $names);
        //current scores are filled in; a dash means no score yet
        $this->assertEquals(['-', '7', '-'], array_column(array_slice($rows, 1), 2));

        $gradebook_names = array_column(
            $this->actingAs($this->instructor)
                ->getJson("/api/scores/assignment/get-assignment-questions-scores-by-user/{$this->assignment->id}/0/0")
                ->json('rows'), 'name');
        $this->assertEquals($gradebook_names, $names, 'The template matches the Assignment Gradebook order');
    }

    #[Test]
    public function the_template_shows_decimal_scores_without_trailing_zeros()
    {
        DB::table('scores')->where('user_id', $this->student->id)->update(['score' => '8.50']);
        ob_start();
        $this->actingAs($this->instructor)
            ->get("/api/assignments/download-users-for-assignment-override/{$this->assignment->id}");
        $csv = ob_get_clean();
        $this->assertStringContainsString('"Lovelace, Ada",8.5', $csv);
    }

    #[Test]
    public function uploading_the_template_unchanged_updates_no_one()
    {
        //what the filled-in template looks like: Ada's current 7, Alan's dash
        $from_to_scores = $this->upload($this->instructor, $this->csv([
            [$this->student->id, '"Lovelace, Ada"', '7'],
            [$this->student_2->id, '"Turing, Alan"', '-']]))
            ->assertJson(['type' => 'success'])
            ->json('from_to_scores');
        $this->assertSame(['', ''], array_column($from_to_scores, 'override_score'));
    }

    #[Test]
    public function an_unchanged_score_written_differently_is_still_skipped_and_a_changed_one_is_kept()
    {
        $from_to_scores = $this->upload($this->instructor, $this->csv([
            [$this->student->id, '"Lovelace, Ada"', '7.00'],
            [$this->student_2->id, '"Turing, Alan"', '8']]))
            ->json('from_to_scores');
        $this->assertSame('', $from_to_scores[0]['override_score']);
        $this->assertSame('8', $from_to_scores[1]['override_score']);

        $from_to_scores = $this->upload($this->instructor, $this->csv([
            [$this->student->id, '"Lovelace, Ada"', '7.5']]))
            ->json('from_to_scores');
        $this->assertSame('7.5', $from_to_scores[0]['override_score']);
        $this->assertEquals('7', $from_to_scores[0]['current_score']);
    }

    /************************ preview ************************/

    #[Test]
    public function instructor_gets_a_preview_with_current_scores()
    {
        $from_to_scores = $this->upload($this->instructor, $this->defaultCsv())
            ->assertJson(['type' => 'success'])
            ->json('from_to_scores');
        $this->assertEquals([
            ['user_id' => (string)$this->student->id, 'name' => 'Ada Lovelace', 'override_score' => '9.5', 'current_score' => '7'],
            ['user_id' => (string)$this->student_2->id, 'name' => 'Alan Turing', 'override_score' => '', 'current_score' => '-'],
        ], $from_to_scores);
    }

    #[Test]
    public function co_instructor_can_upload()
    {
        $co_instructor = factory(User::class)->create();
        DB::table('co_instructors')->insert([
            'course_id' => $this->course->id,
            'user_id' => $co_instructor->id,
            'status' => 'accepted',
            'created_at' => now(),
            'updated_at' => now()]);
        $this->upload($co_instructor, $this->defaultCsv())->assertJson(['type' => 'success']);
    }

    #[Test]
    public function student_cannot_upload_or_see_current_scores()
    {
        $response = $this->upload($this->student_2, $this->defaultCsv())
            ->assertJson(['type' => 'error',
                'message' => "You can't upload scores since this is not one of your assignments."]);
        $this->assertArrayNotHasKey('from_to_scores', $response->json());
    }

    #[Test]
    public function another_instructor_cannot_upload()
    {
        $other_instructor = factory(User::class)->create();
        $this->upload($other_instructor, $this->defaultCsv())->assertJson(['type' => 'error']);
    }

    #[Test]
    public function grader_cannot_upload()
    {
        $grader = factory(User::class)->create(['role' => 4]);
        Grader::create(['user_id' => $grader->id, 'section_id' => $this->section->id]);
        $this->upload($grader, $this->defaultCsv())->assertJson(['type' => 'error']);
    }

    #[Test]
    public function wrong_header_gets_a_helpful_message()
    {
        $this->upload($this->instructor, $this->csv([[$this->student->id, 'Ada Lovelace', '9']], ['Id', 'Student', 'Points']))
            ->assertJson(['type' => 'error',
                'message' => 'Your csv file should have User Id, Name, and Score as the first row.']);
    }

    #[Test]
    public function negative_and_non_numeric_scores_are_rejected_by_name()
    {
        $this->upload($this->instructor, $this->csv([
            [$this->student->id, 'Ada Lovelace', '-3x'],
            [$this->student_2->id, 'Alan Turing', 'abc']]))
            ->assertJson(['type' => 'error', 'override_score_errors' => ['Ada Lovelace', 'Alan Turing']]);
    }

    #[Test]
    public function a_negative_score_is_rejected_rather_than_losing_its_minus_sign()
    {
        $this->upload($this->instructor, $this->csv([[$this->student->id, 'Ada Lovelace', '-3']]))
            ->assertJson(['type' => 'error', 'override_score_errors' => ['Ada Lovelace']]);
    }

    #[Test]
    public function dashed_cells_mean_no_change()
    {
        $from_to_scores = $this->upload($this->instructor, $this->csv([
            [$this->student->id, 'Ada Lovelace', '-'],
            [$this->student_2->id, 'Alan Turing', ' -- ']]))
            ->assertJson(['type' => 'success'])
            ->json('from_to_scores');
        $this->assertSame('', $from_to_scores[0]['override_score']);
        $this->assertSame('', $from_to_scores[1]['override_score']);
    }

    #[Test]
    public function upload_without_a_file_gets_a_message()
    {
        $this->actingAs($this->instructor)
            ->post("/api/scores/{$this->assignment->id}/upload-override-scores", ['_method' => 'put'], ['Accept' => 'application/json'])
            ->assertJson(['type' => 'error', 'message' => 'Please choose a csv file to upload.']);
    }

    /************************ save ************************/

    #[Test]
    public function saving_the_changed_rows_updates_totals_and_leaves_blank_rows_alone()
    {
        $from_to_scores = $this->upload($this->instructor, $this->defaultCsv())->json('from_to_scores');
        //the modal only sends rows with a new score
        $changes = array_values(array_filter($from_to_scores, fn($row) => $row['override_score'] !== ''));
        $this->actingAs($this->instructor)
            ->patchJson("/api/scores/override-scores/{$this->assignment->id}", ['overrideScores' => $changes])
            ->assertJson(['type' => 'success', 'message' => 'The scores have been updated.']);

        $this->assertEquals('9.5', DB::table('scores')->where('assignment_id', $this->assignment->id)
            ->where('user_id', $this->student->id)->value('score'));
        $this->assertFalse(DB::table('scores')->where('assignment_id', $this->assignment->id)
            ->where('user_id', $this->student_2->id)->exists());
    }

    #[Test]
    public function saving_a_negative_or_non_numeric_score_is_refused_and_nothing_is_saved()
    {
        foreach (['-5', -0.5, 'abc'] as $bad_score) {
            $this->actingAs($this->instructor)
                ->patchJson("/api/scores/override-scores/{$this->assignment->id}", ['overrideScores' => [
                    ['user_id' => $this->student_2->id, 'name' => 'Turing, Alan', 'override_score' => '8'],
                    ['user_id' => $this->student->id, 'name' => 'Lovelace, Ada', 'override_score' => $bad_score]]])
                ->assertJson(['type' => 'error', 'message' => 'Scores must be numbers that are 0 or more.']);
        }
        $this->assertEquals('7', DB::table('scores')->where('assignment_id', $this->assignment->id)
            ->where('user_id', $this->student->id)->value('score'));
        $this->assertFalse(DB::table('scores')->where('assignment_id', $this->assignment->id)
            ->where('user_id', $this->student_2->id)->exists(), 'No row is saved when any row is refused');
    }

    #[Test]
    public function saving_zero_is_allowed()
    {
        $this->actingAs($this->instructor)
            ->patchJson("/api/scores/override-scores/{$this->assignment->id}", ['overrideScores' => [
                ['user_id' => $this->student->id, 'name' => 'Lovelace, Ada', 'override_score' => '0']]])
            ->assertJson(['type' => 'success']);
        $this->assertEquals('0', DB::table('scores')->where('assignment_id', $this->assignment->id)
            ->where('user_id', $this->student->id)->value('score'));
    }

    #[Test]
    public function saving_scores_for_students_not_in_the_course_is_refused()
    {
        $outsider = factory(User::class)->create(['role' => 3]);
        $this->actingAs($this->instructor)
            ->patchJson("/api/scores/override-scores/{$this->assignment->id}",
                ['overrideScores' => [['user_id' => $outsider->id, 'name' => 'Out Sider', 'override_score' => '10', 'current_score' => '-']]])
            ->assertJson(['type' => 'error', 'message' => 'You can only override scores if the students are enrolled in your course.']);
        $this->assertFalse(DB::table('scores')->where('user_id', $outsider->id)->exists());
    }
}
