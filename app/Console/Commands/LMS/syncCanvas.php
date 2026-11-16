<?php

namespace App\Console\Commands\LMS;

use App\Course;
use App\Exceptions\Handler;
use App\Jobs\ProcessCanvasAssignmentSync;
use App\LmsOutageCourse;
use App\Services\Canvas\CanvasAssignmentSync;
use App\Services\Canvas\CanvasCourseContext;
use App\Services\Canvas\CanvasGroupSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class syncCanvas extends Command
{
    /**
     * @var string
     */
    protected $signature = 'sync:canvas
                            {--course= : Only this ADAPT course id, synced here and now (prints the result)}
                            {--roster-every=240 : Minutes between roster checks in the hourly pass}
                            {--groups-every=60 : Minutes between refreshes of Canvas group memberships}';

    /**
     * @var string
     */
    protected $description = "The hourly safety net of the Canvas two-way sync: queues a sync of each current course with the sync on (changes made in ADAPT, a student opening an assignment, and the instructor opening the course page already sync straight away). Courses past their end date by more than " . self::ENDED_DAYS . " days with no activity since (launches, enrollments, sync changes) are skipped.";

    //a course is no longer checked this long after its end date
    const ENDED_DAYS = 14;

    /**
     * @return int
     */
    public function handle(): int
    {
        $courses = Course::whereNotNull('lms_course_id')
            ->where('lms_sync_enabled', 1)
            ->when($this->option('course'), function ($query) {
                $query->where('id', $this->option('course'));
            }, function ($query) {
                //ended: past its end date, and nothing has happened in it since (end dates aren't always kept up to
                //date, e.g. a copied course early in a term, so a course with any recent activity keeps being checked)
                $since = now()->subDays(self::ENDED_DAYS);
                $query->where(function ($query) use ($since) {
                    $query->whereNull('end_date')
                        ->orWhere('end_date', '>=', $since)
                        //a student opened an assignment from Canvas
                        ->orWhereExists(function ($query) use ($since) {
                            $query->select(DB::raw(1))
                                ->from('lti_launches')
                                ->join('assignments', 'assignments.id', '=', 'lti_launches.assignment_id')
                                ->whereColumn('assignments.course_id', 'courses.id')
                                ->where('lti_launches.updated_at', '>=', $since);
                        })
                        //a student was enrolled (including added from the Canvas roster)
                        ->orWhereExists(function ($query) use ($since) {
                            $query->select(DB::raw(1))
                                ->from('enrollments')
                                ->whereColumn('enrollments.course_id', 'courses.id')
                                ->where('enrollments.created_at', '>=', $since);
                        })
                        //the sync changed something, either way
                        ->orWhereExists(function ($query) use ($since) {
                            $query->select(DB::raw(1))
                                ->from('canvas_sync_changes')
                                ->whereColumn('canvas_sync_changes.course_id', 'courses.id')
                                ->where('canvas_sync_changes.created_at', '>=', $since);
                        })
                        ->orWhereExists(function ($query) use ($since) {
                            $query->select(DB::raw(1))
                                ->from('canvas_roster_changes')
                                ->whereColumn('canvas_roster_changes.course_id', 'courses.id')
                                ->where('canvas_roster_changes.created_at', '>=', $since);
                        });
                });
            })
            ->get();
        $queued = 0;
        foreach ($courses as $course) {
            try {
                if (!CanvasCourseContext::isSyncable($course) || $this->_inOutage($course)) {
                    continue;
                }
                if ($this->option('course')) {
                    //by hand: right here, with the roster, and say what happened
                    $result = (new CanvasAssignmentSync())->syncCourse($course);
                    $changes = 0;
                    foreach ($result['results'] as $assignment_result) {
                        $changes += count($assignment_result['pushed'] ?? []) + count($assignment_result['pulled'] ?? []);
                    }
                    $this->info("Course $course->id: {$result['type']} ($changes changes)" . ($result['type'] === 'error' ? " {$result['message']}" : ''));
                    (new CanvasGroupSync())->refreshCourse($course, (int)$this->option('groups-every'));
                    continue;
                }
                ProcessCanvasAssignmentSync::dispatch($course->id, null, (int)$this->option('roster-every'), true);
                $queued++;
            } catch (Throwable $e) {
                $this->error("Course $course->id: {$e->getMessage()}");
                try {
                    (new Handler(app()))->report($e);
                } catch (Throwable $ignored) {
                }
            }
        }
        if (!$this->option('course')) {
            $this->info("Queued $queued course syncs.");
        }
        return 0;
    }

    private function _inOutage(Course $course): bool
    {
        try {
            return LmsOutageCourse::where('course_id', $course->id)->whereNull('turned_on_at')->exists();
        } catch (Throwable $e) {
            return false;
        }
    }
}
