<?php

namespace Tests\Feature\Instructors;

use App\Assignment;
use App\Course;
use App\Enrollment;
use App\Grader;
use App\Question;
use App\Section;
use App\Traits\Test as TestHelpers;
use App\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * External assignments open on the Assignment Gradebook, where instructors enter or upload scores.
 * With no questions, the total is the assignment's external points.
 */
class ExternalAssignmentGradebookTest extends TestCase
{
    use TestHelpers;

    private $instructor;
    private $course;
    private $section;
    private $external;
    private $scored_student;
    private $unscored_student;

    public function setUp(): void
    {
        parent::setUp();
        $this->instructor = factory(User::class)->create();
        $this->course = factory(Course::class)->create(['user_id' => $this->instructor->id]);
        $this->section = factory(Section::class)->create(['course_id' => $this->course->id]);
        $this->external = factory(Assignment::class)->create([
            'course_id' => $this->course->id,
            'source' => 'x',
            'external_source_points' => 50]);
        $this->scored_student = factory(User::class)->create(['role' => 3, 'first_name' => 'Ada', 'last_name' => 'Lovelace']);
        $this->unscored_student = factory(User::class)->create(['role' => 3, 'first_name' => 'Alan', 'last_name' => 'Turing']);
        foreach ([$this->scored_student, $this->unscored_student] as $student) {
            factory(Enrollment::class)->create([
                'user_id' => $student->id,
                'section_id' => $this->section->id,
                'course_id' => $this->course->id
            ]);
            $this->assignUserToAssignment($this->external->id, 'course', $this->course->id, $student->id);
        }
        $this->setScore($this->scored_student, '42');
    }

    private function setScore(User $student, string $score, ?Assignment $assignment = null): void
    {
        DB::table('scores')->updateOrInsert(
            ['user_id' => $student->id, 'assignment_id' => ($assignment ?: $this->external)->id],
            ['score' => $score, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function gradebook(User $user, ?Assignment $assignment = null): array
    {
        return $this->actingAs($user)
            ->getJson("/api/scores/assignment/get-assignment-questions-scores-by-user/" . ($assignment ?: $this->external)->id . "/0/0")
            ->assertJson(['type' => 'success'])
            ->json();
    }

    private function row(array $gradebook, User $student): array
    {
        foreach ($gradebook['rows'] as $row) {
            if ($row['userId'] === $student->id) {
                return $row;
            }
        }
        $this->fail("No row for student $student->id");
    }

    #[Test]
    public function external_gradebook_has_total_and_percent_columns_out_of_the_external_points()
    {
        $gradebook = $this->gradebook($this->instructor);
        $this->assertTrue($gradebook['is_external']);
        $this->assertEquals('50', $gradebook['external_source_points']);
        $this->assertEquals(['name', 'total_points', 'percent_correct'], array_column($gradebook['fields'], 'key'));
        $total_field = collect($gradebook['fields'])->firstWhere('key', 'total_points');
        $this->assertEquals(50, $total_field['points']);
    }

    #[Test]
    public function scored_student_shows_their_score_and_percent()
    {
        $row = $this->row($this->gradebook($this->instructor), $this->scored_student);
        $this->assertEquals('42', $row['total_points']);
        $this->assertEquals('84%', $row['percent_correct']);
        $this->assertArrayNotHasKey('override_score', $row);
    }

    #[Test]
    public function student_without_a_score_shows_a_dash_not_zero()
    {
        $row = $this->row($this->gradebook($this->instructor), $this->unscored_student);
        $this->assertEquals('-', $row['total_points']);
        $this->assertEquals('-', $row['percent_correct']);
    }

    #[Test]
    public function a_score_of_zero_shows_zero()
    {
        $this->setScore($this->unscored_student, '0');
        $row = $this->row($this->gradebook($this->instructor), $this->unscored_student);
        $this->assertEquals('0', $row['total_points']);
        $this->assertEquals('0%', $row['percent_correct']);
    }

    #[Test]
    public function grader_sees_the_external_gradebook_too()
    {
        $grader = factory(User::class)->create(['role' => 4]);
        Grader::create(['user_id' => $grader->id, 'section_id' => $this->section->id]);
        $row = $this->row($this->gradebook($grader), $this->scored_student);
        $this->assertEquals('42', $row['total_points']);
    }

    #[Test]
    public function entering_one_students_total_shows_in_the_gradebook()
    {
        $this->actingAs($this->instructor)
            ->patchJson("/api/scores/{$this->external->id}/{$this->unscored_student->id}", ['score' => 37.5])
            ->assertJson(['type' => 'success']);
        $row = $this->row($this->gradebook($this->instructor), $this->unscored_student);
        $this->assertEquals('37.5', $row['total_points']);
        $this->assertEquals('75%', $row['percent_correct']);
    }

    #[Test]
    public function uploading_scores_shows_the_new_totals()
    {
        $csv = UploadedFile::fake()->createWithContent('scores.csv', implode("\n", [
                'User Id,Name,Score',
                "{$this->scored_student->id},Ada Lovelace,",
                "{$this->unscored_student->id},Alan Turing,45"]) . "\n");
        $from_to_scores = $this->actingAs($this->instructor)
            ->post("/api/scores/{$this->external->id}/upload-override-scores",
                ['overrideScoresFile' => $csv, '_method' => 'put'], ['Accept' => 'application/json'])
            ->assertJson(['type' => 'success'])
            ->json('from_to_scores');
        $changes = array_values(array_filter($from_to_scores, fn($row) => $row['override_score'] !== ''));
        $this->actingAs($this->instructor)
            ->patchJson("/api/scores/override-scores/{$this->external->id}", ['overrideScores' => $changes])
            ->assertJson(['type' => 'success']);

        $gradebook = $this->gradebook($this->instructor);
        $this->assertEquals('42', $this->row($gradebook, $this->scored_student)['total_points']);
        $this->assertEquals('45', $this->row($gradebook, $this->unscored_student)['total_points']);
        $this->assertEquals('90%', $this->row($gradebook, $this->unscored_student)['percent_correct']);
    }

    #[Test]
    public function adapt_assignments_are_unchanged()
    {
        $assignment = factory(Assignment::class)->create(['course_id' => $this->course->id, 'source' => 'a']);
        $question = factory(Question::class)->create(['technology' => 'text', 'technology_iframe' => '']);
        DB::table('assignment_question')->insert([
            'assignment_id' => $assignment->id,
            'question_id' => $question->id,
            'points' => 10,
            'order' => 1,
            'open_ended_submission_type' => 'file']);
        $this->assignUserToAssignment($assignment->id, 'course', $this->course->id, $this->scored_student->id);
        $this->assignUserToAssignment($assignment->id, 'course', $this->course->id, $this->unscored_student->id);
        $this->setScore($this->scored_student, '8', $assignment);

        $gradebook = $this->gradebook($this->instructor, $assignment);
        $this->assertFalse($gradebook['is_external']);
        $this->assertNull($gradebook['external_source_points']);
        $this->assertEquals(['name', (string)$question->id, 'total_points', 'percent_correct'], array_column($gradebook['fields'], 'key'));
        //no submissions, so the computed total is 0 and the 8 shows as an assignment-level override, as before
        $row = $this->row($gradebook, $this->scored_student);
        $this->assertEquals('8', $row['override_score']);
        $this->assertEquals('80%', $row['percent_correct']);
        $unscored_row = $this->row($gradebook, $this->unscored_student);
        $this->assertEquals(0, $unscored_row['total_points']);
        $this->assertEquals('0%', $unscored_row['percent_correct']);
    }
}
