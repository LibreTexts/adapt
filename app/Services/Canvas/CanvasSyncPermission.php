<?php

namespace App\Services\Canvas;

use App\Course;
use App\Exceptions\Handler;
use App\Jobs\ProcessCanvasAssignmentSync;
use App\LmsStatusCheck;
use App\Mail\CanvasSyncPermissionsNeeded;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Which schools' Canvas allows the two-way sync, kept up to date with as little by hand as possible.
 *
 *   - email:canvasSyncAdmins emails schools' Canvas admins what to enable on ADAPT's API key, with a link to confirm
 *     once it's done (CanvasSyncAdminController), which marks the school ready.  Instructors only see the sync
 *     switch at ready schools.
 *   - At a ready school, turning the sync on asks Canvas for the sync's endpoints (CanvasCourseContext::SYNC_SCOPES)
 *     if the instructor's token doesn't have them yet, and the usual "Grant Access" asks for them too.
 *   - If Canvas refuses them anyway (invalid_scope: the admin confirmed without making the change, or undid it),
 *     the school is marked not ready again and its admin is emailed (at most once a week, copying the instructor),
 *     and the usual "Grant Access" is retried without them, so it never stops working.
 * lms:canvasSyncReady lists where each school stands and can set it by hand.
 *
 * The optional endpoints for creating and renaming Canvas sections (CanvasSectionWrite) are asked for alongside the
 * sync's unless the school's key is known not to allow them; if Canvas refuses only those, the grant is retried
 * without them at once, and the school isn't held back.
 */
class CanvasSyncPermission
{
    /**
     * What ADAPT has always asked Canvas for (linking courses, creating and updating assignments).
     */
    const BASE_SCOPES = ['url:GET|/api/v1/courses',
        'url:GET|/api/v1/courses/:id',
        'url:GET|/api/v1/courses/:course_id/assignments',
        'url:POST|/api/v1/courses/:course_id/assignments',
        'url:PUT|/api/v1/courses/:course_id/assignments/:id',
        'url:DELETE|/api/v1/courses/:course_id/assignments/:id',
        'url:GET|/api/v1/courses/:course_id/assignment_groups',
        'url:POST|/api/v1/courses/:course_id/assignment_groups'];

    /**
     * Each of BASE_SCOPES as Canvas lists it on a developer key: [category, name] (see CanvasCourseContext::SYNC_SCOPE_DETAILS).
     */
    const BASE_SCOPE_DETAILS = [
        'url:GET|/api/v1/courses' => ['Courses', 'List your courses'],
        'url:GET|/api/v1/courses/:id' => ['Courses', 'Get a single course'],
        'url:GET|/api/v1/courses/:course_id/assignments' => ['Assignments', 'List assignments'],
        'url:POST|/api/v1/courses/:course_id/assignments' => ['Assignments', 'Create an assignment'],
        'url:PUT|/api/v1/courses/:course_id/assignments/:id' => ['Assignments', 'Edit an assignment'],
        'url:DELETE|/api/v1/courses/:course_id/assignments/:id' => ['Assignments', 'Delete an assignment'],
        'url:GET|/api/v1/courses/:course_id/assignment_groups' => ['Assignment Groups', 'List assignment groups'],
        'url:POST|/api/v1/courses/:course_id/assignment_groups' => ['Assignment Groups', 'Create an Assignment Group']];

    /**
     * The school's Canvas admin is asked at most this often.
     */
    const ADMIN_EMAIL_EVERY_DAYS = 7;

    /**
     * Marks the OAuth "state" of a request that asks for the sync's endpoints, so the access-granted page knows.
     */
    const SYNC_STATE_SUFFIX = '-sync';

    /**
     * Added after SYNC_STATE_SUFFIX when the request also asks for the optional section endpoints (CanvasSectionWrite).
     */
    const SECTIONS_STATE_SUFFIX = '-sections';

