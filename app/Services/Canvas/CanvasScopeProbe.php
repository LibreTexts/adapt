<?php

namespace App\Services\Canvas;

use App\Exceptions\Handler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Finds out which of ADAPT's scopes a school's API key allows, without an instructor or the school's admin.
 *
 * Canvas checks the scopes asked for on its "grant access" page against the developer key before anyone signs in:
 * a scope the key doesn't allow sends the browser straight back to ADAPT with error=invalid_scope (naming the
 * scopes), and otherwise Canvas goes on to its sign-in page.  So ADAPT asks for every scope it uses (its usual
 * ones, the sync's, and the optional section ones), doesn't follow the redirect, and reads where Canvas sends it.
 * Nothing is granted and nobody is signed in.  Canvas doesn't always name the scopes it refuses (e.g. one it doesn't recognize): then each
 * scope is asked for on its own, to find out which.
 *
 * Run hourly (check:canvasScopes), when an instructor at a school that isn't fully set up opens a course's sync
 * (at most every few minutes), and from LMS Status ("Check now").  Only a clear answer changes anything: a school
 * is marked ready or not ready (CanvasCourseContext::isReady), with the scopes Canvas named as missing, and as
 * allowing the optional section scopes or not (CanvasSectionWrite).  "Allow Include Parameters" can't be seen
 * this way; a sync notices that (CanvasCourseContext::noteIncludes).
 */
class CanvasScopeProbe
{
    const ALLOWED = 'allowed';
    const MISSING = 'missing';
    const UNKNOWN = 'unknown';

    /** Instructors' page loads check a school at most this often */
    const ON_DEMAND_EVERY_SECONDS = 300;

    /**
     * @param object $lti_registration a row of lti_registrations
     * @return array ['result' => ALLOWED|MISSING|UNKNOWN, 'missing' => [scopes], 'note' => ?string]
     */
    public static function probe($lti_registration): array
    {
        if (empty($lti_registration->api_key) || empty($lti_registration->auth_server)) {
            return ['result' => self::UNKNOWN, 'missing' => [], 'note' => 'The school has no API key on file.'];
        }
        $scopes = array_merge(CanvasSyncPermission::BASE_SCOPES, CanvasCourseContext::SYNC_SCOPES, CanvasSectionWrite::SCOPES);
        $answer = self::_ask($lti_registration, $scopes);
        if ($answer['result'] !== 'refused') {
            return $answer['result'] === 'allowed'
                ? ['result' => self::ALLOWED, 'missing' => [], 'note' => null]
                : ['result' => self::UNKNOWN, 'missing' => [], 'note' => $answer['note']];
        }
        if ($answer['missing']) {
            return ['result' => self::MISSING, 'missing' => $answer['missing'], 'note' => null];
        }
        //Canvas refused without naming the scopes (e.g. one it doesn't recognize): ask for each one
        //on its own, which takes a few seconds but says exactly what the key is missing
        $missing = [];
        foreach ($scopes as $scope) {
            $one = self::_ask($lti_registration, [$scope]);
            if ($one['result'] === 'refused') {
                $missing[] = $scope;
            } else if ($one['result'] === 'unknown') {
                return ['result' => self::UNKNOWN, 'missing' => [],
                    'note' => "Canvas refused some scopes but didn't say which, and checking them one at a time didn't finish: {$one['note']}"];
            }
        }
        return $missing
            ? ['result' => self::MISSING, 'missing' => $missing, 'note' => null]
            : ['result' => self::UNKNOWN, 'missing' => [], 'note' => "Canvas refused the scopes together but allowed each one on its own."];
    }

    /**
     * Asks Canvas's grant page for these scopes and reads where it sends the browser.
     *
     * @param object $lti_registration
     * @param array $scopes
     * @return array ['result' => 'allowed'|'refused'|'unknown', 'missing' => [scopes Canvas named], 'note' => ?string]
     */
    private static function _ask($lti_registration, array $scopes): array
    {
        $redirect_uri = self::redirectUri();
        $url = rtrim($lti_registration->auth_server, '/') . '/login/oauth2/auth?' . http_build_query([
                'client_id' => $lti_registration->api_key,
                'response_type' => 'code',
                'redirect_uri' => $redirect_uri,
                'scope' => implode(' ', $scopes)], '', '&', PHP_QUERY_RFC3986);
        try {
            $http = Http::withoutRedirecting()
                ->timeout(10)
                ->withHeaders(['User-Agent' => 'ADAPT https://adapt.libretexts.org/ (adapt@libretexts.org)']);
            if (app()->environment('local')) {
                $http = $http->withOptions(['verify' => false]);
            }
            $response = $http->get($url);
        } catch (Throwable $e) {
            //the message ends with the whole address asked for (every scope): leave that out
            $reason = preg_replace('/\s*\(see https?:[^)]*\).*$|\s+for https?:\/\/\S+.*$/s', '', $e->getMessage());
            return ['result' => 'unknown', 'missing' => [],
                'note' => "Couldn't reach Canvas at {$lti_registration->auth_server}: $reason"];
        }
        $location = (string)$response->header('Location');
        if (!$response->redirect() || $location === '') {
            return ['result' => 'unknown', 'missing' => [],
                'note' => "Canvas answered {$response->status()} instead of a redirect (is ADAPT's redirect URI, $redirect_uri, on the key?)."];
        }
        if (strpos($location, $redirect_uri) !== 0) {
            //on to Canvas's sign-in: every scope asked for is allowed
            return ['result' => 'allowed', 'missing' => [], 'note' => null];
        }
        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
        if (($query['error'] ?? '') !== 'invalid_scope') {
            return ['result' => 'unknown', 'missing' => [],
                'note' => 'Canvas said: ' . ($query['error_description'] ?? $query['error'] ?? 'no reason given')];
        }
        return ['result' => 'refused', 'missing' => CanvasSyncPermission::scopesIn((string)($query['error_description'] ?? '')), 'note' => null];
    }

