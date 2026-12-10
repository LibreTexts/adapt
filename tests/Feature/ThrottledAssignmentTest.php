<?php

namespace Tests\Feature;

use App\Assignment;
use App\Course;
use App\Enrollment;
use App\Helpers\AssignmentThrottle;
use App\Question;
use App\Section;
use App\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Threaded assignments: Throttled Progress hides later questions and Throttled Submissions refuses them until the
 * earlier ones are done; Mode A needs them submitted, Mode B needs auto-graded ones correct (or out of attempts).
 */
class ThrottledAssignmentTest extends TestCase
{
    use \App\Traits\Test;

    private $instructor;
    private $student;
    private $course;
    private $assignment;
    private $q1; //auto-graded
    private $q2; //open-ended only
    private $q3; //auto-graded
    private $correct = 'aaaa-correct';

    public function setup(): void
    {
        parent::setUp();
        $this->instructor = factory(User::class)->create(['role' => 2]);
        $this->course = factory(Course::class)->create(['user_id' => $this->instructor->id]);
        $section = factory(Section::class)->create(['course_id' => $this->course->id]);
        $this->assignment = factory(Assignment::class)->create([
            'course_id' => $this->course->id,
            'assessment_type' => 'real time',
            'number_of_allowed_attempts' => '2',
            'number_of_allowed_attempts_penalty' => 0,
            'default_open_ended_submission_type' => '0']);
        $this->student = factory(User::class)->create(['role' => 3]);
        factory(Enrollment::class)->create(['user_id' => $this->student->id, 'section_id' => $section->id, 'course_id' => $this->course->id]);
        $this->assignUserToAssignment($this->assignment->id, 'course', $this->course->id, $this->student->id);

        $qti_json = json_encode([
            'questionType' => 'select_choice',
            'responseDeclaration' => ['correctResponse' => []],
            'itemBody' => '<p>Pick one: [blank1]</p>',
            'inline_choice_interactions' => ['blank1' => [
                ['value' => $this->correct, 'text' => 'right', 'correctResponse' => true],
                ['value' => 'bbbb-incorrect', 'text' => 'wrong', 'correctResponse' => false]]],
            'jsonType' => 'question_json']);
        $this->q1 = factory(Question::class)->create(['page_id' => 8001, 'technology' => 'qti', 'technology_iframe' => '', 'qti_json' => $qti_json]);
        $this->q2 = factory(Question::class)->create(['page_id' => 8002, 'technology' => 'text', 'technology_iframe' => '', 'non_technology_html' => '<p>Explain</p>']);
        $this->q3 = factory(Question::class)->create(['page_id' => 8003, 'technology' => 'qti', 'technology_iframe' => '', 'qti_json' => $qti_json]);
        foreach ([[$this->q1, '0'], [$this->q2, 'file'], [$this->q3, '0']] as $order => [$question, $open_ended]) {
            DB::table('assignment_question')->insert([
                'assignment_id' => $this->assignment->id,
                'question_id' => $question->id,
                'points' => 10,
                'order' => $order + 1,
                'open_ended_submission_type' => $open_ended]);
        }
    }

    private function throttle(?string $type, bool $requires_correct = false): void
    {
        DB::table('assignments')->where('id', $this->assignment->id)
            ->update(['throttle' => $type, 'throttle_requires_correct' => (int)$requires_correct]);
        $this->assignment = $this->assignment->fresh();
    }

