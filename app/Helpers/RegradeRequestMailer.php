<?php

namespace App\Helpers;

use App\Assignment;
use App\Mail\ContactGrader;
use App\Mail\RegradeRequestResolved;
use App\RegradeRequest;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * The emails in a regrade request conversation. The grader gets the student's messages (under a stand-in name when
 * they can't see names); the student gets the grader's replies, never with the grader's name.
 */
class RegradeRequestMailer
{
    /**
     * Sends a student's message to the grader the conversation is with, or the instructor if that grader is gone.
     * Sent right away, so a failure stops the message from being saved.
     */
    public static function toGrader(RegradeRequest $regradeRequest,
                                    User           $student,
                                    string         $subject,
                                    string         $text,
                                    string         $scheme_and_host,
                                    ?string        $attachment_filename = null): void
    {
        $assignment = Assignment::find($regradeRequest->assignment_id);
        $recipient = $regradeRequest->to_user_id ? User::find($regradeRequest->to_user_id) : null;
        if (!$recipient) {
            $recipient = User::find($assignment->course->user_id);
        }
        $anonymous = StudentAnonymizer::hiddenFrom($recipient, $assignment);
        $from_name = $anonymous
            ? StudentAnonymizer::fullName($assignment->id, $student->id)
            : $student->first_name . ' ' . $student->last_name;
        $from_email = $student->fake_student ? 'fake@fake.com' : $student->email;
        if ($attachment_filename) {
            $text = trim($text . "\n\n(Attached file: $attachment_filename. Open the link below to see it.)");
        }
        $link = "$scheme_and_host/assignments/$assignment->id/grading/$regradeRequest->question_id/$student->id";
        Mail::to($recipient->email)
            ->send(new ContactGrader($subject, $text, $from_email, $from_name, $link, $anonymous));
    }

    /**
     * Tells the student their grader replied, or resolved the request, with the reply. Fake students get nothing.
     */
    public static function toStudent(RegradeRequest $regradeRequest,
                                     string         $reply,
                                     bool           $resolved,
                                     bool           $has_attachment,
                                     string         $scheme_and_host): void
    {
        $student = User::find($regradeRequest->user_id);
        if (!$student || !$student->email || $student->fake_student) {
            return;
        }
        $assignment = Assignment::find($regradeRequest->assignment_id);
        $question_number = (int)DB::table('assignment_question')
            ->where('assignment_id', $assignment->id)
            ->where('question_id', $regradeRequest->question_id)
            ->value('order');
        // LMS students reach ADAPT through their LMS (usually without an ADAPT password), so no link for them
        $link = $assignment->course->lms
            ? ''
            : "$scheme_and_host/assignments/$assignment->id/questions/view/$regradeRequest->question_id";
        Mail::to($student->email)->queue(new RegradeRequestResolved(
            $student->first_name,
            $assignment->name,
            $question_number,
            $reply,
            $link,
            $resolved,
            $has_attachment));
    }
}