    /**
     * @param Course $course
     * @param object $lti_registration as Course::getLtiRegistration() returns it
     * @param bool $with_sync_scopes
     * @return string the Canvas page where the instructor grants ADAPT access
     */
    public static function oauthUrl(Course $course, $lti_registration, bool $with_sync_scopes): string
    {
        $scopes = $with_sync_scopes
            ? array_merge(self::BASE_SCOPES, CanvasCourseContext::SYNC_SCOPES)
            : self::BASE_SCOPES;
        //optional: creating and renaming Canvas sections, unless the school's key is known not to allow it
        $with_section_scopes = $with_sync_scopes && CanvasSectionWrite::shouldAsk($lti_registration);
        if ($with_section_scopes) {
            $scopes = array_merge($scopes, CanvasSectionWrite::SCOPES);
        }
        $redirect_uri = request()->getSchemeAndHttpHost() . "/instructors/courses/lms/access-granted";
        $state = $course->id . ($with_sync_scopes ? self::SYNC_STATE_SUFFIX : '')
            . ($with_section_scopes ? self::SECTIONS_STATE_SUFFIX : '');
        return $lti_registration->auth_server . "/login/oauth2/auth?client_id=$lti_registration->api_key"
            . "&redirect_uri=$redirect_uri&state=$state&response_type=code&scope=" . implode('%20', $scopes);
    }

    /**
     * @param Course $course
     * @param int|null $user_id the course's instructor by default
     * @return object|null their Canvas token for the course's school
     */
    public static function token(Course $course, ?int $user_id = null)
    {
        return DB::table('lms_access_tokens')
            ->where('user_id', $user_id ?: $course->user_id)
            ->where('school_id', $course->school_id)
            ->first();
    }

    /**
     * Whether turning the sync on has to go through Canvas first: the school isn't known to allow the sync, or the
     * instructor's token was granted without the sync's endpoints.
     *
     * @param Course $course
     * @return bool
     */
    public static function needsPermission(Course $course): bool
    {
        $lti_registration = $course->getLtiRegistration();
        if (!$course->lms_course_id || !$lti_registration || !CanvasCourseContext::syncAllowedForIss($lti_registration->iss)) {
            return false;
        }
        $token = self::token($course);
        return !CanvasCourseContext::isReady($lti_registration) || !$token || !$token->sync_scopes;
    }

    /**
     * Whether the school isn't ready yet but its Canvas admin has been asked (emailed, or Canvas refused an
     * instructor).  Instructors then see "Check again" instead of nothing: whether the admin has made the change can
     * only be found out by asking Canvas for the sync's endpoints again (a token's permissions are fixed when it's
     * granted), and a grant marks the school ready for everyone (granted()).
     *
     * @param object|null $lti_registration a row of lti_registrations
     * @return bool
     */
    public static function waitingOnAdmin($lti_registration): bool
    {
        return $lti_registration
            && !CanvasCourseContext::isReady($lti_registration)
            && (!empty($lti_registration->canvas_sync_refused_at) || !empty($lti_registration->canvas_sync_admin_emailed_at));
    }

    /**
     * Canvas granted the sync's endpoints: the school allows the sync.  The sync itself is turned on by the
     * instructor afterwards (CanvasSyncSettings.vue's "Turn on" popup), once they've chosen how the first sync goes.
     *
     * @param Course $course
     * @return void
     */
    public static function granted(Course $course): void
    {
        $lti_registration_id = self::registrationId($course);
        DB::table('lti_registrations')
            ->where('id', $lti_registration_id)
            ->update(['canvas_sync_ready' => 1, 'canvas_sync_refused_at' => null, 'canvas_sync_missing_scopes' => null]);
        DB::table('lms_access_tokens')
            ->where('user_id', $course->user_id)
            ->where('school_id', $course->school_id)
            ->update(['sync_scopes' => 1]);
        DB::table('courses')->where('id', $course->id)->update(['lms_sync_error' => null]);
        //turning the sync on is finished on the course page, where the instructor chooses how the first sync goes;
        //a course whose sync was already on (reconnecting) just carries on
        if ($course->fresh()->lms_sync_enabled) {
            ProcessCanvasAssignmentSync::dispatchIfSyncable($course->id);
        }
    }

