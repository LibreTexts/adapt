<?php

namespace App\Jobs;

use App\Course;
use App\Services\Canvas\CanvasAssignmentSync;
use App\Services\Canvas\CanvasGroupSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Syncs some (or all) of a course's linked assignments with Canvas.  When it runs (see App\Console\Commands\LMS\syncCanvas):
 *   - right away after a change in ADAPT, or when someone opens an assignment from Canvas (those assignments only);
 *   - when the instructor opens the course's assignments page or clicks "Sync now" (the whole course);
 *   - once an hour for current courses, as a safety net for changes made in Canvas while nobody is in ADAPT.
 * Whole-course syncs take turns per school (MAX_PER_SCHOOL at once), so one school's Canvas isn't flooded and one
 * school being down doesn't hold up the others.  The queue is config('queue.canvas_sync_queue'), or the
 * connection's own queue when that isn't set.
 */
class ProcessCanvasAssignmentSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    const MAX_PER_SCHOOL = 3;

    /** @var int */
    private $course_id;
    /** @var array|null */
    private $assignment_ids;
    /** @var int see CanvasAssignmentSync::syncCourse */
    private $roster_every_minutes;
    /** @var bool the hourly pass: also refreshes Discuss-it groups taken from Canvas */
    private $scheduled;

    /**
     * @param int $course_id
     * @param array|null $assignment_ids null = every linked assignment
     * @param int $roster_every_minutes
     * @param bool $scheduled
     */
    public function __construct(int $course_id, ?array $assignment_ids = null, int $roster_every_minutes = 0, bool $scheduled = false)
    {
        $this->course_id = $course_id;
        $this->assignment_ids = $assignment_ids === null ? null : array_values(array_unique(array_map('intval', $assignment_ids)));
        $this->roster_every_minutes = $roster_every_minutes;
        $this->scheduled = $scheduled;
        //only when a separate queue is set up: on SQS a name that isn't a real queue (like "default") makes every
        //dispatch fail, so otherwise the job goes on the connection's own queue
        $queue = config('queue.canvas_sync_queue');
        if (is_string($queue) && trim($queue) !== '') {
            $this->onQueue(trim($queue));
        }
    }

    /**
     * Waiting its turn behind other courses at the same school isn't a failure.
     *
     * @return \DateTime
     */
    public function retryUntil()
    {
        return now()->addHours(2);
    }

    /**
     * @return void
     */
    public function handle()
    {
        $course = Course::find($this->course_id);
        if (!$course) {
            return;
        }
        $slot = null;
        if ($this->assignment_ids === null) {
            $slot = $this->_schoolSlot($course);
            if (!$slot) {
                $this->release(60);
                return;
            }
        }
        try {
            $result = (new CanvasAssignmentSync())->syncCourse($course, $this->assignment_ids, [], $this->roster_every_minutes);
            if ($result['type'] === 'locked') {
                //another sync of this course is running; try again shortly so this change isn't lost
                $this->release(30);
                return;
            }
            if ($this->assignment_ids === null && $result['type'] === 'success') {
                //hourly: groups not refreshed for an hour; a visit to the course (the instructor looking): 5 minutes
                (new CanvasGroupSync())->refreshCourse($course, $this->scheduled ? 60 : 5);
            }
        } catch (Throwable $e) {
            (new \App\Exceptions\Handler(app()))->report($e);
        } finally {
            if ($slot) {
                $slot->release();
            }
        }
    }

    /**
     * @param Course $course
     * @return \Illuminate\Contracts\Cache\Lock|null one of the school's MAX_PER_SCHOOL places, or null if they're all taken
     */
    private function _schoolSlot(Course $course)
    {
        for ($i = 0; $i < self::MAX_PER_SCHOOL; $i++) {
            $lock = Cache::lock("canvas-sync-school-$course->school_id-$i", 600);
            if ($lock->get()) {
                return $lock;
            }
        }
        return null;
    }

    /**
     * Queues a sync of these assignments if their course syncs with Canvas.  Safe to call inside a transaction:
     * the job is only queued once it commits.
     *
     * @param int $course_id
     * @param array|null $assignment_ids
     * @param int $delay_seconds wait this long first (e.g. for the caller to save the new Canvas id)
     * @param int $roster_every_minutes
     * @return void
     */
    public static function dispatchIfSyncable(int $course_id, ?array $assignment_ids = null, int $delay_seconds = 0, int $roster_every_minutes = 0): void
    {
        $course = Course::find($course_id);
        if (!$course || !$course->lms_sync_enabled || !$course->lms_course_id) {
            return;
        }
        $pending_dispatch = self::dispatch($course_id, $assignment_ids, $roster_every_minutes)->afterCommit();
        if ($delay_seconds) {
            $pending_dispatch->delay(now()->addSeconds($delay_seconds));
        }
    }
}
