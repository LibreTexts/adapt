<?php

namespace App\Console\Commands\LMS;

use App\Exceptions\Handler;
use App\Services\Canvas\CanvasCourseContext;
use App\Services\Canvas\CanvasScopeProbe;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Asks each Canvas school's Canvas which of ADAPT's scopes its API key allows (App\Services\Canvas\CanvasScopeProbe),
 * and marks the school ready for the sync, or not, and whether it allows creating sections.  Nobody signs in and
 * nothing is granted.
 *
 *   php artisan check:canvasScopes          every Canvas school this server syncs with (on dev: staging only)
 *   php artisan check:canvasScopes 12       just registration 12 (any Canvas school)
 */
class checkCanvasScopes extends Command
{
    /**
     * @var string
     */
    protected $signature = 'check:canvasScopes {lti_registration_id? : Just this lti_registrations id}';

    /**
     * @var string
     */
    protected $description = "Checks which of ADAPT's Canvas scopes each school's API key allows, without anyone signing in.";

    /**
     * @return int
     */
    public function handle(): int
    {
        try {
            $registrations = DB::table('lti_registrations')
                ->whereNotNull('api_key')
                ->when($this->argument('lti_registration_id'), function ($query, $id) {
                    $query->where('id', $id);
                })
                ->get()
                ->filter(function ($registration) {
                    return $this->argument('lti_registration_id')
                        ? CanvasCourseContext::isCanvas($registration->iss)
                        : CanvasCourseContext::syncAllowedForIss($registration->iss);
                });
            if ($registrations->isEmpty()) {
                $this->info('No Canvas schools to check.');
                return 0;
            }
            $rows = [];
            foreach ($registrations as $registration) {
                $answer = CanvasScopeProbe::check((int)$registration->id);
                $rows[] = [$registration->id,
                    $registration->auth_server,
                    $answer['result'],
                    $answer['missing'] ? implode("\n", $answer['missing']) : '',
                    implode('; ', array_filter([implode(', ', $answer['changed']), $answer['note']]))];
            }
            $this->table(['id', 'Canvas', 'result', 'missing', 'changed / note'], $rows);
            return 0;
        } catch (Throwable $e) {
            (new Handler(app()))->report($e);
            $this->error($e->getMessage());
            return 1;
        }
    }
}