    /**
     * Canvas refused the sync's endpoints: its API key doesn't allow them.  The school's Canvas admin is asked to
     * enable them (at most once a week).
     *
     * @param Course $course
     * @param User $instructor
     * @param string|null $error_description Canvas's message, which usually lists the endpoints it wouldn't grant
     * @param bool $with_section_scopes the request also asked for the optional section endpoints (CanvasSectionWrite)
     * @return array ['message' => what to tell the instructor, 'notified' => whether the admin has been emailed
     *               (now or within the week), 'retry' => true when only the optional section endpoints were (or may
     *               have been) refused: the school isn't marked not ready, and the grant should be asked for again
     *               without them]
     */
    public static function refused(Course $course, User $instructor, ?string $error_description = null, bool $with_section_scopes = false): array
    {
        $lti_registration_id = self::registrationId($course);
        $lti_registration = DB::table('lti_registrations')->where('id', $lti_registration_id)->first();
        $missing_scopes = self::scopesIn((string)$error_description);
        if (array_intersect($missing_scopes, CanvasSectionWrite::SCOPES)) {
            CanvasSectionWrite::refused($course);
        }
        if ($with_section_scopes && (!$missing_scopes || CanvasSectionWrite::onlySectionScopes($missing_scopes))) {
            //only the optional ones, or Canvas didn't say which: ask again without them before holding the school back
            CanvasSectionWrite::refused($course);
            return ['message' => '', 'notified' => false, 'retry' => true];
        }
        $missing_scopes = array_values(array_diff($missing_scopes, CanvasSectionWrite::SCOPES));
        DB::table('lti_registrations')
            ->where('id', $lti_registration_id)
            ->update(['canvas_sync_ready' => 0,
                'canvas_sync_refused_at' => now(),
                'canvas_sync_missing_scopes' => $missing_scopes ? json_encode($missing_scopes) : null]);
        DB::table('courses')->where('id', $course->id)->update(['lms_sync_enabled' => 0]);

        $message = "Your school's Canvas doesn't allow ADAPT's sync yet: your Canvas administrator needs to enable a few permissions for ADAPT. ";
        if (!$lti_registration->admin_email) {
            return ['message' => $message . 'Please contact us so we can reach them.', 'notified' => false];
        }
        $recently_emailed = $lti_registration->canvas_sync_admin_emailed_at
            && now()->subDays(self::ADMIN_EMAIL_EVERY_DAYS)->lt($lti_registration->canvas_sync_admin_emailed_at);
        if ($recently_emailed) {
            return ['message' => $message . "We've already sent them the details; once they've made the change, use \"Check again\" next to the Canvas sync on your course's assignments page.",
                'notified' => true];
        }
        try {
            $school = DB::table('schools')->where('id', $course->school_id)->value('name');
            Mail::to($lti_registration->admin_email)
                ->cc($instructor->email)
                ->send(new CanvasSyncPermissionsNeeded((int)$lti_registration_id, (string)$school,
                    trim("$instructor->first_name $instructor->last_name"),
                    $instructor->email,
                    $lti_registration->auth_server));
            DB::table('lti_registrations')
                ->where('id', $lti_registration_id)
                ->update(['canvas_sync_admin_emailed_at' => now()]);
            return ['message' => $message . "We've emailed them the details (with a copy to you); once they've made the change, use \"Check again\" next to the Canvas sync on your course's assignments page.",
                'notified' => true];
        } catch (Throwable $e) {
            (new Handler(app()))->report($e);
            return ['message' => $message . "We weren't able to email them, so please send them the request below.",
                'notified' => false];
        }
    }

    /**
     * The API endpoints named in a Canvas message, e.g. invalid_scope's "The following scopes were requested, but not
     * granted: url:GET|/api/v1/... url:POST|/api/v1/...".
     *
     * @param string $message
     * @return array
     */
    public static function scopesIn(string $message): array
    {
        preg_match_all('/url:(?:GET|POST|PUT|DELETE|PATCH)\|\/api\/v1\/[^\s,;"\']+/', urldecode($message), $matches);
        return array_values(array_unique(array_map(function ($scope) {
            return rtrim($scope, '.');
        }, $matches[0])));
    }

