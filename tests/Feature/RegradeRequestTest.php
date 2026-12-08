<?php

namespace Tests\Feature;

use App\Assignment;
use App\Course;
use App\Enrollment;
use App\Grader;
use App\Helpers\StudentAnonymizer;
use App\Mail\ContactGrader;
use App\Mail\RegradeRequestResolved;
use App\Question;
use App\Section;
use App\Traits\Test as TestHelpers;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Contact Grader messages are saved as regrade requests for the regrade request dashboard; the email still goes
 * out.
 */
class RegradeRequestTest extends TestCase
{
    use TestHelpers;

    private $instructor;
    private $course;
    private $section;
    private $student;
    private $grader;
    private $assignment;
    private $question;
    private $question_2;

    public function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->instructor = factory(User::class)->create();
        $this->course = factory(Course::class)->create(['user_id' => $this->instructor->id]);
        $this->section = factory(Section::class)->create(['course_id' => $this->course->id]);
        $this->student = factory(User::class)->create(['role' => 3, 'first_name' => 'Valentine', 'last_name' => 'Lee']);
        factory(Enrollment::class)->create([
            'user_id' => $this->student->id,
            'section_id' => $this->section->id,
            'course_id' => $this->course->id]);
        $this->grader = $this->graderOf($this->section);
        $this->assignment = factory(Assignment::class)->create([
            'course_id' => $this->course->id,
            'name' => 'Chapter 6',
            'graders_can_see_student_names' => 1]);
        $this->question = factory(Question::class)->create(['technology' => 'text', 'technology_iframe' => '']);
        $this->question_2 = factory(Question::class)->create(['technology' => 'text', 'technology_iframe' => '']);
        foreach ([$this->question, $this->question_2] as $order => $question) {
            DB::table('assignment_question')->insert([
                'assignment_id' => $this->assignment->id,
                'question_id' => $question->id,
                'open_ended_submission_type' => 'file',
                'order' => $order + 1,
                'points' => 10]);
        }
        $this->assignUserToAssignment($this->assignment->id, 'course', $this->course->id, $this->student->id);
    }

    private function graderOf(Section $section): User
    {
        $grader = factory(User::class)->create(['role' => 4]);
        Grader::create(['user_id' => $grader->id, 'section_id' => $section->id]);
        return $grader;
    }

    private function contactGrader(?Question $question = null, ?User $student = null)
    {
        $data = [
            'subject' => 'Chem 110B Chapter 6, Question #1',
            'text' => 'I think my answer for part b is correct.',
            'type' => 'contact_grader',
            'extraParams' => ['question_id' => ($question ?? $this->question)->id, 'assignment_id' => $this->assignment->id],
            'to_user_id' => $this->grader->id];
        return $this->actingAs($student ?? $this->student)->postJson('/api/email/send', $data);
    }

    private function requests()
    {
        return DB::table('regrade_requests')->get();
    }

    private function dashboard(User $user)
    {
        return $this->actingAs($user)->getJson("/api/regrade-requests/course/{$this->course->id}");
    }

    /************************ saving requests ************************/

    #[Test]
    public function a_regrade_request_is_saved_and_the_email_still_goes_out()
    {
        $this->contactGrader()
            ->assertJson(['type' => 'success', 'message' => 'Thank you for your message!  Please expect a response within 1 business day.']);
        $requests = $this->requests();
        $this->assertCount(1, $requests);
        $request = $requests->first();
        $this->assertEquals('open', $request->status);
        $this->assertEquals($this->student->id, $request->user_id);
        $this->assertEquals($this->grader->id, $request->to_user_id);
        $this->assertEquals($this->assignment->id, $request->assignment_id);
        $this->assertEquals($this->question->id, $request->question_id);
        $this->assertEquals('I think my answer for part b is correct.', $request->message);
        Mail::assertSent(ContactGrader::class, function ($mail) {
            return $mail->hasTo($this->grader->email)
                && $mail->subject === 'Chem 110B Chapter 6, Question #1';
        });
    }

    #[Test]
    public function writing_again_about_the_same_question_adds_to_the_conversation()
    {
        $this->contactGrader()->assertJson(['type' => 'success']);
        $this->contactGrader()->assertJson([
            'type' => 'success',
            'message' => 'Thank you for your message!  Please expect a response within 1 business day.']);
        $this->assertCount(1, $this->requests());
        $this->assertEquals(2, DB::table('regrade_request_messages')->count());
        Mail::assertSent(ContactGrader::class, 2);

        //another question starts its own conversation
        $this->contactGrader($this->question_2)->assertJson(['type' => 'success']);
        $this->assertCount(2, $this->requests());
    }

    #[Test]
    public function writing_again_after_a_request_is_resolved_opens_it_again()
    {
        $id = $this->sentRequestId();
        $this->resolve($this->grader, $id, 'Added 2 points.');
        $this->contactGrader()->assertJson(['type' => 'success']);
        $this->assertCount(1, $this->requests());
        $request = $this->requests()->first();
        $this->assertEquals('open', $request->status);
        $this->assertNull($request->resolved_at);
        $this->assertNull($request->resolved_by_user_id);
        $this->assertEquals(['student', 'grader', 'student'],
            DB::table('regrade_request_messages')->orderBy('id')->pluck('author_role')->all());
    }

    #[Test]
    public function nothing_is_saved_if_the_email_cannot_be_sent()
    {
        Mail::shouldReceive('to')->andThrow(new \Exception('mail server down'));
        $this->contactGrader()->assertJson([
            'type' => 'error',
            'message' => 'There was an error sending the email.  Please try again.']);
        $this->assertCount(0, $this->requests());
    }

    #[Test]
    public function a_student_cannot_send_a_request_to_someone_who_is_not_their_grader()
    {
        $other_course = factory(Course::class)->create(['user_id' => factory(User::class)->create()->id]);
        $outside_grader = $this->graderOf(factory(Section::class)->create(['course_id' => $other_course->id]));
        $this->actingAs($this->student)->postJson('/api/email/send', [
            'subject' => 'Regrade',
            'text' => 'Please look again.',
            'type' => 'contact_grader',
            'extraParams' => ['question_id' => $this->question->id, 'assignment_id' => $this->assignment->id],
            'to_user_id' => $outside_grader->id])
            ->assertJson(['type' => 'error', 'message' => 'You are not allowed to send that person an email.']);
        $this->assertCount(0, $this->requests());
    }

    /************************ who sees the requests ************************/

    #[Test]
    public function the_instructor_sees_the_courses_requests_with_a_link_to_the_open_grader()
    {
        $this->contactGrader();
        $this->contactGrader($this->question_2);
        $requests = $this->dashboard($this->instructor)->assertJson(['type' => 'success'])->json('regrade_requests');
        $this->assertCount(2, $requests);
        $request = collect($requests)->firstWhere('question_number', 1);
        $this->assertEquals('Valentine Lee', $request['student_name']);
        $this->assertEquals('Chapter 6', $request['assignment_name']);
        $this->assertEquals('open', $request['status']);
        $this->assertEquals("{$this->grader->first_name} {$this->grader->last_name}", $request['sent_to']);
        $this->assertEquals("/assignments/{$this->assignment->id}/grading/{$this->question->id}/{$this->student->id}", $request['open_grader_url']);
    }

    #[Test]
    public function a_co_instructor_sees_the_requests()
    {
        $co_instructor = factory(User::class)->create();
        DB::table('co_instructors')->insert([
            'course_id' => $this->course->id,
            'user_id' => $co_instructor->id,
            'status' => 'accepted',
            'created_at' => now(),
            'updated_at' => now()]);
        $this->contactGrader();
        $this->assertCount(1, $this->dashboard($co_instructor)->assertJson(['type' => 'success'])->json('regrade_requests'));
    }

    #[Test]
    public function every_grader_of_the_course_sees_the_requests_not_just_the_one_it_was_sent_to()
    {
        $other_section_grader = $this->graderOf(factory(Section::class)->create(['course_id' => $this->course->id]));
        $this->contactGrader();
        foreach ([$this->grader, $other_section_grader] as $grader) {
            $requests = $this->dashboard($grader)->assertJson(['type' => 'success'])->json('regrade_requests');
            $this->assertCount(1, $requests);
            $this->assertEquals('Valentine Lee', $requests[0]['student_name']);
        }
    }

    #[Test]
    public function graders_see_the_open_graders_stand_in_name_on_assignments_that_hide_names()
    {
        $this->assignment->graders_can_see_student_names = 0;
        $this->assignment->save();
        $this->contactGrader();
        $stand_in = StudentAnonymizer::fullName($this->assignment->id, $this->student->id);
        $this->assertNotEquals('Valentine Lee', $stand_in);
        $this->assertEquals($stand_in, $this->dashboard($this->grader)->json('regrade_requests.0.student_name'));
        $this->assertTrue($this->dashboard($this->grader)->json('regrade_requests.0.student_name_is_stand_in'));
        //instructors always see names
        $this->assertEquals('Valentine Lee', $this->dashboard($this->instructor)->json('regrade_requests.0.student_name'));
        $this->assertFalse($this->dashboard($this->instructor)->json('regrade_requests.0.student_name_is_stand_in'));
    }

    #[Test]
    public function the_graders_email_hides_the_student_on_assignments_that_hide_names()
    {
        $this->assignment->graders_can_see_student_names = 0;
        $this->assignment->save();
        $this->contactGrader()->assertJson(['type' => 'success']);
        $stand_in = StudentAnonymizer::fullName($this->assignment->id, $this->student->id);
        Mail::assertSent(ContactGrader::class, function ($mail) use ($stand_in) {
            $mail->build();
            return $mail->hasTo($this->grader->email)
                && $mail->anonymous
                && $mail->viewData['name'] === $stand_in
                && empty($mail->replyTo);
        });
    }

    #[Test]
    public function the_graders_email_names_the_student_when_names_are_shown_but_still_has_no_reply_to()
    {
        $this->contactGrader()->assertJson(['type' => 'success']);
        Mail::assertSent(ContactGrader::class, function ($mail) {
            $mail->build();
            return !$mail->anonymous
                && $mail->viewData['name'] === 'Valentine Lee'
                && empty($mail->replyTo);
        });
    }

    #[Test]
    public function a_grader_blocked_from_an_assignment_does_not_see_its_requests()
    {
        $this->contactGrader();
        DB::table('assignment_grader_access')->insert([
            'assignment_id' => $this->assignment->id,
            'user_id' => $this->grader->id,
            'access_level' => 0,
            'created_at' => now(),
            'updated_at' => now()]);
        $this->assertCount(0, $this->dashboard($this->grader)->assertJson(['type' => 'success'])->json('regrade_requests'));
    }

    #[Test]
    public function students_and_people_outside_the_course_cannot_see_the_requests()
    {
        $this->contactGrader();
        $other_instructor = factory(User::class)->create();
        foreach ([$this->student, $other_instructor] as $user) {
            $this->dashboard($user)->assertJson([
                'type' => 'error',
                'message' => 'You are not allowed to view the requests for this course.']);
        }
    }

    #[Test]
    public function requests_from_another_course_are_not_included()
    {
        $this->contactGrader();
        $other_instructor = factory(User::class)->create();
        $other_course = factory(Course::class)->create(['user_id' => $other_instructor->id]);
        $this->assertCount(0, $this->actingAs($other_instructor)
            ->getJson("/api/regrade-requests/course/$other_course->id")
            ->assertJson(['type' => 'success'])->json('regrade_requests'));
    }

    /************************ resolving ************************/

    private function sentRequestId(): int
    {
        $this->contactGrader()->assertJson(['type' => 'success']);
        return (int)DB::table('regrade_requests')->latest('id')->value('id');
    }

    private function resolve(User $user, int $id, ?string $reply = null)
    {
        return $this->actingAs($user)->patchJson("/api/regrade-requests/$id/resolve", ['response' => $reply]);
    }

    #[Test]
    public function a_grader_can_resolve_a_request_with_a_reply_and_the_student_is_emailed()
    {
        $id = $this->sentRequestId();
        $this->resolve($this->grader, $id, 'You are right; I added 2 points.')
            ->assertJson(['type' => 'success', 'message' => 'The request has been resolved and the student has been emailed.']);
        $request = DB::table('regrade_requests')->find($id);
        $this->assertEquals('resolved', $request->status);
        $this->assertEquals('You are right; I added 2 points.', $request->response);
        $this->assertEquals($this->grader->id, $request->resolved_by_user_id);
        $this->assertNotNull($request->resolved_at);
        Mail::assertQueued(RegradeRequestResolved::class, function ($mail) {
            return $mail->hasTo($this->student->email)
                && $mail->reply === 'You are right; I added 2 points.'
                && $mail->question_number === 1
                && str_ends_with($mail->link, "/assignments/{$this->assignment->id}/questions/view/{$this->question->id}");
        });
    }

    #[Test]
    public function in_an_lms_course_the_email_has_no_link_and_says_to_open_the_assignment_from_the_course()
    {
        $this->course->update(['lms' => 1]);
        $id = $this->sentRequestId();
        $this->resolve($this->grader, $id, 'Added 2 points.')->assertJson(['type' => 'success']);
        Mail::assertQueued(RegradeRequestResolved::class, function ($mail) {
            return $mail->link === '';
        });
        $html = (new RegradeRequestResolved('Valentine', 'Chapter 6', 1, 'Added 2 points.', ''))->build()->render();
        $this->assertStringContainsString('when you open', $html);
        $this->assertStringNotContainsString('href=""', $html);
    }

    #[Test]
    public function the_students_email_says_their_request_was_answered()
    {
        $mail = (new RegradeRequestResolved('Valentine', 'Chapter 6', 1, 'Added 2 points.', 'https://adapt.test/requests'))->build();
        $this->assertEquals('Your grader answered your message: Chapter 6, Question #1', $mail->subject);
        $this->assertTrue($mail->hasFrom('adapt@noreply.libretexts.org', 'ADAPT'));
        $this->assertEmpty($mail->replyTo);
        $html = $mail->render();
        $this->assertStringContainsString('Your Grader Answered', $html);
        $this->assertStringContainsString('Your message about <strong>Question #1</strong>', $html);
        $this->assertStringContainsString('Added 2 points.', $html);
    }

    #[Test]
    public function the_reply_is_optional()
    {
        $id = $this->sentRequestId();
        $this->resolve($this->instructor, $id)->assertJson(['type' => 'success']);
        $this->assertNull(DB::table('regrade_requests')->find($id)->response);
        Mail::assertQueued(RegradeRequestResolved::class);
    }

    #[Test]
    public function the_resolved_email_does_not_say_who_resolved_it()
    {
        $id = $this->sentRequestId();
        $this->resolve($this->grader, $id, 'Looks right to me.');
        Mail::assertQueued(RegradeRequestResolved::class, function ($mail) {
            $html = $mail->render();
            return !str_contains($html, $this->grader->first_name) && !str_contains($html, $this->grader->last_name)
                && str_contains($html, 'Looks right to me.');
        });
    }

    #[Test]
    public function a_request_cannot_be_resolved_twice()
    {
        $id = $this->sentRequestId();
        $this->resolve($this->grader, $id)->assertJson(['type' => 'success']);
        $this->resolve($this->instructor, $id)->assertJson(['type' => 'error', 'message' => 'This request has already been resolved.']);
        Mail::assertQueued(RegradeRequestResolved::class, 1);
    }

    #[Test]
    public function people_who_cannot_grade_the_assignment_cannot_resolve_its_requests()
    {
        $id = $this->sentRequestId();
        $blocked_grader = $this->graderOf($this->section);
        DB::table('assignment_grader_access')->insert([
            'assignment_id' => $this->assignment->id,
            'user_id' => $blocked_grader->id,
            'access_level' => 0,
            'created_at' => now(),
            'updated_at' => now()]);
        foreach ([$this->student, $blocked_grader, factory(User::class)->create()] as $user) {
            $this->resolve($user, $id)->assertJson(['type' => 'error', 'message' => 'You are not allowed to resolve this request.']);
        }
        $this->assertEquals('open', DB::table('regrade_requests')->find($id)->status);
        Mail::assertNotQueued(RegradeRequestResolved::class);
    }

    #[Test]
    public function the_dashboard_shows_who_resolved_it_and_the_reply()
    {
        $id = $this->sentRequestId();
        $this->resolve($this->grader, $id, 'Added 2 points.');
        $request = $this->dashboard($this->instructor)->json('regrade_requests.0');
        $this->assertEquals('resolved', $request['status']);
        $this->assertEquals('Added 2 points.', $request['response']);
        $this->assertEquals("{$this->grader->first_name} {$this->grader->last_name}", $request['resolved_by']);
    }

    /************************ reopening ************************/

    #[Test]
    public function a_resolved_request_can_be_reopened_keeping_the_reply()
    {
        $id = $this->sentRequestId();
        $this->resolve($this->grader, $id, 'Added 2 points.');
        $this->actingAs($this->instructor)->patchJson("/api/regrade-requests/$id/reopen")
            ->assertJson(['type' => 'success', 'message' => 'The request has been reopened.']);
        $request = DB::table('regrade_requests')->find($id);
        $this->assertEquals('open', $request->status);
        $this->assertNull($request->resolved_by_user_id);
        $this->assertNull($request->resolved_at);
        $this->assertEquals('Added 2 points.', $request->response);
    }

    #[Test]
    public function a_reopened_request_still_shows_the_reply_already_sent_to_the_student_and_the_grader()
    {
        $id = $this->sentRequestId();
        $this->resolve($this->grader, $id, 'Added 2 points.');
        $this->actingAs($this->instructor)->patchJson("/api/regrade-requests/$id/reopen")->assertJson(['type' => 'success']);

        $for_student = $this->actingAs($this->student)
            ->getJson("/api/regrade-requests/mine/assignment/{$this->assignment->id}/question/{$this->question->id}")
            ->json('regrade_requests');
        $this->assertEquals('open', $for_student[0]['status']);
        $this->assertEquals('Added 2 points.', $for_student[0]['response']);

        $for_grader = $this->actingAs($this->grader)
            ->getJson("/api/regrade-requests/assignment/{$this->assignment->id}/question/{$this->question->id}/student/{$this->student->id}")
            ->json('regrade_requests');
        $this->assertEquals('open', $for_grader[0]['status']);
        $this->assertEquals('Added 2 points.', $for_grader[0]['response']);
    }

    #[Test]
    public function a_request_cannot_be_reopened_if_the_student_has_another_open_one_from_before_conversations()
    {
        $id = $this->sentRequestId();
        $this->resolve($this->grader, $id);
        $this->legacyRequest('open');
        $this->actingAs($this->instructor)->patchJson("/api/regrade-requests/$id/reopen")
            ->assertJson(['type' => 'error', 'message' => 'The student already has another open request for this question.']);
    }

    /**
     * A second request about the same question, as Contact Grader made them before conversations.
     */
    private function legacyRequest(string $status, ?string $response = null): int
    {
        $id = DB::table('regrade_requests')->insertGetId([
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id,
            'user_id' => $this->student->id,
            'to_user_id' => $this->grader->id,
            'subject' => 'Chem 110B Chapter 6, Question #1',
            'message' => 'An older message.',
            'status' => $status,
            'response' => $response,
            'resolved_by_user_id' => $status === 'resolved' ? $this->grader->id : null,
            'resolved_at' => $status === 'resolved' ? now()->subDay() : null,
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2)]);
        DB::table('regrade_request_messages')->insert([
            'regrade_request_id' => $id,
            'user_id' => $this->student->id,
            'author_role' => 'student',
            'message' => 'An older message.',
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2)]);
        return $id;
    }

    #[Test]
    public function a_student_cannot_reopen_a_request()
    {
        $id = $this->sentRequestId();
        $this->resolve($this->grader, $id);
        $this->actingAs($this->student)->patchJson("/api/regrade-requests/$id/reopen")
            ->assertJson(['type' => 'error', 'message' => 'You are not allowed to resolve this request.']);
    }

    /************************ cleanup ************************/

    #[Test]
    public function unenrolling_a_student_removes_their_requests_but_not_their_classmates()
    {
        $this->contactGrader();
        $classmate = factory(User::class)->create(['role' => 3]);
        factory(Enrollment::class)->create([
            'user_id' => $classmate->id,
            'section_id' => $this->section->id,
            'course_id' => $this->course->id]);
        $this->contactGrader(null, $classmate)->assertJson(['type' => 'success']);
        $this->assertCount(2, $this->requests());

        $this->actingAs($this->instructor)
            ->deleteJson("/api/enrollments/{$this->section->id}/{$this->student->id}",
                ['confirmation' => "{$this->student->first_name} {$this->student->last_name}"])
            ->assertJson(['type' => 'success']);
        $requests = $this->requests();
        $this->assertCount(1, $requests);
        $this->assertEquals($classmate->id, $requests->first()->user_id);
    }

    #[Test]
    public function deleting_the_assignment_removes_its_requests()
    {
        \Illuminate\Support\Facades\Storage::fake('s3'); //the assignment's files are removed from S3 too
        $this->contactGrader();
        $this->contactGrader($this->question_2);
        $this->actingAs($this->instructor)
            ->deleteJson("/api/assignments/{$this->assignment->id}")
            ->assertJson(['type' => 'success']);
        $this->assertCount(0, $this->requests());
        $this->assertDatabaseMissing('assignments', ['id' => $this->assignment->id]);
    }

    #[Test]
    public function removing_a_question_from_the_assignment_removes_its_requests()
    {
        $this->contactGrader();
        $this->contactGrader($this->question_2);
        $this->actingAs($this->instructor)
            ->deleteJson("/api/assignments/{$this->assignment->id}/questions/{$this->question->id}")
            ->assertJson(['type' => 'info']);
        $requests = $this->requests();
        $this->assertCount(1, $requests);
        $this->assertEquals($this->question_2->id, $requests->first()->question_id);
    }

    /************************ the student's own requests ************************/

    private function mine(User $user)
    {
        return $this->actingAs($user)->getJson("/api/regrade-requests/mine/course/{$this->course->id}");
    }

    #[Test]
    public function a_student_sees_their_own_requests_with_status_and_reply_but_not_who_resolved_them()
    {
        $id = $this->sentRequestId();
        $this->contactGrader($this->question_2);
        $this->resolve($this->grader, $id, 'Added 2 points.');
        $requests = collect($this->mine($this->student)->assertJson(['type' => 'success'])->json('regrade_requests'));
        $this->assertCount(2, $requests);
        $resolved = $requests->firstWhere('id', $id);
        $this->assertEquals('resolved', $resolved['status']);
        $this->assertEquals('Added 2 points.', $resolved['response']);
        $this->assertEquals('Chapter 6', $resolved['assignment_name']);
        $this->assertEquals(1, $resolved['question_number']);
        $this->assertEquals("/assignments/{$this->assignment->id}/questions/view/{$this->question->id}", $resolved['question_url']);
        $this->assertArrayNotHasKey('resolved_by', $resolved);
        $this->assertArrayNotHasKey('resolved_by_user_id', $resolved);
        $this->assertArrayNotHasKey('to_user_id', $resolved);
    }

    /************************ in the open grader ************************/

    private function forStudent(User $user, ?User $student = null, ?Question $question = null)
    {
        $student = $student ?? $this->student;
        $question = $question ?? $this->question;
        return $this->actingAs($user)
            ->getJson("/api/regrade-requests/assignment/{$this->assignment->id}/question/$question->id/student/$student->id");
    }

    #[Test]
    public function in_the_open_grader_a_grader_sees_the_students_messages_about_that_question_and_who_resolved_them()
    {
        //two requests about the question, as Contact Grader made them before conversations; writing again adds to the open one
        $this->legacyRequest('resolved', 'Added 2 points.');
        $this->legacyRequest('open');
        $this->contactGrader()->assertJson(['type' => 'success']);
        $this->contactGrader($this->question_2);

        $messages = $this->forStudent($this->grader)->assertJson(['type' => 'success'])->json('regrade_requests');
        $this->assertCount(2, $messages);
        $this->assertEquals('open', $messages[0]['status']);
        $this->assertEquals('resolved', $messages[1]['status']);
        $this->assertEquals('Added 2 points.', $messages[1]['response']);
        $this->assertEquals("{$this->grader->first_name} {$this->grader->last_name}", $messages[1]['resolved_by']);
        $this->assertCount(2, $this->forStudent($this->instructor)->json('regrade_requests'));
    }

    #[Test]
    public function in_the_open_grader_another_students_messages_are_not_included()
    {
        $this->contactGrader();
        $classmate = factory(User::class)->create(['role' => 3]);
        factory(Enrollment::class)->create([
            'user_id' => $classmate->id,
            'section_id' => $this->section->id,
            'course_id' => $this->course->id]);
        $this->assertCount(0, $this->forStudent($this->grader, $classmate)->assertJson(['type' => 'success'])->json('regrade_requests'));
    }

    #[Test]
    public function in_the_open_grader_only_people_who_can_grade_the_assignment_see_the_messages()
    {
        $this->contactGrader();
        $this->forStudent($this->student)
            ->assertJson(['type' => 'error', 'message' => 'You are not allowed to view the requests for this assignment.']);
        DB::table('assignment_grader_access')->insert([
            'assignment_id' => $this->assignment->id,
            'user_id' => $this->grader->id,
            'access_level' => 0,
            'created_at' => now(),
            'updated_at' => now()]);
        $this->forStudent($this->grader)
            ->assertJson(['type' => 'error', 'message' => 'You are not allowed to view the requests for this assignment.']);
    }

    #[Test]
    public function in_the_open_grader_each_question_shows_how_many_open_requests_it_has()
    {
        $classmate = factory(User::class)->create(['role' => 3]);
        factory(Enrollment::class)->create([
            'user_id' => $classmate->id,
            'section_id' => $this->section->id,
            'course_id' => $this->course->id]);
        $this->contactGrader($this->question_2);
        $this->contactGrader($this->question_2, $classmate);
        $resolved_id = $this->sentRequestId();
        $this->resolve($this->grader, $resolved_id);

        $counts = $this->actingAs($this->grader)
            ->getJson("/api/regrade-requests/assignment/{$this->assignment->id}/open-counts")
            ->assertJson(['type' => 'success'])
            ->json('open_counts');
        $this->assertEquals([['question_id' => $this->question_2->id, 'question_number' => 2, 'open_count' => 2]], $counts);
    }

    #[Test]
    public function only_people_who_can_grade_the_assignment_see_the_open_counts()
    {
        $this->contactGrader();
        $this->actingAs($this->student)
            ->getJson("/api/regrade-requests/assignment/{$this->assignment->id}/open-counts")
            ->assertJson(['type' => 'error', 'message' => 'You are not allowed to view the requests for this assignment.']);
    }

    /************************ the open grader's list of open requests ************************/

    private function openRequests(User $user)
    {
        return $this->actingAs($user)->getJson("/api/regrade-requests/assignment/{$this->assignment->id}/open");
    }

    private function enrolledIn(Section $section, array $attributes = []): User
    {
        $student = factory(User::class)->create(array_merge(['role' => 3], $attributes));
        factory(Enrollment::class)->create([
            'user_id' => $student->id,
            'section_id' => $section->id,
            'course_id' => $this->course->id]);
        $this->assignUserToAssignment($this->assignment->id, 'course', $this->course->id, $student->id);
        return $student;
    }

    #[Test]
    public function the_open_grader_lists_each_open_request_in_question_order()
    {
        $classmate = $this->enrolledIn($this->section, ['first_name' => 'Aki', 'last_name' => 'Mori']);
        $this->contactGrader($this->question_2)->assertJson(['type' => 'success']);
        $this->contactGrader($this->question_2, $classmate)->assertJson(['type' => 'success']);
        $this->contactGrader($this->question)->assertJson(['type' => 'success']);
        //answered, so not listed
        $answered = $this->enrolledIn($this->section);
        $this->contactGrader($this->question, $answered)->assertJson(['type' => 'success']);
        $this->resolve($this->grader, (int)DB::table('regrade_requests')->where('user_id', $answered->id)->value('id'));

        $response = $this->openRequests($this->instructor)->assertJson(['type' => 'success']);
        $rows = collect($response->json('open_requests'))
            ->map(fn($row) => [$row['question_number'], $row['student_name'], $row['message']])
            ->all();
        $this->assertEquals([
            [1, 'Valentine Lee', 'I think my answer for part b is correct.'],
            [2, 'Valentine Lee', 'I think my answer for part b is correct.'],
            [2, 'Aki Mori', 'I think my answer for part b is correct.']], $rows);
        $first = $response->json('open_requests')[0];
        $this->assertEquals($this->question->id, $first['question_id']);
        $this->assertEquals($this->student->id, $first['student_user_id']);
        $this->assertNotEmpty($first['created_at_formatted']);
    }

    #[Test]
    public function a_grader_only_sees_requests_from_students_they_grade()
    {
        $other_section = factory(Section::class)->create(['course_id' => $this->course->id]);
        $other_student = $this->enrolledIn($other_section);
        $other_grader = $this->graderOf($other_section); //someone else grades that section
        $this->contactGrader($this->question)->assertJson(['type' => 'success']);
        //the other section's student writes to their own grader
        $this->actingAs($other_student)->postJson('/api/email/send', [
            'subject' => 'Chem 110B Chapter 6, Question #1',
            'text' => 'Please look at part c.',
            'type' => 'contact_grader',
            'extraParams' => ['question_id' => $this->question->id, 'assignment_id' => $this->assignment->id],
            'to_user_id' => $other_grader->id])->assertJson(['type' => 'success']);

        $grader_sees = collect($this->openRequests($this->grader)->assertJson(['type' => 'success'])->json('open_requests'))
            ->pluck('student_user_id')->all();
        $this->assertEquals([$this->student->id], $grader_sees);
        $instructor_sees = collect($this->openRequests($this->instructor)->json('open_requests'))
            ->pluck('student_user_id')->sort()->values()->all();
        $expected = [$this->student->id, $other_student->id];
        sort($expected);
        $this->assertEquals($expected, $instructor_sees);
    }

    #[Test]
    public function a_grader_who_cant_see_names_gets_the_open_graders_stand_in_names()
    {
        $this->assignment->graders_can_see_student_names = 0;
        $this->assignment->save();
        $this->contactGrader($this->question)->assertJson(['type' => 'success']);
        $listed_name = $this->openRequests($this->grader)->json('open_requests')[0]['student_name'];
        $this->assertNotEquals('Valentine Lee', $listed_name);
        $this->assertEquals(\App\Helpers\StudentAnonymizer::fullName($this->assignment->id, $this->student->id), $listed_name);
        //the instructor still sees the real name
        $this->assertEquals('Valentine Lee', $this->openRequests($this->instructor)->json('open_requests')[0]['student_name']);
    }

    #[Test]
    public function students_cannot_see_the_open_graders_list()
    {
        $this->contactGrader()->assertJson(['type' => 'success']);
        $this->openRequests($this->student)
            ->assertJson(['type' => 'error', 'message' => 'You are not allowed to view the requests for this assignment.']);
    }

    /************************ on the question page ************************/

    private function mineForQuestion(User $user, ?Question $question = null)
    {
        $question = $question ?? $this->question;
        return $this->actingAs($user)->getJson("/api/regrade-requests/mine/assignment/{$this->assignment->id}/question/$question->id");
    }

    #[Test]
    public function on_a_question_page_a_student_sees_only_their_messages_about_that_question()
    {
        //two requests about the question, as Contact Grader made them before conversations; writing again adds to the open one
        $this->legacyRequest('resolved', 'Added 2 points.');
        $this->legacyRequest('open');
        $this->contactGrader($this->question_2);
        $this->contactGrader()->assertJson(['type' => 'success']);

        $messages = $this->mineForQuestion($this->student)->assertJson(['type' => 'success'])->json('regrade_requests');
        $this->assertCount(2, $messages);
        $this->assertEquals('open', $messages[0]['status']);
        $this->assertEquals('resolved', $messages[1]['status']);
        $this->assertEquals('Added 2 points.', $messages[1]['response']);
        $this->assertArrayNotHasKey('resolved_by', $messages[1]);
        $this->assertArrayNotHasKey('resolved_by_user_id', $messages[1]);
        $this->assertCount(1, $this->mineForQuestion($this->student, $this->question_2)->json('regrade_requests'));
    }

    #[Test]
    public function on_a_question_page_a_student_does_not_see_a_classmates_messages()
    {
        $this->contactGrader();
        $classmate = factory(User::class)->create(['role' => 3]);
        factory(Enrollment::class)->create([
            'user_id' => $classmate->id,
            'section_id' => $this->section->id,
            'course_id' => $this->course->id]);
        $this->assertCount(0, $this->mineForQuestion($classmate)->assertJson(['type' => 'success'])->json('regrade_requests'));
    }

    #[Test]
    public function only_enrolled_students_can_see_their_messages_on_a_question_page()
    {
        $this->mineForQuestion(factory(User::class)->create(['role' => 3]))
            ->assertJson(['type' => 'error', 'message' => 'You are not enrolled in this course.']);
    }

    #[Test]
    public function a_student_does_not_see_other_students_requests()
    {
        $this->contactGrader();
        $classmate = factory(User::class)->create(['role' => 3]);
        factory(Enrollment::class)->create([
            'user_id' => $classmate->id,
            'section_id' => $this->section->id,
            'course_id' => $this->course->id]);
        $this->assertCount(0, $this->mine($classmate)->assertJson(['type' => 'success'])->json('regrade_requests'));
    }

    #[Test]
    public function only_enrolled_students_can_see_their_requests()
    {
        $this->mine(factory(User::class)->create(['role' => 3]))
            ->assertJson(['type' => 'error', 'message' => 'You are not enrolled in this course.']);
    }
}