    private function submit(Question $question, bool $correct = true, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->student)->postJson('/api/submissions', [
            'assignment_id' => $this->assignment->id,
            'question_id' => $question->id,
            'technology' => 'qti',
            'submission' => json_encode([['identifier' => 'blank1', 'value' => $correct ? $this->correct : 'bbbb-incorrect']])]);
    }

    private function submitOpenEnded(Question $question): void
    {
        DB::table('submission_files')->insert([
            'type' => 'q',
            'user_id' => $this->student->id,
            'assignment_id' => $this->assignment->id,
            'question_id' => $question->id,
            'submission' => 'work.pdf',
            'original_filename' => 'work.pdf',
            'date_submitted' => now(),
            'created_at' => now(),
            'updated_at' => now()]);
    }

    private function questionsView(?User $user = null): array
    {
        $user = $user ?? $this->student;
        $response = $this->actingAs($user)
            ->getJson("/api/assignments/{$this->assignment->id}/questions/view",
                ['AUTHORIZATION' => 'Bearer ' . \Tymon\JWTAuth\Facades\JWTAuth::fromUser($user)])
            ->assertJson(['type' => 'success']);
        return ['throttle' => $response->json('throttle'),
            'questions' => collect($response->json('questions'))->keyBy('id')->all()];
    }

    /************************ Throttled Submissions ************************/

    #[Test]
    public function without_a_throttle_questions_can_be_submitted_in_any_order()
    {
        $this->submit($this->q3)->assertJson(['type' => 'success']);
        $this->assertNull($this->questionsView()['throttle']);
    }

    #[Test]
    public function mode_a_needs_each_question_submitted_before_the_next()
    {
        $this->throttle(AssignmentThrottle::SUBMISSIONS);
        $this->submit($this->q3)->assertJson(['type' => 'error',
            'message' => 'Please submit Question 1 before you can submit this one.  Questions in this assignment are done in order.']);
        $this->submit($this->q1, false)->assertJson(['type' => 'success']); //wrong is fine in Mode A
        $this->submit($this->q3)->assertJson(['type' => 'error',
            'message' => 'Please submit Question 2 before you can submit this one.  Questions in this assignment are done in order.']);
        $this->submitOpenEnded($this->q2);
        $this->submit($this->q3)->assertJson(['type' => 'success']);
    }

    #[Test]
    public function in_mode_a_a_question_with_nothing_to_submit_locks_nothing()
    {
        // Question 2 becomes HTML only, with no submission: students can't submit it, so it mustn't block Question 3
        foreach (['0', 'no submission, manual grading'] as $open_ended) {
            DB::table('assignment_question')->where('assignment_id', $this->assignment->id)
                ->where('question_id', $this->q2->id)
                ->update(['open_ended_submission_type' => $open_ended]);
            $this->throttle(AssignmentThrottle::SUBMISSIONS);
            DB::table('submissions')->where('user_id', $this->student->id)->delete();
            $this->submit($this->q3)->assertJson(['type' => 'error',
                'message' => 'Please submit Question 1 before you can submit this one.  Questions in this assignment are done in order.']);
            $this->submit($this->q1, false)->assertJson(['type' => 'success']);
            $this->submit($this->q3)->assertJson(['type' => 'success']);
            $states = $this->questionsView()['questions'];
            $this->assertFalse($states[$this->q2->id]['throttle']['locked']);
            $this->assertFalse($states[$this->q3->id]['throttle']['locked']);
        }
    }

    #[Test]
    public function mode_b_needs_auto_graded_questions_right_and_skips_open_ended_ones()
    {
        $this->throttle(AssignmentThrottle::SUBMISSIONS, true);
        $this->submit($this->q1, false)->assertJson(['type' => 'success']);
        $this->submit($this->q3)->assertJson(['type' => 'error',
            'message' => 'Please get Question 1 right (or use all of its attempts) before you can submit this one.  Questions in this assignment are done in order.']);
        $this->submit($this->q1)->assertJson(['type' => 'success']);
        //Question 2 is open-ended only, so it doesn't hold up Question 3
        $this->submit($this->q3)->assertJson(['type' => 'success']);
    }

    #[Test]
    public function in_mode_b_running_out_of_attempts_opens_the_next_question()
    {
        $this->throttle(AssignmentThrottle::SUBMISSIONS, true);
        DB::table('assignments')->where('id', $this->assignment->id)->update(['number_of_allowed_attempts' => '1']);
        $this->submit($this->q1, false)->assertJson(['type' => 'success']);
        $this->submit($this->q3)->assertJson(['type' => 'success']);
    }

    #[Test]
    public function in_mode_b_an_attempt_penalty_does_not_keep_a_right_answer_locked()
    {
        $this->throttle(AssignmentThrottle::SUBMISSIONS, true);
        DB::table('assignments')->where('id', $this->assignment->id)
            ->update(['number_of_allowed_attempts' => 'unlimited', 'number_of_allowed_attempts_penalty' => 10]);
        $this->submit($this->q1, false)->assertJson(['type' => 'success']);
        $this->submit($this->q1)->assertJson(['type' => 'success']); //right, but under full points after the penalty
        $this->assertLessThan(10, (float)DB::table('submissions')->where('question_id', $this->q1->id)->value('score'));
        $this->submit($this->q3)->assertJson(['type' => 'success']);
    }

    #[Test]
    public function in_submissions_mode_every_question_can_still_be_seen()
    {
        $this->throttle(AssignmentThrottle::SUBMISSIONS);
        $view = $this->questionsView();
        $this->assertEquals(['type' => 'submissions', 'requires_correct' => false], $view['throttle']);
        $q3 = $view['questions'][$this->q3->id];
        $this->assertTrue($q3['throttle']['locked']);
        $this->assertFalse($q3['throttle']['hidden']);
        $this->assertEquals(1, $q3['throttle']['blocked_by']);
        $this->assertNotNull($q3['qti_json']);
    }

    /************************ Throttled Progress ************************/

    #[Test]
    public function progress_mode_hides_questions_until_the_ones_before_are_done()
    {
        $this->throttle(AssignmentThrottle::PROGRESS);
        $questions = $this->questionsView()['questions'];
        $this->assertFalse($questions[$this->q1->id]['throttle']['locked']);
        $this->assertNotNull($questions[$this->q1->id]['qti_json']);
        foreach ([$this->q2, $this->q3] as $question) {
            $locked = $questions[$question->id];
            $this->assertTrue($locked['throttle']['hidden']);
            $this->assertEquals('Please submit Question 1 to open this one.  Questions in this assignment are done in order.', $locked['throttle']['message']);
            foreach (['qti_json', 'non_technology_html', 'solution_html', 'technology_id'] as $field) {
                $this->assertNull($locked[$field], $field);
            }
            //empty, but in the shape the page reads (it takes their length)
            $this->assertSame('', $locked['technology_iframe']);
            $this->assertSame([], $locked['attachments']);
        }
        $this->submit($this->q1, false)->assertJson(['type' => 'success']);
        $questions = $this->questionsView()['questions'];
        $this->assertFalse($questions[$this->q2->id]['throttle']['locked']);
        $this->assertEquals('<p>Explain</p>', $questions[$this->q2->id]['non_technology_html']);
        $this->assertEquals(2, $questions[$this->q3->id]['throttle']['blocked_by']);
        $this->assertNull($questions[$this->q3->id]['qti_json']);
    }

    #[Test]
    public function progress_mode_also_refuses_locked_submissions()
    {
        $this->throttle(AssignmentThrottle::PROGRESS, true);
        $this->submit($this->q3)->assertJson(['type' => 'error']);
        $this->assertNull(DB::table('submissions')->where('question_id', $this->q3->id)->first());
    }

    #[Test]
    public function the_page_can_get_the_locks_again_after_a_submission()
    {
        $this->throttle(AssignmentThrottle::PROGRESS);
        $url = "/api/assignments/{$this->assignment->id}/throttle-states";
        $states = $this->actingAs($this->student)->getJson($url)->assertJson(['type' => 'success'])->json('states');
        $this->assertTrue($states[$this->q2->id]['hidden']);
        $this->submit($this->q1, false);
        $states = $this->actingAs($this->student)->getJson($url)->json('states');
        $this->assertFalse($states[$this->q2->id]['hidden']);
        $this->assertEquals(2, $states[$this->q3->id]['blocked_by']);
        //nothing for instructors
        $this->actingAs($this->instructor)->getJson($url)->assertJson(['type' => 'success', 'throttle' => null]);
    }

    /************************ who and which questions ************************/

    #[Test]
    public function instructors_are_not_throttled_but_student_view_is()
    {
        $this->throttle(AssignmentThrottle::PROGRESS);
        $this->assertNull($this->questionsView($this->instructor)['throttle']);
        $this->assertNotNull($this->questionsView($this->instructor)['questions'][$this->q3->id]['qti_json']);

        $fake_student = factory(User::class)->create(['role' => 3, 'fake_student' => 1]);
        factory(Enrollment::class)->create(['user_id' => $fake_student->id,
            'section_id' => DB::table('sections')->where('course_id', $this->course->id)->value('id'),
            'course_id' => $this->course->id]);
        $this->assignUserToAssignment($this->assignment->id, 'course', $this->course->id, $fake_student->id);
        $this->assertTrue($this->questionsView($fake_student)['questions'][$this->q3->id]['throttle']['hidden']);
        $this->submit($this->q3, true, $fake_student)->assertJson(['type' => 'error']);
    }

    #[Test]
    public function with_random_sampling_the_order_is_the_students_own_questions()
    {
        DB::table('assignments')->where('id', $this->assignment->id)->update(['number_of_randomized_assessments' => 2]);
        foreach ([$this->q1, $this->q3] as $question) {
            DB::table('randomized_assignment_questions')->insert(['assignment_id' => $this->assignment->id,
                'question_id' => $question->id, 'user_id' => $this->student->id, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->throttle(AssignmentThrottle::SUBMISSIONS);
        $states = AssignmentThrottle::states($this->assignment, $this->student);
        $this->assertEquals([1, 2], [$states[$this->q1->id]['number'], $states[$this->q3->id]['number']]);
        $this->assertArrayNotHasKey($this->q2->id, $states);
        $this->submit($this->q1, false)->assertJson(['type' => 'success']);
        //Question 2 isn't one of this student's, so it doesn't hold up their second question
        $this->submit($this->q3)->assertJson(['type' => 'success']);
    }

    #[Test]
    public function a_delayed_assignment_cannot_require_correct_answers()
    {
        DB::table('assignments')->where('id', $this->assignment->id)->update(['assessment_type' => 'delayed']);
        $this->throttle(AssignmentThrottle::SUBMISSIONS, true);
        //stored before the rule existed: it acts as Mode A, since students don't see whether they're right
        $this->assertFalse(AssignmentThrottle::requiresCorrect($this->assignment));
        $this->submit($this->q1, false);
        $this->assertTrue(AssignmentThrottle::states($this->assignment, $this->student)[$this->q1->id]['done']);
    }
}