    /**
     * Emails a school's Canvas admin what to enable, without an instructor named (email:canvasSyncAdmins and the
     * LMS Status tab's button).
     *
     * @param object $lti_registration a row of lti_registrations
     * @param bool $force send even if ready or emailed within the week
     * @return array ['type' => 'success'|'skipped'|'error', 'message' => string]
     */
    public static function emailAdmin($lti_registration, bool $force = false): array
    {
        if (!$lti_registration->admin_email) {
            return ['type' => 'error', 'message' => 'There is no admin email for this school.'];
        }
        //only when their Canvas is up: the latest LMS status check (check:lmsStatus); never overridden by $force
        $status = self::latestLmsStatus((int)$lti_registration->id);
        if ($status !== LmsStatusCheck::UP) {
            return ['type' => 'skipped',
                'message' => $status
                    ? "Their Canvas's latest status check is \"" . str_replace('_', ' ', $status) . "\", not up, so the admin wasn't emailed."
                    : "Their Canvas hasn't had a status check yet, so the admin wasn't emailed."];
        }
        if (!$force) {
            if ($lti_registration->canvas_sync_ready) {
                return ['type' => 'skipped', 'message' => 'This school is already set up for the sync.'];
            }
            if ($lti_registration->canvas_sync_admin_emailed_at
                && now()->subDays(self::ADMIN_EMAIL_EVERY_DAYS)->lt($lti_registration->canvas_sync_admin_emailed_at)) {
                return ['type' => 'skipped',
                    'message' => "The admin was already emailed on $lti_registration->canvas_sync_admin_emailed_at (UTC), within the last "
                        . self::ADMIN_EMAIL_EVERY_DAYS . ' days.'];
            }
        }
        try {
            $school = DB::table('lti_schools')
                ->join('schools', 'lti_schools.school_id', '=', 'schools.id')
                ->where('lti_schools.lti_registration_id', $lti_registration->id)
                ->value('schools.name');
            Mail::to($lti_registration->admin_email)->send(new CanvasSyncPermissionsNeeded((int)$lti_registration->id,
                (string)$school, '', '', $lti_registration->auth_server));
            DB::table('lti_registrations')
                ->where('id', $lti_registration->id)
                ->update(['canvas_sync_admin_emailed_at' => now()]);
            return ['type' => 'success', 'message' => "Emailed $lti_registration->admin_email."];
        } catch (Throwable $e) {
            (new Handler(app()))->report($e);
            return ['type' => 'error', 'message' => "The email couldn't be sent: {$e->getMessage()}"];
        }
    }

    /**
     * @param int $lti_registration_id
     * @return string|null 'up', 'down' or 'auth_error' from the latest LMS status check; null if never checked
     */
    public static function latestLmsStatus(int $lti_registration_id): ?string
    {
        return DB::table('lms_status_checks')
            ->where('lti_registration_id', $lti_registration_id)
            ->orderByDesc('checked_at')
            ->value('status');
    }

    /**
     * The school's Canvas admin and a ready-to-send email asking them to enable the sync, for an instructor to send
     * themselves when ADAPT couldn't.
     *
     * @param Course $course
     * @return array ['admin_email' => ?string, 'mailto' => ?string]
     */
    public static function adminContact(Course $course): array
    {
        $lti_registration = DB::table('lti_registrations')->where('id', self::registrationId($course))->first();
        if (!$lti_registration || !$lti_registration->admin_email) {
            return ['admin_email' => null, 'mailto' => null];
        }
        $subject = "Please enable the Canvas sync permissions on ADAPT's API key";
        $body = "Hello,\n\nI'd like to use ADAPT's two-way sync with Canvas in my course. Canvas refused because ADAPT's "
            . "API developer key doesn't yet allow the endpoints the sync uses. Could you enable them?\n\n"
            . self::adminInstructions($lti_registration->auth_server, (string)$lti_registration->api_key)
            . "\nThank you!";
        return ['admin_email' => $lti_registration->admin_email,
            'mailto' => 'mailto:' . $lti_registration->admin_email
                . '?subject=' . rawurlencode($subject) . '&body=' . rawurlencode($body)];
    }