    /**
     * Checks a school and saves what Canvas said.
     *
     * @param int $lti_registration_id
     * @return array probe()'s answer, plus 'changed' => what changed, in words (empty if nothing)
     */
    public static function check(int $lti_registration_id): array
    {
        $lti_registration = DB::table('lti_registrations')->where('id', $lti_registration_id)->first();
        if (!$lti_registration) {
            return ['result' => self::UNKNOWN, 'missing' => [], 'note' => 'No such school.', 'changed' => []];
        }
        $answer = self::probe($lti_registration);
        $update = ['canvas_scopes_checked_at' => now(),
            'canvas_scopes_check_note' => $answer['note'] === null ? null : mb_substr($answer['note'], 0, 500)];
        $changed = [];
        if ($answer['result'] !== self::UNKNOWN) {
            $sections_allowed = !array_intersect($answer['missing'], CanvasSectionWrite::SCOPES);
            $sync_missing = array_values(array_diff($answer['missing'], CanvasSectionWrite::SCOPES));
            $ready = !$sync_missing;
            $update['canvas_sections_scopes'] = $sections_allowed ? 1 : 0;
            $update['canvas_sync_ready'] = $ready ? 1 : 0;
            $update['canvas_sync_missing_scopes'] = $sync_missing ? json_encode($sync_missing) : null;
            if ($ready) {
                $update['canvas_sync_refused_at'] = null;
            } elseif (empty($lti_registration->canvas_sync_refused_at)) {
                $update['canvas_sync_refused_at'] = now();
            }
            if ((bool)$lti_registration->canvas_sync_ready !== $ready) {
                $changed[] = $ready ? 'now ready for the sync' : 'no longer ready for the sync';
            }
            $sections_before = $lti_registration->canvas_sections_scopes === null ? null : (bool)$lti_registration->canvas_sections_scopes;
            if ($sections_before !== $sections_allowed) {
                $changed[] = $sections_allowed ? 'creating sections now allowed' : 'creating sections not allowed';
            }
        }
        DB::table('lti_registrations')->where('id', $lti_registration_id)->update($update);
        return $answer + ['changed' => $changed];
    }

    /**
     * For instructors' page loads: checks a school that isn't fully set up, at most every few minutes.
     *
     * @param object|null $lti_registration a row of lti_registrations
     * @return void
     */
    public static function checkIfUnsettled($lti_registration): void
    {
        if (!self::isUnsettled($lti_registration)) {
            return;
        }
        //Course::getLtiRegistration() joins lti_schools, whose lti_registration_id is the school's registration
        $id = (int)($lti_registration->lti_registration_id ?? $lti_registration->id ?? 0);
        if (!$id || !Cache::add("canvas-scope-probe-$id", 1, self::ON_DEMAND_EVERY_SECONDS)) {
            return;
        }
        try {
            self::check($id);
        } catch (Throwable $e) {
            (new Handler(app()))->report($e);
        }
    }

    /**
     * Worth checking when an instructor opens a course: the school isn't ready, or whether it allows the optional
     * section scopes isn't known yet.  (A clear yes or no is left to the hourly check.)
     *
     * @param object|null $lti_registration a row of lti_registrations
     * @return bool
     */
    public static function isUnsettled($lti_registration): bool
    {
        return $lti_registration
            && CanvasCourseContext::syncAllowedForIss($lti_registration->iss ?? null)
            && (empty($lti_registration->canvas_sync_ready) || ($lti_registration->canvas_sections_scopes ?? null) === null);
    }

    /**
     * Must be one of the key's redirect URIs, as for a real grant (CanvasSyncPermission::oauthUrl).
     *
     * @return string
     */
    public static function redirectUri(): string
    {
        $host = app()->runningInConsole() ? rtrim((string)config('app.url'), '/') : request()->getSchemeAndHttpHost();
        return "$host/instructors/courses/lms/access-granted";
    }
}
