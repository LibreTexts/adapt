<?php

namespace App\Console\Commands\LMS;

use App\Assignment;
use App\Exceptions\Handler;
use App\Mail\CanvasLatePenaltyCheck;
use App\Services\Canvas\CanvasSyncDescriber;
use App\Services\LatePenaltyRecalculator;
use App\Submission;
use App\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The Canvas sync's hourly email: one per instructor, at most once per change, with
 *   - changes made in Canvas that are waiting for them (canvas_sync_pending: dates and points; they accept them or
 *     keep ADAPT's on the course's assignments page),
 *   - points changed in Canvas that ADAPT couldn't take (canvas_sync_changes, direction "refused"; Canvas was set
 *     back), and
 *   - assignments whose due dates came from Canvas and where recalculating late penalties would change some scores
 *     (canvas_assignment_sync_states.late_penalty_check_at; flags where nothing would change are cleared).
 */
class emailCanvasLatePenaltyChecks extends Command
{
    /**
     * Turns the emails off without turning off the question on the assignments page.
     */
    public static $sendEmails = true;

    /**
     * @var string
     */
    protected $signature = 'email:canvasLatePenaltyChecks {--dry-run : List what would be sent without sending or saving anything}';

    /**
     * @var string
     */
    protected $description = 'Emails instructors a summary of changes from Canvas waiting for them, points ADAPT kept, and late penalties that may need recalculating.';

    /**
     * @return int
     */
    public function handle(): int
    {
        if (!self::$sendEmails) {
            return 0;
        }
        $dry_run = (bool)$this->option('dry-run');
        $summaries = [];
        $this->_pendingAndRefused($summaries);
        $flagged = !LatePenaltyRecalculator::$askInstructorsAfterDueDateChanges ? collect() : DB::table('canvas_assignment_sync_states')
            ->whereNotNull('late_penalty_check_at')
            ->where(function ($query) {
                $query->whereNull('late_penalty_emailed_at')
                    ->orWhereColumn('late_penalty_emailed_at', '<', 'late_penalty_check_at');
            })
            ->get();
        $latePenaltyRecalculator = new LatePenaltyRecalculator(new Submission());
        foreach ($flagged as $flag) {
            try {
                $assignment = Assignment::find($flag->assignment_id);
                if (!$assignment || !$assignment->course) {
                    continue;
                }
                $num_students = $this->studentsAffected($latePenaltyRecalculator, $assignment);
                if (!$num_students) {
                    //nothing would change, so there's nothing to ask the instructor
                    if (!$dry_run) {
                        DB::table('canvas_assignment_sync_states')
                            ->where('id', $flag->id)
                            ->update(['late_penalty_check_at' => null]);
                    }
                    continue;
                }
                $summaries[$assignment->course->user_id]['late'][] = [
                    'sync_state_id' => $flag->id,
                    'course_name' => $assignment->course->name,
                    'assignment_name' => $assignment->name,
                    'num_students' => $num_students,
                    'url' => rtrim(config('app.url'), '/') . "/instructors/courses/{$assignment->course_id}/assignments",
                ];
            } catch (Throwable $e) {
                $this->_report($e);
            }
        }

        foreach ($summaries as $user_id => $summary) {
            $instructor = User::find($user_id);
            if (!$instructor || !$instructor->email) {
                continue;
            }
            $late = $summary['late'] ?? [];
            $pending = $summary['pending'] ?? [];
            $refused = $summary['refused'] ?? [];
            $removed = $summary['removed'] ?? [];
            $this->info("$instructor->email: " . count($pending) . ' waiting, ' . count($removed) . ' removed in Canvas, ' . count($refused) . ' points kept, late penalties: '
                . implode(', ', array_column($late, 'assignment_name')));
            if ($dry_run) {
                continue;
            }
            try {
                Mail::to($instructor->email)->send(new CanvasLatePenaltyCheck(trim("$instructor->first_name"), $late, $pending, $refused, $removed));
                if ($late) {
                    DB::table('canvas_assignment_sync_states')
                        ->whereIn('id', array_column($late, 'sync_state_id'))
                        ->update(['late_penalty_emailed_at' => now()]);
                }
                if ($pending) {
                    DB::table('canvas_sync_pending')
                        ->whereIn('id', array_column($pending, 'id'))
                        ->update(['emailed_at' => now()]);
                }
                if ($removed) {
                    DB::table('canvas_roster_pending')
                        ->whereIn('id', array_column($removed, 'id'))
                        ->update(['emailed_at' => now()]);
                }
                if ($refused) {
                    DB::table('canvas_sync_changes')
                        ->whereIn('id', array_column($refused, 'id'))
                        ->update(['emailed_at' => now()]);
                }
            } catch (Throwable $e) {
                $this->_report($e);
            }
        }
        return 0;
    }

