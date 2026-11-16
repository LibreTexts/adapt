<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Sent by email:canvasLatePenaltyChecks: the Canvas sync's summary for one instructor: changes made in Canvas that
 * are waiting for them, points from Canvas that ADAPT kept, and assignments whose due dates came from Canvas in a
 * way that changes some students' late penalties.
 */
class CanvasLatePenaltyCheck extends Mailable
{
    use Queueable, SerializesModels;

    /** @var string */
    public $instructorName;

    /** @var array each: course_name, assignment_name, num_students, url */
    public $assignments;

    /** @var array each: course_name, assignment_name, label, adapt, canvas, url */
    public $pending;

    /** @var array each: course_name, assignment_name, canvas, adapt, reason, url */
    public $refused;

    /**
     * @param string $instructorName
     * @param array $assignments late penalties to check
     * @param array $pending changes from Canvas waiting for the instructor
     * @param array $refused points from Canvas that ADAPT kept
     * @param array $removed students removed from the Canvas course
     */
    /** @var array each: course_name, student_name, url */
    public $removed;

    public function __construct(string $instructorName, array $assignments, array $pending = [], array $refused = [], array $removed = [])
    {
        $this->removed = $removed;
        $this->instructorName = $instructorName;
        $this->assignments = $assignments;
        $this->pending = $pending;
        $this->refused = $refused;
    }

    /**
     * @return CanvasLatePenaltyCheck
     */
    public function build()
    {
        $number = count($this->assignments);
        $number_pending = count($this->pending) + count($this->removed);
        if ($number_pending) {
            $subject = $number_pending === 1
                ? 'ADAPT: 1 change made in Canvas is waiting for your OK'
                : "ADAPT: $number_pending changes made in Canvas are waiting for your OK";
        } else if ($this->refused) {
            $subject = 'ADAPT: Points changed in Canvas were not copied to ADAPT';
        } else {
            $subject = $number === 1
                ? 'ADAPT: Late penalties for 1 assignment may need recalculating'
                : "ADAPT: Late penalties for $number assignments may need recalculating";
        }
        return $this->view('emails.canvas_late_penalty_check')
            ->subject($subject)
            ->with(array_merge(
            // sunny.blade.php expects the Beautymail layout variables (see LmsStatusChanged)
                config('beautymail.view', []),
                [
                    'name' => $this->instructorName,
                    'assignments' => $this->assignments,
                    'pending' => $this->pending,
                    'refused' => $this->refused,
                    'removed' => $this->removed,
                ]
            ));
    }
}
