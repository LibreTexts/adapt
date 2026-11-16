<?php

namespace App\Console\Commands\LMS;

use App\Services\Canvas\CanvasCourseContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Which schools' Canvas allows the two-way sync.  ADAPT finds this out on its own when instructors turn the sync on
 * (App\Services\Canvas\CanvasSyncPermission); this lists where each school stands and can set it by hand.
 *
 *   php artisan lms:canvasSyncReady                 lists the Canvas registrations and whether each is ready
 *   php artisan lms:canvasSyncReady 12              marks registration 12 as ready
 *   php artisan lms:canvasSyncReady 12 --off        marks it as not ready
 *   php artisan lms:canvasSyncReady --scopes        prints the endpoints to send the Canvas admin
 */
class canvasSyncReady extends Command
{
    /**
     * @var string
     */
    protected $signature = 'lms:canvasSyncReady {lti_registration_id? : The lti_registrations id}
                            {--off : Mark it as not ready}
                            {--scopes : Print the API endpoints the Canvas admin needs to enable}';

    /**
     * @var string
     */
    protected $description = "Lists or sets which schools' Canvas API keys allow the two-way Canvas sync.";

    /**
     * @return int
     */
    public function handle(): int
    {
        if ($this->option('scopes')) {
            foreach (CanvasCourseContext::SYNC_SCOPES as $scope) {
                $this->line($scope);
            }
            return 0;
        }
        $id = $this->argument('lti_registration_id');
        if ($id) {
            $updated = DB::table('lti_registrations')->where('id', $id)->update(['canvas_sync_ready' => $this->option('off') ? 0 : 1]);
            if (!$updated && !DB::table('lti_registrations')->where('id', $id)->exists()) {
                $this->error("There is no LTI registration $id.");
                return 1;
            }
            $this->info("Registration $id is " . ($this->option('off') ? 'not ready' : 'ready') . ' for the Canvas sync.');
            if (!$this->option('off')) {
                $this->line('Instructors who granted ADAPT access before now need to grant it again to use the sync.');
            }
            return 0;
        }
        $registrations = DB::table('lti_registrations')
            ->leftJoin('lti_schools', 'lti_registrations.id', '=', 'lti_schools.lti_registration_id')
            ->leftJoin('schools', 'lti_schools.school_id', '=', 'schools.id')
            ->whereNotNull('lti_registrations.api_key')
            ->select('lti_registrations.id', 'lti_registrations.iss', 'lti_registrations.auth_server',
                'lti_registrations.admin_email', 'lti_registrations.canvas_sync_ready',
                'lti_registrations.canvas_sync_refused_at', 'lti_registrations.canvas_sync_admin_emailed_at',
                'schools.name AS school')
            ->orderBy('lti_registrations.id')
            ->get()
            ->filter(function ($registration) {
                return CanvasCourseContext::isCanvas($registration->iss);
            });
        $this->table(['id', 'school', 'Canvas', 'admin', 'ready', 'last refused', 'admin emailed'], $registrations->map(function ($registration) {
            return [$registration->id, $registration->school, $registration->auth_server, $registration->admin_email,
                $registration->canvas_sync_ready ? 'yes' : 'no',
                $registration->canvas_sync_refused_at ?: '',
                $registration->canvas_sync_admin_emailed_at ?: ''];
        })->toArray());
        return 0;
    }
}
