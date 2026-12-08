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
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A regrade request is a conversation: the grader can reply without resolving, the student can reply (which opens
 * it again), and either can attach a file.
 */
class RegradeConversationTest extends TestCase
{
    use TestHelpers;

    private $instructor;
    private $course;
    private $section;
    private $student;
    private $classmate;
    private $grader;
    private $assignment;
    private $question;

    public function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('s3');
        $this->instructor = factory(User::class)->create();
        $this->course = factory(Course::class)->create(['user_id' => $this->instructor->id]);
        $this->section = factory(Section::class)->create(['course_id' => $this->course->id]);
        $this->student = $this->enrolled(['first_name' => 'Valentine', 'last_name' => 'Lee']);
        $this->classmate = $this->enrolled();
        $this->grader = factory(User::class)->create(['role' => 4, 'first_name' => 'Gary', 'last_name' => 'Grader']);
        Grader::create(['user_id' => $this->grader->id, 'section_id' => $this->section->id]);
        $this->assignment = factory(Assignment::class)->create([
            'course_id' => $this->course->id,
            'name' => 'Chapter 6',
            'graders_can_see_student_names' => 1]);
        $this->question = factory(Question::class)->create(['technology' => 'text', 'technology_iframe' => '']);
        DB::table('assignment_question')->insert([
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->question->id,
            'open_ended_submission_type' => 'file',
            'order' => 1,
            'points' => 10]);
        $this->assignUserToAssignment($this->assignment->id, 'course', $this->course->id, $this->student->id);
    }

    private function enrolled(array $attributes = []): User
    {
        $student = factory(User::class)->create(array_merge(['role' => 3], $attributes));
        factory(Enrollment::class)->create([
            'user_id' => $student->id,
            'section_id' => $this->section->id,
            'course_id' => $this->course->id]);
        return $student;
    }

    private function startConversation(): int
    {
        $this->actingAs($this->student)->postJson('/api/email/send', [
            'subject' => 'Chem 110B Chapter 6, Question #1',
            'text' => 'I think my answer for part b is correct.',
            'type' => 'contact_grader',
            'extraParams' => ['question_id' => $this->question->id, 'assignment_id' => $this->assignment->id],
            'to_user_id' => $this->grader->id])->assertJson(['type' => 'success']);
        return (int)DB::table('regrade_requests')->latest('id')->value('id');
    }

    private function reply(User $user, int $id, array $data)
    {
        return $this->actingAs($user)->postJson("/api/regrade-requests/$id/messages", $data);
    }

    private function request(int $id)
    {
        return DB::table('regrade_requests')->find($id);
    }

    private function messages(int $id)
    {
        return DB::table('regrade_request_messages')->where('regrade_request_id', $id)->orderBy('id')->get();
    }

    private function upload(string $name = 'markup.pdf', int $kilobytes = 20, ?int $assignment_id = null): array
    {
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $key = 'regrade-requests/' . ($assignment_id ?? $this->assignment->id) . '/' . md5(uniqid('', true)) . ".$extension";
        Storage::disk('s3')->put($key, str_repeat('x', $kilobytes * 1024));
        return ['s3_key' => $key, 'filename' => $name];
    }

    private function mineForQuestion(User $user)
    {
        return $this->actingAs($user)
            ->getJson("/api/regrade-requests/mine/assignment/{$this->assignment->id}/question/{$this->question->id}");
    }

    private function forStudent(User $user)
    {
        return $this->actingAs($user)
            ->getJson("/api/regrade-requests/assignment/{$this->assignment->id}/question/{$this->question->id}/student/{$this->student->id}");
    }

    /************************ the first message ************************/

    #[Test]
    public function contact_grader_starts_a_conversation_with_the_students_message()
    {
        $id = $this->startConversation();
        $messages = $this->messages($id);
        $this->assertCount(1, $messages);
        $this->assertEquals('student', $messages[0]->author_role);
        $this->assertEquals($this->student->id, $messages[0]->user_id);
        $this->assertEquals('I think my answer for part b is correct.', $messages[0]->message);
    }

    private function contactGrader(array $data)
    {
        return $this->actingAs($this->student)->postJson('/api/email/send', array_merge([
            'subject' => 'Chem 110B Chapter 6, Question #1',
            'text' => 'I think my answer for part b is correct.',
            'type' => 'contact_grader',
            'extraParams' => ['question_id' => $this->question->id, 'assignment_id' => $this->assignment->id],
            'to_user_id' => $this->grader->id], $data));
    }

    #[Test]
    public function contact_grader_can_include_a_file()
    {
        $this->contactGrader(['attachment' => $this->upload('my work.pdf')])->assertJson(['type' => 'success']);
        $message = DB::table('regrade_request_messages')->first();
        $this->assertEquals('I think my answer for part b is correct.', $message->message);
        $this->assertEquals('my work.pdf', $message->attachment_filename);
        Mail::assertSent(ContactGrader::class, function ($mail) {
            return str_contains($mail->text, '(Attached file: my work.pdf.');
        });
        $this->actingAs($this->grader)->getJson("/api/regrade-requests/messages/$message->id/attachment")
            ->assertJson(['type' => 'success']);
    }

    #[Test]
    public function contact_grader_can_send_just_a_file_but_not_nothing()
    {
        $this->contactGrader(['text' => '', 'attachment' => $this->upload('work.png')])->assertJson(['type' => 'success']);
        $this->assertNull(DB::table('regrade_request_messages')->value('message'));
        $this->contactGrader(['text' => ''])->assertStatus(422)->assertJsonValidationErrors('text');
    }

    #[Test]
    public function contact_grader_checks_the_file_like_a_reply_does()
    {
        $other_assignment = factory(Assignment::class)->create(['course_id' => $this->course->id]);
        $this->contactGrader(['attachment' => $this->upload('work.pdf', 20, $other_assignment->id)])
            ->assertJson(['type' => 'error', 'message' => 'That file could not be found.  Please upload it again.']);
        $this->contactGrader(['attachment' => $this->upload('work.docx')])
            ->assertJson(['type' => 'error', 'message' => 'Please attach a PDF or an image (pdf, png, jpg, jpeg, gif).']);
        $this->assertEquals(0, DB::table('regrade_requests')->count());
        Mail::assertNothingSent();
    }

    /************************ the grader replies ************************/

    #[Test]
    public function a_grader_can_reply_without_resolving_and_the_student_is_emailed()
    {
        $id = $this->startConversation();
        $this->reply($this->grader, $id, ['message' => 'Can you show me your work for part b?'])
            ->assertJson(['type' => 'success', 'message' => 'Your reply has been sent to the student.']);
        $request = $this->request($id);
        $this->assertEquals('open', $request->status);
        $this->assertEquals('Can you show me your work for part b?', $request->response);
        $this->assertEquals(['student', 'grader'], $this->messages($id)->pluck('author_role')->all());
        Mail::assertQueued(RegradeRequestResolved::class, function ($mail) {
            $html = $mail->render();
            return $mail->hasTo($this->student->email)
                && !$mail->resolved
                && str_contains($mail->build()->subject, 'Your grader replied to your message: Chapter 6, Question #1')
                && str_contains($html, 'Your Grader Replied')
                && str_contains($html, 'Can you show me your work for part b?')
                && !str_contains($html, 'Gary');
        });
    }

    #[Test]
    public function a_grader_can_reply_and_resolve()
    {
        $id = $this->startConversation();
        $this->reply($this->grader, $id, ['message' => 'Added 2 points.', 'resolve' => true])
            ->assertJson(['type' => 'success', 'message' => 'Your reply has been sent and the request has been resolved.']);
        $request = $this->request($id);
        $this->assertEquals('resolved', $request->status);
        $this->assertEquals($this->grader->id, $request->resolved_by_user_id);
        $this->assertNotNull($request->resolved_at);
        Mail::assertQueued(RegradeRequestResolved::class, function ($mail) {
            return $mail->resolved && str_contains($mail->render(), 'has been answered');
        });
    }

    #[Test]
    public function resolve_with_a_reply_adds_it_to_the_conversation()
    {
        $id = $this->startConversation();
        $this->actingAs($this->grader)->patchJson("/api/regrade-requests/$id/resolve", ['response' => 'Added 2 points.'])
            ->assertJson(['type' => 'success']);
        $this->assertEquals(['student', 'grader'], $this->messages($id)->pluck('author_role')->all());
        $this->assertEquals('Added 2 points.', $this->messages($id)[1]->message);
    }

    #[Test]
    public function a_grader_can_add_to_a_resolved_conversation_without_opening_it()
    {
        $id = $this->startConversation();
        $this->reply($this->grader, $id, ['message' => 'Added 2 points.', 'resolve' => true]);
        $this->reply($this->grader, $id, ['message' => 'Also, see the attached key.'])
            ->assertJson(['type' => 'success']);
        $this->assertEquals('resolved', $this->request($id)->status);
        $this->assertEquals('Also, see the attached key.', $this->request($id)->response);
    }

    #[Test]
    public function a_reply_needs_a_message_or_a_file()
    {
        $id = $this->startConversation();
        $this->reply($this->grader, $id, ['message' => '   '])
            ->assertJson(['type' => 'error', 'message' => 'Please write a message or attach a file.']);
        $this->assertCount(1, $this->messages($id));
    }

    /************************ the student replies ************************/

    #[Test]
    public function a_student_reply_opens_a_resolved_request_again_and_emails_the_grader()
    {
        $id = $this->startConversation();
        $this->reply($this->grader, $id, ['message' => 'No change: part b is wrong.', 'resolve' => true]);
        $this->reply($this->student, $id, ['message' => 'But the units are right, so I should get partial credit.'])
            ->assertJson(['type' => 'success', 'message' => 'Your reply has been sent to your grader, and your request is open again.']);
        $request = $this->request($id);
        $this->assertEquals('open', $request->status);
        $this->assertNull($request->resolved_at);
        $this->assertNull($request->resolved_by_user_id);
        $this->assertEquals(['student', 'grader', 'student'], $this->messages($id)->pluck('author_role')->all());
        Mail::assertSent(ContactGrader::class, function ($mail) {
            return $mail->hasTo($this->grader->email)
                && $mail->subject === 'Re: Chem 110B Chapter 6, Question #1'
                && $mail->text === 'But the units are right, so I should get partial credit.'
                && $mail->name === 'Valentine Lee';
        });
    }

    #[Test]
    public function a_student_reply_to_an_open_request_keeps_it_open()
    {
        $id = $this->startConversation();
        $this->reply($this->grader, $id, ['message' => 'Can you show me your work?']);
        $this->reply($this->student, $id, ['message' => 'Here it is.'])
            ->assertJson(['type' => 'success', 'message' => 'Your reply has been sent to your grader.']);
        $this->assertEquals('open', $this->request($id)->status);
    }

    #[Test]
    public function a_student_writing_again_before_hearing_back_is_adding_a_message()
    {
        $id = $this->startConversation();
        $this->reply($this->student, $id, ['message' => 'Here is my work.', 'attachment' => $this->upload('work.png')])
            ->assertJson(['type' => 'success', 'message' => 'Your message has been sent to your grader.']);
        $this->assertEquals(['student', 'student'], $this->messages($id)->pluck('author_role')->all());
    }

    #[Test]
    public function the_student_cannot_resolve_by_replying()
    {
        $id = $this->startConversation();
        $this->reply($this->student, $id, ['message' => 'Never mind.', 'resolve' => true])->assertJson(['type' => 'success']);
        $this->assertEquals('open', $this->request($id)->status);
    }

    #[Test]
    public function a_grader_who_cannot_see_names_gets_the_stand_in_name_on_a_student_reply()
    {
        $this->assignment->update(['graders_can_see_student_names' => 0]);
        $id = $this->startConversation();
        $this->reply($this->student, $id, ['message' => 'One more thing.']);
        $stand_in = StudentAnonymizer::fullName($this->assignment->id, $this->student->id);
        Mail::assertSent(ContactGrader::class, function ($mail) use ($stand_in) {
            return $mail->subject === 'Re: Chem 110B Chapter 6, Question #1' && $mail->name === $stand_in;
        });
    }

    #[Test]
    public function a_student_reply_goes_to_the_instructor_when_there_is_no_grader_on_record()
    {
        $id = $this->startConversation();
        DB::table('regrade_requests')->where('id', $id)->update(['to_user_id' => null]);
        $this->reply($this->student, $id, ['message' => 'One more thing.'])->assertJson(['type' => 'success']);
        Mail::assertSent(ContactGrader::class, function ($mail) {
            return $mail->hasTo($this->instructor->email);
        });
    }

    #[Test]
    public function only_the_student_and_people_who_grade_the_assignment_can_reply()
    {
        $id = $this->startConversation();
        $this->reply($this->classmate, $id, ['message' => 'Me too!'])
            ->assertJson(['type' => 'error', 'message' => 'You are not allowed to reply to this message.']);
        $other_grader = factory(User::class)->create(['role' => 4]);
        $this->reply($other_grader, $id, ['message' => 'Hi'])
            ->assertJson(['type' => 'error', 'message' => 'You are not allowed to reply to this message.']);
        $this->reply($this->instructor, $id, ['message' => 'Looking into it.'])->assertJson(['type' => 'success']);
        $this->assertCount(2, $this->messages($id));
    }

    /************************ files ************************/

    #[Test]
    public function the_student_and_the_grader_can_attach_files_and_both_can_open_them()
    {
        $id = $this->startConversation();
        $this->reply($this->student, $id, ['message' => 'My work is attached.', 'attachment' => $this->upload('work.pdf')])
            ->assertJson(['type' => 'success']);
        Mail::assertSent(ContactGrader::class, function ($mail) {
            return str_contains($mail->text, '(Attached file: work.pdf.');
        });
        //just a file is fine
        $this->reply($this->grader, $id, ['attachment' => $this->upload('marked up.png')])->assertJson(['type' => 'success']);
        Mail::assertQueued(RegradeRequestResolved::class, function ($mail) {
            return $mail->has_attachment && str_contains($mail->render(), 'Your grader attached a file.');
        });

        $messages = $this->messages($id);
        $this->assertEquals('work.pdf', $messages[1]->attachment_filename);
        $this->assertNull($messages[2]->message);
        foreach ([$this->student, $this->grader, $this->instructor] as $user) {
            foreach ([$messages[1], $messages[2]] as $message) {
                $url = $this->actingAs($user)->getJson("/api/regrade-requests/messages/$message->id/attachment")
                    ->assertJson(['type' => 'success'])->json('url');
                $this->assertStringContainsString(basename($message->attachment_s3_key), $url);
            }
        }
        $this->actingAs($this->classmate)->getJson("/api/regrade-requests/messages/{$messages[1]->id}/attachment")
            ->assertJson(['type' => 'error', 'message' => 'You are not allowed to open this file.']);
    }

    #[Test]
    public function files_with_names_s3_cannot_put_in_a_header_still_open()
    {
        //a Mac screenshot's name has a narrow no-break space before AM, which S3 refuses in the download header
        $mac_name = "Screenshot 2024-09-23 at 10.32.27\u{202F}AM.png";
        foreach ([$mac_name, 'résumé – final.pdf', '日本語.png', '"quoted".pdf'] as $name) {
            $header = \App\RegradeRequestMessage::contentDisposition($name);
            $this->assertMatchesRegularExpression('/^[\x20-\x7E]+$/', $header, $name);
            $this->assertStringContainsString("filename*=UTF-8''" . rawurlencode($name), $header);
        }
        $this->assertStringStartsWith('inline; filename="Screenshot 2024-09-23 at 10.32.27 AM.png";',
            \App\RegradeRequestMessage::contentDisposition($mac_name));
        $this->assertStringStartsWith('inline; filename="attachment.png";',
            \App\RegradeRequestMessage::contentDisposition('日本語.png'));

        $id = $this->startConversation();
        $this->reply($this->student, $id, ['attachment' => $this->upload($mac_name)])->assertJson(['type' => 'success']);
        $message = $this->messages($id)[1];
        $this->assertEquals($mac_name, $message->attachment_filename);
        $this->actingAs($this->grader)->getJson("/api/regrade-requests/messages/$message->id/attachment")
            ->assertJson(['type' => 'success']);
    }

    #[Test]
    public function the_conversation_shows_who_attached_what()
    {
        $id = $this->startConversation();
        $this->reply($this->grader, $id, ['message' => 'See the key.', 'attachment' => $this->upload('key.pdf')]);
        $thread = $this->mineForQuestion($this->student)->json('regrade_requests.0.messages');
        $this->assertEquals(['You', 'Your grader'], array_column($thread, 'author'));
        $this->assertEquals('key.pdf', $thread[1]['attachment_filename']);
        $this->assertArrayNotHasKey('attachment_s3_key', $thread[1]);
        $this->assertArrayNotHasKey('user_id', $thread[1]);
    }

    #[Test]
    public function only_files_uploaded_for_this_assignment_can_be_attached()
    {
        $id = $this->startConversation();
        $not_found = 'That file could not be found.  Please upload it again.';
        $other_assignment = factory(Assignment::class)->create(['course_id' => $this->course->id]);
        $this->reply($this->student, $id, ['attachment' => $this->upload('work.pdf', 20, $other_assignment->id)])
            ->assertJson(['type' => 'error', 'message' => $not_found]);
        $this->reply($this->student, $id, ['attachment' => ['s3_key' => "regrade-requests/{$this->assignment->id}/missing.pdf", 'filename' => 'work.pdf']])
            ->assertJson(['type' => 'error', 'message' => $not_found]);
        $this->reply($this->student, $id, ['attachment' => ['s3_key' => "regrade-requests/{$this->assignment->id}/../../submitted-work/1/x.pdf", 'filename' => 'work.pdf']])
            ->assertJson(['type' => 'error', 'message' => $not_found]);
        //a file already in a message can't be attached again by someone else
        $file = $this->upload('key.pdf');
        $this->reply($this->grader, $id, ['attachment' => $file])->assertJson(['type' => 'success']);
        $this->reply($this->student, $id, ['attachment' => $file])->assertJson(['type' => 'error', 'message' => $not_found]);
        $this->assertCount(2, $this->messages($id));
    }

    #[Test]
    public function attachments_are_pdfs_or_images_of_at_most_10_mb()
    {
        $id = $this->startConversation();
        $this->reply($this->student, $id, ['attachment' => $this->upload('work.docx')])
            ->assertJson(['type' => 'error', 'message' => 'Please attach a PDF or an image (pdf, png, jpg, jpeg, gif).']);
        $this->reply($this->student, $id, ['attachment' => $this->upload('big.pdf', 10 * 1024 + 1)])
            ->assertJson(['type' => 'error', 'message' => 'Files can be at most 10 MB.']);
        $this->reply($this->student, $id, ['attachment' => $this->upload('ok.JPG', 10 * 1024)])
            ->assertJson(['type' => 'success']);
    }

    #[Test]
    public function only_people_in_the_conversation_can_get_an_upload_link()
    {
        $outsider = factory(User::class)->create(['role' => 3]);
        $this->actingAs($outsider)->postJson('/api/s3/pre-signed-url', [
            'upload_file_type' => 'regrade-request',
            'file_name' => 'work.pdf',
            'assignment_id' => $this->assignment->id])
            ->assertJson(['type' => 'error', 'message' => 'You are not allowed to attach a file to a message about this assignment.']);
        $other_grader = factory(User::class)->create(['role' => 4]);
        $this->actingAs($other_grader)->postJson('/api/s3/pre-signed-url', [
            'upload_file_type' => 'regrade-request',
            'file_name' => 'work.pdf',
            'assignment_id' => $this->assignment->id])
            ->assertJson(['type' => 'error']);
    }

    /************************ who sees what ************************/

    #[Test]
    public function in_the_open_grader_the_conversation_names_the_grader_and_the_student()
    {
        $id = $this->startConversation();
        $this->reply($this->grader, $id, ['message' => 'Can you show me your work?']);
        $thread = $this->forStudent($this->instructor)->json('regrade_requests.0.messages');
        $this->assertEquals(['Valentine Lee', 'Gary Grader'], array_column($thread, 'author'));
    }

    #[Test]
    public function in_the_open_grader_a_grader_who_cannot_see_names_sees_the_stand_in_name()
    {
        $this->assignment->update(['graders_can_see_student_names' => 0]);
        $this->startConversation();
        $thread = $this->forStudent($this->grader)->json('regrade_requests.0.messages');
        $this->assertEquals(StudentAnonymizer::fullName($this->assignment->id, $this->student->id), $thread[0]['author']);
        $this->assertStringNotContainsString('Valentine', json_encode($thread));
    }

    #[Test]
    public function the_dashboard_shows_how_long_each_conversation_is_and_who_wrote_last()
    {
        $id = $this->startConversation();
        $this->reply($this->grader, $id, ['message' => 'Can you show me your work?']);
        $this->reply($this->student, $id, ['attachment' => $this->upload('work.pdf')]);
        $row = $this->actingAs($this->instructor)->getJson("/api/regrade-requests/course/{$this->course->id}")
            ->json('regrade_requests.0');
        $this->assertEquals(3, $row['message_count']);
        $this->assertEquals('student', $row['last_from']);
        $this->assertNull($row['last_message']);
        $this->assertTrue($row['last_message_has_attachment']);
        //the first message is still the request's message
        $this->assertEquals('I think my answer for part b is correct.', $row['message']);
    }

    #[Test]
    public function removing_the_student_from_the_course_removes_their_conversations()
    {
        $id = $this->startConversation();
        $this->reply($this->grader, $id, ['message' => 'Can you show me your work?']);
        DB::table('regrade_requests')->where('id', $id)->delete();
        $this->assertCount(0, $this->messages($id));
    }
}
