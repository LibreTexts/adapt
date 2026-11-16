<?php

namespace App\Http\Controllers;

use App\Course;
use App\Exceptions\Handler;
use App\LmsStatusCheck;
use App\LmsStatusProbe;
use App\Services\Canvas\CanvasCourseContext;
use App\Services\Canvas\CanvasSyncPermission;
use App\Services\Canvas\CanvasSectionWrite;
use App\Services\Canvas\CanvasScopeProbe;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Read-only data for the LMS Status tab on LTI Integrations. Written by check:lmsStatus; see LmsStatusProbe.
 */
class LmsStatusController extends Controller
{
    /** Matches the schedule in Console\Kernel. Only used for display. */
    const CADENCE_MINUTES = 10;

    /** How many recent checks each card's sparkline shows (36 x 10 min = 6 hours). */
    const SPARKLINE_POINTS = 36;

    /**
     * The latest run (or the run at ?at=<checked_at>) for every school, plus the timeline of all retained runs.
     *
     * @param Request $request
     * @param LmsStatusProbe $probe
     * @return array
     */
    public function index(Request $request, LmsStatusProbe $probe): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('manageLmsOutage', Course::class);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        try {
            $retentionHours = max(1, (int)config('myconfig.lms_status_retention_hours', 72));
            $since = Carbon::now()->subHours($retentionHours);

            $timeline = DB::table('lms_status_checks')
                ->where('checked_at', '>=', $since)
                ->select('checked_at',
                    DB::raw("SUM(CASE WHEN status = 'up' THEN 1 ELSE 0 END) AS up"),
                    DB::raw("SUM(CASE WHEN status = 'down' THEN 1 ELSE 0 END) AS down"),
                    DB::raw("SUM(CASE WHEN status = 'auth_error' THEN 1 ELSE 0 END) AS auth_error"))
                ->groupBy('checked_at')
                ->orderBy('checked_at')
                ->get()
                ->map(function ($run) {
                    return [
                        'checked_at' => Carbon::parse($run->checked_at)->toIso8601String(),
                        'up' => (int)$run->up,
                        'down' => (int)$run->down,
                        'auth_error' => (int)$run->auth_error,
                    ];
                })->values();

            $response['type'] = 'success';
            $response['retention_hours'] = $retentionHours;
            $response['cadence_minutes'] = self::CADENCE_MINUTES;
            $response['lms_labels'] = LmsStatusProbe::LMS_LABELS;
            $response['timeline'] = $timeline;
            $response['latest_checked_at'] = $timeline->isNotEmpty() ? $timeline->last()['checked_at'] : null;
            $response['viewing_checked_at'] = null;
            $response['schools'] = [];
            $response['summary'] = ['total' => 0, 'up' => 0, 'down' => 0, 'auth_error' => 0, 'avg_response_ms' => null];
            if ($timeline->isEmpty()) {
                return $response;
            }

            $runAt = $request->query('at')
                ? Carbon::parse($request->query('at'))
                : Carbon::parse($response['latest_checked_at']);
            $rows = LmsStatusCheck::where('checked_at', $runAt)->get();
            if ($rows->isEmpty()) {
                $response['type'] = 'error';
                $response['message'] = 'There is no check at that time.';
                return $response;
            }
            $response['viewing_checked_at'] = $runAt->toIso8601String();

            $registrations = $probe->registrations()->keyBy('id');
            $uptime = DB::table('lms_status_checks')
                ->where('checked_at', '>=', $since)
                ->select('lti_registration_id',
                    DB::raw('COUNT(*) AS checks'),
                    DB::raw("SUM(CASE WHEN status = 'up' THEN 1 ELSE 0 END) AS up_checks"))
                ->groupBy('lti_registration_id')
                ->get()
                ->keyBy('lti_registration_id');
            $sparklines = DB::table('lms_status_checks')
                ->where('checked_at', '<=', $runAt)
                ->where('checked_at', '>', $runAt->copy()->subMinutes(self::CADENCE_MINUTES * self::SPARKLINE_POINTS))
                ->orderBy('checked_at')
                ->get(['lti_registration_id', 'status', 'response_ms'])
                ->groupBy('lti_registration_id');

            //whether each Canvas school's admin has enabled ADAPT's sync permissions (App\Services\Canvas)
            $canvas_sync = DB::table('lti_registrations')
                ->whereIn('id', $rows->pluck('lti_registration_id'))
                ->get()
                ->keyBy('id')
                ->map(function ($registration) {
                    return CanvasCourseContext::isCanvas($registration->iss) && $registration->api_key
                        ? ['ready' => (bool)$registration->canvas_sync_ready,
                            'refused_at' => $registration->canvas_sync_refused_at
                                ? Carbon::parse($registration->canvas_sync_refused_at)->toIso8601String() : null,
                            'admin_emailed_at' => $registration->canvas_sync_admin_emailed_at
                                ? Carbon::parse($registration->canvas_sync_admin_emailed_at)->toIso8601String() : null,
                            'admin_email' => $registration->admin_email,
                            //a sync found the key dropping include parameters ("Allow Include Parameters" off)
                            'includes_blocked_at' => !empty($registration->canvas_sync_includes_blocked_at)
                                ? Carbon::parse($registration->canvas_sync_includes_blocked_at)->toIso8601String() : null,
                            'api_key_id' => $registration->api_key,
                            //what Canvas said it wouldn't grant the last time it refused (null: not known)
                            'missing_scopes' => $registration->canvas_sync_missing_scopes
                                ? json_decode($registration->canvas_sync_missing_scopes, true) : null,
                            //every scope ADAPT asks for: its usual ones (linking, grades) and the sync's
                            'required_scopes' => array_merge(
                                array_map(function ($scope) {
                                    [$category, $name] = CanvasSyncPermission::BASE_SCOPE_DETAILS[$scope] ?? ['Other', $scope];
                                    return ['scope' => $scope, 'category' => $category, 'label' => $name, 'sync' => false];
                                }, CanvasSyncPermission::BASE_SCOPES),
                                array_map(function ($scope) {
                                    [$category, $name] = CanvasCourseContext::SYNC_SCOPE_DETAILS[$scope] ?? ['Other', $scope];
                                    return ['scope' => $scope, 'category' => $category, 'label' => $name, 'sync' => true];
                                }, CanvasCourseContext::SYNC_SCOPES)),
                            //optional: creating and renaming Canvas sections; null = not known yet, true/false
                            'sections_scopes' => $registration->canvas_sections_scopes === null ? null : (bool)$registration->canvas_sections_scopes,
                            'optional_scopes' => array_map(function ($scope) {
                                [$category, $name] = CanvasSectionWrite::SCOPE_DETAILS[$scope];
                                return ['scope' => $scope, 'category' => $category, 'label' => $name];
                            }, CanvasSectionWrite::SCOPES),
                            //when ADAPT last asked Canvas which scopes the key allows (CanvasScopeProbe), and why it
                            //couldn't tell, if it couldn't
                            'scopes_checked_at' => !empty($registration->canvas_scopes_checked_at)
                                ? Carbon::parse($registration->canvas_scopes_checked_at)->toIso8601String() : null,
                            'scopes_check_note' => $registration->canvas_scopes_check_note ?? null,
                            'campus_id' => $registration->campus_id]
                        : null;
                });
            $schools = $rows->map(function ($row) use ($registrations, $uptime, $sparklines, $canvas_sync) {
                $registration = $registrations[$row->lti_registration_id] ?? null;
                $stats = $uptime[$row->lti_registration_id] ?? null;
                $points = $sparklines[$row->lti_registration_id] ?? collect();
                return [
                    'id' => $row->lti_registration_id,
                    'lms' => $registration ? $registration->lms : LmsStatusProbe::OTHER,
                    'name' => $registration ? $registration->name : "Registration #$row->lti_registration_id (no longer active)",
                    'base_url' => $registration ? $registration->base_url : null,
                    'token_url' => $registration ? $registration->auth_token_url : null,
                    'site_check_url' => $registration ? $registration->site_check_url : null,
                    'status' => $row->status,
                    'http_code' => $row->http_code,
                    'response_ms' => $row->response_ms,
                    'error' => $row->error,
                    'canvas_sync' => $canvas_sync[$row->lti_registration_id] ?? null,
                    'uptime_pct' => $stats && $stats->checks ? round(100 * $stats->up_checks / $stats->checks, 1) : null,
                    'checks' => $stats ? (int)$stats->checks : 0,
                    'sparkline' => $points->map(function ($point) {
                        return ['status' => $point->status, 'ms' => $point->response_ms];
                    })->values(),
                ];
            })->sortBy(function ($school) {
                // problems first, then alphabetical
                $order = ['down' => 0, 'auth_error' => 1, 'up' => 2];
                return ($order[$school['status']] ?? 3) . strtolower($school['name']);
            })->values();

            $upTimes = $rows->where('status', LmsStatusCheck::UP)->pluck('response_ms')->filter(function ($ms) {
                return $ms !== null;
            });
            $response['schools'] = $schools;
            $response['summary'] = [
                'total' => $rows->count(),
                'up' => $rows->where('status', LmsStatusCheck::UP)->count(),
                'down' => $rows->where('status', LmsStatusCheck::DOWN)->count(),
                'auth_error' => $rows->where('status', LmsStatusCheck::AUTH_ERROR)->count(),
                'avg_response_ms' => $upTimes->isNotEmpty() ? (int)round($upTimes->avg()) : null,
            ];
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['type'] = 'error';
            $response['message'] = 'We were unable to get the LMS status.  Please try again or contact us for assistance.';
        }
        return $response;
    }

    /**
     * Every retained check for one school, for the detail view.
     *
     * @param int $ltiRegistrationId
     * @return array
     */
    public function history(int $ltiRegistrationId): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('manageLmsOutage', Course::class);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        try {
            $response['history'] = LmsStatusCheck::where('lti_registration_id', $ltiRegistrationId)
                ->orderBy('checked_at')
                ->get()
                ->map(function ($check) {
                    return [
                        'checked_at' => $check->checked_at->toIso8601String(),
                        'status' => $check->status,
                        'http_code' => $check->http_code,
                        'response_ms' => $check->response_ms,
                        'error' => $check->error,
                    ];
                });
            $response['type'] = 'success';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = 'We were unable to get the history for that school.  Please try again or contact us for assistance.';
        }
        return $response;
    }

    /**
     * The LMS Status tab's "Check now" button: asks the school's Canvas which of ADAPT's scopes its key allows
     * (CanvasScopeProbe), and saves the answer.
     *
     * @param int $ltiRegistrationId
     * @return array
     */
    public function checkCanvasScopes(int $ltiRegistrationId): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('manageLmsOutage', Course::class);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        $lti_registration = DB::table('lti_registrations')->where('id', $ltiRegistrationId)->first();
        if (!$lti_registration || !CanvasCourseContext::isCanvas($lti_registration->iss)) {
            $response['message'] = 'That is not a Canvas school.';
            return $response;
        }
        try {
            $answer = CanvasScopeProbe::check($ltiRegistrationId);
        } catch (Exception $e) {
            (new Handler(app()))->report($e);
            $response['message'] = "The check couldn't run: {$e->getMessage()}";
            return $response;
        }
        if ($answer['result'] === CanvasScopeProbe::UNKNOWN) {
            $response['type'] = 'info';
            $response['message'] = "Canvas didn't give a clear answer, so nothing changed. {$answer['note']}";
            return $response;
        }
        $response['type'] = 'success';
        $response['message'] = $answer['result'] === CanvasScopeProbe::ALLOWED
            ? 'The key allows every scope ADAPT asks for, including the optional ones.'
            : 'Canvas named ' . count($answer['missing']) . ' scope' . (count($answer['missing']) === 1 ? '' : 's') . ' the key doesn\'t allow.';
        if ($answer['changed']) {
            $response['message'] .= ' Changed: ' . implode(', ', $answer['changed']) . '.';
        }
        return $response;
    }

    /**
     * The LMS Status tab's "Email the admin" button: emails the school's Canvas admin what to enable for the sync.
     *
     * @param Request $request
     * @param int $ltiRegistrationId
     * @return array
     */
    public function emailCanvasSyncAdmin(Request $request, int $ltiRegistrationId): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('manageLmsOutage', Course::class);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        $lti_registration = DB::table('lti_registrations')->where('id', $ltiRegistrationId)->first();
        if (!$lti_registration || !CanvasCourseContext::isCanvas($lti_registration->iss)) {
            $response['message'] = 'That is not a Canvas school.';
            return $response;
        }
        $result = CanvasSyncPermission::emailAdmin($lti_registration, (bool)$request->force);
        $response['type'] = $result['type'] === 'skipped' ? 'info' : $result['type'];
        $response['skipped'] = $result['type'] === 'skipped';
        $response['message'] = $result['message'];
        $response['admin_emailed_at'] = DB::table('lti_registrations')->where('id', $ltiRegistrationId)->value('canvas_sync_admin_emailed_at');
        if ($response['admin_emailed_at']) {
            $response['admin_emailed_at'] = Carbon::parse($response['admin_emailed_at'])->toIso8601String();
        }
        return $response;
    }
}
