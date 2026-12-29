<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Sent by process:autoRelease: scores and/or statistics in one course which weren't auto-released because some
 * submissions still need to be graded.
 */
class AutoReleaseStalled extends Mailable
{
    use Queueable, SerializesModels;

    /** @var string */
    public $instructorName;

    /** @var string */
    public $courseName;

    /** @var string */
    public $assignmentsUrl;

    /** @var array each: name, items, num_to_grade, grading_url */
    public $assignments;

    /**
     * @param string $instructorName
     * @param string $courseName
     * @param string $assignmentsUrl
     * @param array $assignments
     */
    public function __construct(string $instructorName, string $courseName, string $assignmentsUrl, array $assignments)
    {
        $this->instructorName = $instructorName;
        $this->courseName = $courseName;
        $this->assignmentsUrl = $assignmentsUrl;
        $this->assignments = $assignments;
    }

    /**
     * @return AutoReleaseStalled
     */
    public function build()
    {
        $number = count($this->assignments);
        $subject = $number === 1
            ? "ADAPT: {$this->assignments[0]['name']} was not fully auto-released"
            : "ADAPT: $number assignments were not fully auto-released";
        return $this->from('adapt@noreply.libretexts.org', 'ADAPT')
            ->replyTo('adapt@noreply.libretexts.org', 'ADAPT')
            ->view('emails.auto_release_stalled')
            ->subject($subject)
            ->with(array_merge(
            // sunny.blade.php expects the Beautymail layout variables (see LmsStatusChanged)
                config('beautymail.view', []),
                [
                    'name' => $this->instructorName,
                    'course_name' => $this->courseName,
                    'assignments_url' => $this->assignmentsUrl,
                    'assignments' => $this->assignments,
                ]
            ));
    }
}
