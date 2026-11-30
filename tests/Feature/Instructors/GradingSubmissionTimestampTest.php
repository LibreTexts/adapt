<?php

namespace Tests\Feature\Instructors;

use App\Assignment;
use App\Course;
use App\Enrollment;
use App\Grader;
use App\Question;
use App\Section;
use App\SubmissionFile;
use App\Traits\Test as TestHelpers;
use App\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The open grader page shows when the student submitted their open-ended file or text.
 */
class GradingSubmissionTimestampTest extends TestCase
{
    use TestHelpers;

    private $instructor;
    private $grader;
    private $student;
    private $other_student;
    private $course;
    private $section;
    private $assignment;
    private $question;

    public function setUp(): void
    {
        parent::setUp();
        $this->instructor = factory(User::class)->create(['time_zone' => 'America/Los_Angeles']);
        $this->course = factory(Course::class)->create(['user_id' => $this->instructor->id]);
        $this->section = factory(Section::class)->create(['course_id' => $this->course->id]);

        $this->student = factory(User::class)->create(['role' => 3, 'first_name' => 'Aaron', 'last_name' => 'Able']);
        $this->other_student = factory(User::class)->create(['role' => 3, 'first_name' => 'Zoe', 'last_name' => 'Zed']);
        foreach ([$this->student, $this->other_student] as $student) {
            factory(Enrollment::class)->create([
                'user_id' => $student->id,
                'section_id' => $this->section->id,
                'course_id' => $this->course->id
            ]);
        }

        $this->grader = factory(User::class)->create(['role' => 4, 'time_zone' => 'America/New_York']);
        Grader::create(['user_id' => $this->grader->id, 'section_id' => $this->section->id]);

        $this->assignment = factory(Assignment::class)->create(['course_id' => $this->course->id]);
        $this->question = factory(Question::class)->create(['technology' => 'text', 'technology_iframe' => '']);
        DB::table('assignment_question')->insert([
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id,
            'open_ended_submission_type' => 'file',
            'order' => 1,
            'points' => 10
        ]);
        $this->assignUserToAssignment($this->assignment->id, 'course', $this->course->id, $this->student->id);
        $this->assignUserToAssignment($this->assignment->id, 'course', $this->course->id, $this->other_student->id);
    }

    private function addSubmissionFile(User $student, array $overrides = []): void
    {
        DB::table('submission_files')->insert(array_merge([
            'type' => 'q',
            'user_id' => $student->id,
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id,
            'submission' => 'fake_1.pdf',
            'original_filename' => 'orig_fake_1.pdf',
            'date_submitted' => '2026-11-30 21:04:36',//UTC
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    private function gradingFor(User $viewer, User $student): array
    {
        $grading = $this->actingAs($viewer)
            ->getJson("/api/grading/{$this->assignment->id}/{$this->question->id}/0/allStudents")
            ->assertJson(['type' => 'success'])
            ->json('grading');
        foreach ($grading as $student_grading) {
            if ($student_grading['student']['user_id'] === $student->id) {
                return $student_grading;
            }
        }
        $this->fail("No grading entry for student $student->id");
    }

    #[Test]
    public function file_submission_timestamp_is_shown_in_the_instructors_time_zone()
    {
        $this->addSubmissionFile($this->student);
        $grading = $this->gradingFor($this->instructor, $this->student);
        $this->assertEquals('Nov 30, 2026 at 1:04:36 pm PST', $grading['open_ended_submission']['submitted_at']);
    }

    #[Test]
    public function submission_timestamp_follows_the_viewers_time_zone()
    {
        $this->addSubmissionFile($this->student);
        $grading = $this->gradingFor($this->grader, $this->student);
        $this->assertEquals('Nov 30, 2026 at 4:04:36 pm EST', $grading['open_ended_submission']['submitted_at']);
    }

    #[Test]
    public function submission_timestamp_is_consistent_when_only_one_student_is_enrolled()
    {
        //with one student the existing date_submitted field comes back unformatted; submitted_at should not
        DB::table('enrollments')->where('user_id', $this->other_student->id)->delete();
        $this->addSubmissionFile($this->student);
        $grading = $this->gradingFor($this->instructor, $this->student);
        $this->assertEquals('Nov 30, 2026 at 1:04:36 pm PST', $grading['open_ended_submission']['submitted_at']);
    }

    #[Test]
    public function each_student_gets_their_own_submission_timestamp()
    {
        $this->addSubmissionFile($this->student);
        $this->addSubmissionFile($this->other_student, ['date_submitted' => '2026-07-04 16:00:00']);
        $this->assertEquals('Nov 30, 2026 at 1:04:36 pm PST',
            $this->gradingFor($this->instructor, $this->student)['open_ended_submission']['submitted_at']);
        $this->assertEquals('Jul 4, 2026 at 9:00:00 am PDT',
            $this->gradingFor($this->instructor, $this->other_student)['open_ended_submission']['submitted_at']);
    }

    #[Test]
    public function no_timestamp_when_the_student_has_not_submitted()
    {
        $grading = $this->gradingFor($this->instructor, $this->student);
        $this->assertNull($grading['open_ended_submission']['submitted_at']);
    }

    #[Test]
    public function no_timestamp_for_a_grader_created_no_upload_row()
    {
        //for "no upload" rows date_submitted is set when the grader saves a score, not by the student
        $this->addSubmissionFile($this->student, ['type' => 'no upload', 'submission' => '', 'original_filename' => '']);
        $grading = $this->gradingFor($this->instructor, $this->student);
        $this->assertNull($grading['open_ended_submission']['submitted_at']);
    }

    #[Test]
    public function text_submissions_have_a_timestamp()
    {
        $this->addSubmissionFile($this->student, ['type' => 'text', 'submission' => 'some-text-file.html', 'original_filename' => '']);
        $grading = $this->gradingFor($this->instructor, $this->student);
        $this->assertEquals('Nov 30, 2026 at 1:04:36 pm PST', $grading['open_ended_submission']['submitted_at']);
    }

    #[Test]
    public function only_file_and_text_submissions_get_a_timestamp()
    {
        foreach (['audio', 'forge', 'discuss_it'] as $type) {
            $row = (object)['type' => $type, 'submission' => 'something', 'date_submitted' => '2026-11-30 21:04:36'];
            $this->assertNull((new SubmissionFile())->formattedSubmittedAt($row, 'America/Los_Angeles'), "$type should not have a timestamp");
        }
    }

    #[Test]
    public function formatted_submitted_at_falls_back_to_utc_without_a_time_zone()
    {
        $row = (object)['type' => 'q', 'submission' => 'fake.pdf', 'date_submitted' => '2026-11-30 21:04:36'];
        $this->assertEquals('Nov 30, 2026 at 9:04:36 pm UTC', (new SubmissionFile())->formattedSubmittedAt($row, null));
    }

    #[Test]
    public function a_non_grader_cannot_see_submission_timestamps()
    {
        $this->addSubmissionFile($this->student);
        $outsider = factory(User::class)->create();
        $this->actingAs($outsider)
            ->getJson("/api/grading/{$this->assignment->id}/{$this->question->id}/0/allStudents")
            ->assertJson(['type' => 'error'])
            ->assertJsonMissing(['submitted_at' => 'Nov 30, 2026 at 1:04:36 pm PST']);
    }
}
