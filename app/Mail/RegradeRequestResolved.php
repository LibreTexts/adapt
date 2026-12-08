<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Sent to a student when their grader replies to their message or resolves it, with the reply if there is one.
 * Like Gradescope, it doesn't say who replied.
 */
class RegradeRequestResolved extends Mailable
{
    use Queueable, SerializesModels;

    public $tries = 5;
    public $backoff = [30, 60, 300, 600, 900];

    public $student_first_name;
    public $assignment_name;
    public $question_number;
    public $reply;
    public $link;
    public $resolved;
    public $has_attachment;

    public function __construct(string $student_first_name,
                                string $assignment_name,
                                int    $question_number,
                                string $reply,
                                string $link,
                                bool   $resolved = true,
                                bool   $has_attachment = false)
    {
        $this->resolved = $resolved;
        $this->has_attachment = $has_attachment;
        $this->student_first_name = $student_first_name;
        $this->assignment_name = $assignment_name;
        $this->question_number = $question_number;
        $this->reply = $reply;
        $this->link = $link;
    }

    public function build()
    {
        // the same no-reply sender as Contact Grader and ADAPT's other emails; there's no reply-to, so a reply goes nowhere
        return $this->from('adapt@noreply.libretexts.org', 'ADAPT')
            ->view('emails.regrade_request_resolved')
            ->subject(($this->resolved ? 'Your grader answered your message' : 'Your grader replied to your message')
                . ": $this->assignment_name, Question #$this->question_number")
            ->with(array_merge(
                config('beautymail.view', []),
                [
                    'student_first_name' => $this->student_first_name,
                    'assignment_name' => $this->assignment_name,
                    'question_number' => $this->question_number,
                    'reply' => $this->reply,
                    'link' => $this->link,
                    'resolved' => $this->resolved,
                    'has_attachment' => $this->has_attachment,
                ]
            ));
    }
}