    /**
     * Changes from Canvas waiting for each instructor, and points from Canvas that ADAPT kept, not emailed yet.
     *
     * @param array $summaries [instructor id => ['pending' => [...], 'refused' => [...], 'late' => [...]]]
     * @return void
     */
    private function _pendingAndRefused(array &$summaries): void
    {
        $describers = [];
        $rows = DB::table('canvas_sync_pending')
            ->whereNull('emailed_at')
            ->get()
            ->map(function ($row) {
                $row->kind = 'pending';
                return $row;
            })
            ->merge(DB::table('canvas_sync_changes')
                ->where('direction', 'refused')
                ->whereNull('emailed_at')
                ->get()
                ->map(function ($row) {
                    $row->kind = 'refused';
                    return $row;
                }));
        //students removed from the Canvas course
        foreach (DB::table('canvas_roster_pending')
                     ->join('users', 'canvas_roster_pending.user_id', '=', 'users.id')
                     ->join('courses', 'canvas_roster_pending.course_id', '=', 'courses.id')
                     ->whereNull('canvas_roster_pending.emailed_at')
                     ->select('canvas_roster_pending.id', 'canvas_roster_pending.course_id', 'courses.user_id AS instructor_id',
                         'courses.name AS course_name', 'users.first_name', 'users.last_name')
                     ->get() as $removal) {
            $summaries[$removal->instructor_id]['removed'][] = ['id' => $removal->id,
                'course_name' => $removal->course_name,
                'student_name' => trim("$removal->first_name $removal->last_name"),
                'url' => rtrim(config('app.url'), '/') . "/instructors/courses/$removal->course_id/assignments"];
        }
        foreach ($rows as $row) {
            try {
                $assignment = Assignment::find($row->assignment_id);
                if (!$assignment || !$assignment->course) {
                    continue;
                }
                $course = $assignment->course;
                $describers[$course->id] = $describers[$course->id] ?? new CanvasSyncDescriber($course);
                $describer = $describers[$course->id];
                $url = rtrim(config('app.url'), '/') . "/instructors/courses/$course->id/assignments";
                if ($row->kind === 'pending') {
                    $summaries[$course->user_id]['pending'][] = ['id' => $row->id,
                        'course_name' => $course->name,
                        'assignment_name' => $assignment->name,
                        'label' => $describer->label($row->item),
                        'adapt' => $describer->value($row->item, json_decode($row->adapt_value, true)),
                        'canvas' => $describer->value($row->item, json_decode($row->canvas_value, true)),
                        'url' => $url];
                } else {
                    $summaries[$course->user_id]['refused'][] = ['id' => $row->id,
                        'course_name' => $course->name,
                        'assignment_name' => $assignment->name,
                        'canvas' => $describer->value('points', json_decode($row->from_value, true)),
                        'adapt' => $describer->value('points', json_decode($row->to_value, true)),
                        'reason' => (string)$row->note,
                        'url' => $url];
                }
            } catch (Throwable $e) {
                $this->_report($e);
            }
        }
    }

    /**
     * @param LatePenaltyRecalculator $latePenaltyRecalculator
     * @param Assignment $assignment
     * @return int how many students' scores recalculating would change (0 if it doesn't apply)
     */
    public function studentsAffected(LatePenaltyRecalculator $latePenaltyRecalculator, Assignment $assignment): int
    {
        if ($latePenaltyRecalculator->notApplicableReason($assignment)) {
            return 0;
        }
        $rows = $latePenaltyRecalculator->rows($assignment);
        return count(array_filter($latePenaltyRecalculator->studentSummaries($assignment, $rows), function ($student) {
            return $student['changes'];
        }));
    }

    /**
     * @param Throwable $e
     * @return void
     */
    private function _report(Throwable $e): void
    {
        $this->error($e->getMessage());
        try {
            (new Handler(app()))->report($e);
        } catch (Throwable $ignored) {
        }
    }
}
