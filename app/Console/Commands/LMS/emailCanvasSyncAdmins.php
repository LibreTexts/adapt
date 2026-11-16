<?php

namespace App\Console\Commands\LMS;

use App\Mail\CanvasSyncPermissionsNeeded;
use App\Services\Canvas\CanvasCourseContext;
use App\Services\Canvas\CanvasSyncPermission;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails schools' Canvas admins (lti_registrations.admin_email) what to enable on ADAPT's API key for the two-way
 * Canvas sync, with a link to confirm once it's done, which marks the school ready (CanvasSyncAdminController):
 * its instructors only see the sync switch after that.
 *
 *   php artisan email:canvasSyncAdmins --dry-run           who would be emailed (every Canvas school not ready yet)
 *   php artisan email:canvasSyncAdmins --test=me@x.edu     one sample email to you, nothing recorded
 *   php artisan email:canvasSyncAdmins                     send it
 *   php artisan email:canvasSyncAdmins --registration=12 --registration=15    only these schools
 *   php artisan email:canvasSyncAdmins --campus=abc123                          only the school with this campus id
 *
 * Schools already ready, or whose admin was emailed in the last week, are skipped unless --force.
 */
class emailCanvasSyncAdmins extends Command
{
    /**
     * @var string
     */
    protected $signature = 'email:canvasSyncAdmins
                            {--registration=* : Only these lti_registrations ids}
                            {--campus=* : Only these campus ids (lti_registrations.campus_id)}
                            {--dry-run : List who would be emailed, without sending}
                            {--test= : Send one sample to this address instead, and record nothing}
                            {--force : Include schools already ready or emailed in the last week}';

    /**
     * @var string
     */
    protected $description = "Emails Canvas admins what to enable on ADAPT's API key for the two-way Canvas sync.";

    /**
     * @return int
     */
    public function handle(): int
    {
        //the email's confirmation link needs this route (routes/web.php)
        if (!\Illuminate\Support\Facades\Route::has('canvas-sync.admin-confirm')) {
            $this->error("The admin confirmation route isn't loaded. Make sure routes/web.php has the canvas-sync.admin-confirm route, then run: php artisan route:clear");
            return 1;
        }
        $registrations = DB::table('lti_registrations')
            ->leftJoin('lti_schools', 'lti_registrations.id', '=', 'lti_schools.lti_registration_id')
            ->leftJoin('schools', 'lti_schools.school_id', '=', 'schools.id')
            ->when($this->option('registration'), function ($query) {
                $query->whereIn('lti_registrations.id', $this->option('registration'));
            })
            ->when($this->option('campus'), function ($query) {
                $query->whereIn('lti_registrations.campus_id', $this->option('campus'));
            })
            ->select('lti_registrations.*', 'schools.name AS school')
            ->orderBy('lti_registrations.id')
            ->get()
            ->unique('id')
            ->filter(function ($registration) {
                return CanvasCourseContext::isCanvas($registration->iss) && $registration->api_key;
            });

        if ($this->option('campus') && $registrations->isEmpty()) {
            $this->error('No Canvas registration has campus id ' . implode(', ', $this->option('campus')) . '.');
            return 1;
        }
        if ($this->option('test')) {
            $registration = $registrations->first();
            if (!$registration) {
                $this->error('There are no Canvas registrations to base the sample on.');
                return 1;
            }
            //a real school's confirmation link: don't click it in the sample unless that school is ready
            Mail::to($this->option('test'))->send(new CanvasSyncPermissionsNeeded((int)$registration->id, (string)($registration->school ?? 'Example School'),
                '', '', $registration->auth_server));
            $this->info("Sent a sample to {$this->option('test')}.");
            $this->warn("Its confirmation link is real (registration $registration->id): confirming marks that school ready.");
            return 0;
        }

        $sent = 0;
        foreach ($registrations as $registration) {
            $label = "$registration->id " . ($registration->school ?: $registration->auth_server);
            if ($this->option('dry-run')) {
                $would = $registration->admin_email
                    && ($this->option('force') || (!$registration->canvas_sync_ready
                            && !($registration->canvas_sync_admin_emailed_at
                                && now()->subDays(CanvasSyncPermission::ADMIN_EMAIL_EVERY_DAYS)->lt($registration->canvas_sync_admin_emailed_at))));
                $would
                    ? $this->info("$label: would email $registration->admin_email")
                    : $this->line("$label: would skip");
                continue;
            }
            $result = CanvasSyncPermission::emailAdmin($registration, (bool)$this->option('force'));
            if ($result['type'] === 'success') {
                $this->info("$label: {$result['message']}");
                $sent++;
            } else if ($result['type'] === 'skipped') {
                $this->line("$label: {$result['message']} Skipped; add --force to send it again.");
            } else {
                $this->error("$label: {$result['message']}");
            }
        }
        if (!$this->option('dry-run')) {
            $this->info("Sent $sent " . ($sent === 1 ? 'email' : 'emails') . '.');
        }
        return 0;
    }
}
