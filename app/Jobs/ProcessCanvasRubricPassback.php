<?php

namespace App\Jobs;

use App\Assignment;
use App\Services\Canvas\CanvasRubricSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Sends rubric results to Canvas: for one student after their grade is passed back, or for everyone when scores
 * are released.
 */
class ProcessCanvasRubricPassback implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    /** @var int */
    private $assignment_id;
    /** @var array|null */
    private $user_ids;

    /**
     * @param int $assignment_id
     * @param array|null $user_ids null = every student
     */
    public function __construct(int $assignment_id, ?array $user_ids = null)
    {
        $this->assignment_id = $assignment_id;
        $this->user_ids = $user_ids === null ? null : array_values(array_unique(array_map('intval', $user_ids)));
    }

    /**
     * @return void
     */
    public function handle()
    {
        $assignment = Assignment::find($this->assignment_id);
        if ($assignment) {
            (new CanvasRubricSync())->passBack($assignment, $this->user_ids);
        }
    }

    /**
     * Queues the passback if the assignment's course syncs with Canvas and scores are released.  Safe inside a
     * transaction: the job is queued once it commits.
     *
     * @param int $assignment_id
     * @param array|null $user_ids
     * @return void
     */
    public static function dispatchIfSyncable(int $assignment_id, ?array $user_ids = null): void
    {
        $syncable = DB::table('assignments')
            ->join('courses', 'assignments.course_id', '=', 'courses.id')
            ->where('assignments.id', $assignment_id)
            ->whereNotNull('assignments.lms_assignment_id')
            ->whereNotNull('courses.lms_course_id')
            ->where('courses.lms_sync_enabled', 1)
            ->exists();
        if ($syncable) {
            self::dispatch($assignment_id, $user_ids)->afterCommit();
        }
    }
}
