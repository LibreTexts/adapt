<?php

namespace App\Console\Commands\LMS;

use App\LtiGradePassback;
use Illuminate\Console\Command;

/**
 * Sends grades that were held until scores are released only because the course had the Canvas sync on, once that
 * no longer applies (sync turned off, course unlinked, school no longer ready).  See LtiGradePassback::releaseStaleHolds.
 */
class releaseStaleGradeHolds extends Command
{
    /**
     * @var string
     */
    protected $signature = 'lms:releaseStaleGradeHolds {--course= : Only this course}';

    /**
     * @var string
     */
    protected $description = 'Sends held grades whose course no longer uses the Canvas sync.';

    /**
     * @return int
     */
    public function handle(): int
    {
        $sent = LtiGradePassback::releaseStaleHolds($this->option('course') ? (int)$this->option('course') : null);
        $this->info("Sent $sent held " . ($sent === 1 ? 'grade' : 'grades') . '.');
        return 0;
    }
}
