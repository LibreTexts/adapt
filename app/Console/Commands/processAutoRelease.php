<?php

namespace App\Console\Commands;

use App\Assignment;
use App\AutoRelease;
use App\Course;
use App\Exceptions\Handler;
use App\Jobs\ProcessCanvasAssignmentSync;
use App\Jobs\ProcessCanvasRubricPassback;
use App\Mail\AutoReleaseStalled;
use App\SubmissionFile;
use App\User;
use Carbon\Carbon;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class processAutoRelease extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'process:autoRelease';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Command description';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }


    public function handle(AutoRelease $autoRelease, SubmissionFile $submissionFile): int
    {
        try {
            $auto_releases = DB::table('auto_releases')
                ->join('assignments', 'assignments.id', '=', 'auto_releases.type_id')
                ->join('assign_to_timings', 'assignments.id', '=', 'assign_to_timings.assignment_id')
                ->where('auto_releases.type', 'assignment')
                ->where(function ($query) use ($autoRelease) {
                    //just the assignments with something left to auto-release: each one is looked up separately below
                    foreach ($autoRelease->keys() as $key) {
                        $query->orWhere(function ($query) use ($key) {
                            $query->where("assignments.$key", 0)
                                ->whereNotNull("auto_releases.$key")
                                ->where("auto_releases.{$key}_activated", 1);
                        });
                    }
                })
                ->select(
                    'assign_to_timings.available_from',
                    'assign_to_timings.due',
                    'assign_to_timings.final_submission_deadline',
                    'auto_releases.type_id AS assignment_id',
                    'auto_releases.shown',
                    'auto_releases.shown_activated',
                    'auto_releases.show_scores',
                    'auto_releases.show_scores_activated',
                    'auto_releases.show_scores_after',
                    'auto_releases.show_scores_stalled_at',
                    'auto_releases.solutions_released',
                    'auto_releases.solutions_released_activated',
                    'auto_releases.solutions_released_after',
                    'auto_releases.students_can_view_assignment_statistics',
                    'auto_releases.students_can_view_assignment_statistics_activated',
                    'auto_releases.students_can_view_assignment_statistics_after',
                    'auto_releases.students_can_view_assignment_statistics_stalled_at'
                )->get();
            $auto_releases_by_assignment_id = $autoRelease->getAutoReleasesByAssignmentId($auto_releases);

            $now = Carbon::now()->toImmutable();
            $stalled_by_course_id = [];

            foreach ($auto_releases_by_assignment_id as $auto_release) {
                try {
                    $assignment = Assignment::find($auto_release['assignment_id']);

                    $data = [];
                    $stalled = [];
                    $num_to_grade = null;
                    $first_available_from = Carbon::parse($auto_release['first_available_from'])->toImmutable();
                    if (!$assignment->shown
                        && $auto_release['shown']
                        && $auto_release['shown_activated']
                        && $first_available_from->sub($auto_release['shown'])->isBefore($now)) {
                        $data['shown'] = 1;
                        // Log::info("Shown: " . $auto_release['first_available_from']);
                    }

                    foreach (['show_scores', 'solutions_released', 'students_can_view_assignment_statistics'] as $value) {
                        if (!$assignment->{$value}
                            && $auto_release[$value]
                            && $auto_release["{$value}_activated"]) {
                            $last_due = $value . "_last_due";
                            $last_due_as_time[$value] = Carbon::parse($auto_release[$last_due])->toImmutable();
                            /* Log::info('assignment_id');
                             Log::info($auto_release['assignment_id']);
                             Log::info("now: " . $now->toDateTimeString());
                             Log::info("last due: " . $last_due_as_time[$value]->toDateTimeString());
                             Log::info("last due plus auto-release: " . $last_due_as_time[$value]->add($auto_release[$value]));
                             Log::info("After: " . $now->isAfter($last_due_as_time[$value]->add($auto_release[$value])));
                             Log::info($now->isAfter($last_due_as_time[$value]->add($auto_release[$value])));*/
                            $can_be_held = in_array($value, AutoRelease::HELD_UNTIL_GRADED);
                            $is_stalled = $can_be_held && $auto_release["{$value}_stalled_at"];
                            if ($assignment->assessment_type !== 'clicker' && $now->isAfter($last_due_as_time[$value]->add($auto_release[$value]))) {
                                if ($is_stalled) {
                                    //the instructor was already emailed and will release it manually
                                    continue;
                                }
                                if ($can_be_held) {
                                    $num_to_grade = $num_to_grade ?? $submissionFile->numToGradeByAssignmentId([$assignment->id])[$assignment->id] ?? 0;
                                    if ($num_to_grade) {
                                        $stalled[] = $value;
                                        continue;
                                    }
                                }
                                $data[$value] = 1;
                                //Log::info("$value: " . $auto_release[$value]);
                            } else if ($is_stalled) {
                                //the due date was moved so that the release is in the future again
                                $this->_autoRelease($assignment->id)->update(["{$value}_stalled_at" => null]);
                            }
                        }
                    }
                    $newly_stalled = [];
                    foreach ($stalled as $value) {
                        //only the run which marks it as stalled sends the email
                        if ($this->_autoRelease($assignment->id)
                            ->whereNull("{$value}_stalled_at")
                            ->update(["{$value}_stalled_at" => $now])) {
                            $newly_stalled[] = $value === 'show_scores' ? 'Scores' : 'Statistics';
                        }
                    }
                    if ($newly_stalled) {
                        $stalled_by_course_id[$assignment->course_id][] = [
                            'name' => $assignment->name,
                            'items' => implode(' and ', $newly_stalled),
                            'num_to_grade' => $num_to_grade,
                            'grading_url' => rtrim(config('app.url'), '/') . "/assignments/$assignment->id/grading"];
                    }
                    if ($data) {
                        $assignment->update($data);
                        //shown and scores released go to Canvas (published; grades shown to students)
                        if (isset($data['shown']) || isset($data['show_scores'])) {
                            ProcessCanvasAssignmentSync::dispatchIfSyncable($assignment->course_id, [$assignment->id]);
                        }
                        if (isset($data['show_scores'])) {
                            ProcessCanvasRubricPassback::dispatchIfSyncable($assignment->id);
                        }
                    }
                } catch (Exception $e) {
                    echo $e->getMessage();
                    $h = new Handler(app());
                    $h->report($e);
                }
            }
            $this->_emailInstructors($stalled_by_course_id);

            return 0;
        } catch (Exception $e) {
            echo $e->getMessage();
            $h = new Handler(app());
            $h->report($e);
            return 1;

        }

    }

    /**
     * @param int $assignment_id
     * @return \Illuminate\Database\Query\Builder
     */
    private function _autoRelease(int $assignment_id)
    {
        return DB::table('auto_releases')->where('type', 'assignment')->where('type_id', $assignment_id);
    }

    /**
     * One email per course, however many of its assignments were held
     *
     * @param array $stalled_by_course_id
     * @return void
     */
    private function _emailInstructors(array $stalled_by_course_id): void
    {
        foreach ($stalled_by_course_id as $course_id => $assignments) {
            try {
                $course = Course::find($course_id);
                $instructor = $course ? User::find($course->user_id) : null;
                if (!$instructor || !$instructor->email) {
                    continue;
                }
                Mail::to($instructor->email)->send(new AutoReleaseStalled(
                    trim($instructor->first_name),
                    $course->name,
                    rtrim(config('app.url'), '/') . "/instructors/courses/$course_id/assignments",
                    $assignments));
            } catch (Exception $e) {
                echo $e->getMessage();
                $h = new Handler(app());
                $h->report($e);
            }
        }
    }
}