    /**
     * What a Canvas admin does to allow the sync, as plain text.
     *
     * @param string $canvas_url
     * @param string $api_key_id ADAPT's API developer key's client ID (lti_registrations.api_key)
     * @return string
     */
    public static function adminInstructions(string $canvas_url, string $api_key_id = ''): string
    {
        return "1. In Canvas (" . rtrim($canvas_url, '/') . "), go to Admin, choose the root account, then Developer Keys.\n"
            . "2. Edit ADAPT's API key (not the LTI key)"
            . ($api_key_id ? ": the one whose ID (in the Details column) is $api_key_id" : '') . ".\n"
            . "3. If \"Enforce Scopes\" is off, there's nothing to change (please don't turn it on just for this: that blocks every endpoint not checked). If it's on, tick \"Allow Include Parameters\" (next to the Enforce Scopes toggle; without it Canvas leaves out the section and student details ADAPT needs), and check each scope below. Type part of its endpoint (e.g. overrides, sections, group_categories, rubrics) into the \"Search endpoints\" box at the top right, or open its category with the > arrow. Please don't check a category's own box or \"Read only\": those select every endpoint in the category. Check the whole path, not just the end: Canvas lists look-alikes side by side (e.g. /api/v1/sections/:section_id/assignments/... next to /api/v1/courses/:course_id/assignments/..., or /api/v1/accounts/:account_id/rubrics next to /api/v1/courses/:course_id/rubrics), and only the exact path below counts.\n"
            . self::scopesByCategoryText()
            . "4. Save.\n"
            . "(Newer versions of Canvas also have \"Paste Scopes\"; if yours does, these can be pasted instead:)\n"
            . implode("\n", CanvasCourseContext::SYNC_SCOPES) . "\n"
            . "\nOptional: " . self::OPTIONAL_SECTIONS_TEXT . " To allow it, also check:\n"
            . implode('', array_map(function ($scope) {
                return '     - ' . CanvasSectionWrite::SCOPE_DETAILS[$scope][1] . " ($scope)\n";
            }, CanvasSectionWrite::SCOPES));
    }

    /**
     * What the optional section endpoints are for, for admins.
     */
    const OPTIONAL_SECTIONS_TEXT = "ADAPT can also create and rename sections in your instructors' Canvas courses, so a section added in ADAPT appears in Canvas too. It never moves students between Canvas sections. The sync works the same without this: ADAPT then only matches its sections with the ones already in Canvas, and instructors create any new section in Canvas themselves.";

    /**
     * @return array [category => [['name' => ..., 'scope' => ...], ...]] in Canvas's (alphabetical) order
     */
    public static function scopesByCategory(): array
    {
        $grouped = [];
        foreach (CanvasCourseContext::SYNC_SCOPES as $scope) {
            [$category, $name] = CanvasCourseContext::SYNC_SCOPE_DETAILS[$scope] ?? ['Other', $scope];
            $grouped[$category][] = ['name' => $name, 'scope' => $scope];
        }
        ksort($grouped);
        return $grouped;
    }

    /**
     * How Canvas's developer key page names each sync scope ("Category: name"), for the admin's setup page.
     *
     * @return array [scope => label]
     */
    public static function scopeNames(): array
    {
        $names = [];
        foreach (CanvasCourseContext::SYNC_SCOPE_DETAILS as $scope => [$category, $name]) {
            $names[$scope] = "$category: $name";
        }
        return $names;
    }

    /**
     * @return string
     */
    private static function scopesByCategoryText(): string
    {
        $text = '';
        foreach (self::scopesByCategory() as $category => $scopes) {
            $text .= "   $category:\n";
            foreach ($scopes as $scope) {
                $text .= "     - {$scope['name']} ({$scope['scope']})\n";
            }
        }
        return $text;
    }

    /**
     * @param Course $course
     * @return int|null
     */
    public static function registrationId(Course $course): ?int
    {
        $id = DB::table('lti_schools')->where('school_id', $course->school_id)->value('lti_registration_id');
        return $id ? (int)$id : null;
    }
}
