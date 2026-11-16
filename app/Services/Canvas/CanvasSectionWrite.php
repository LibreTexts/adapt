<?php

namespace App\Services\Canvas;

use App\Course;
use App\Section;
use Exception;
use Illuminate\Support\Facades\DB;

/**
 * Optional: creating and renaming Canvas sections from ADAPT, for schools whose Canvas admin allows it.
 *
 * The sync works without this; sections then go one way (ADAPT sections are matched with Canvas sections, never
 * sent there).  Whether a school allows it is found out without anyone doing anything by hand:
 *   - While the school's answer isn't known (lti_registrations.canvas_sections_scopes null), a grant that asks for
 *     the sync's endpoints asks for these too (CanvasSyncPermission::oauthUrl).
 *   - If Canvas grants them, the school is marked as allowing it (1) and the instructor's token has them
 *     (lms_access_tokens.sections_scopes).
 *   - If Canvas refuses only these, the school is marked as not allowing it (0) and the grant is retried at once
 *     without them, so the instructor just sees the usual grant go through (CanvasSyncPermission::refused).
 *   - A school marked 0 isn't asked again until an instructor uses "Check again" or the admin confirms the email's
 *     link (CanvasSyncAdminController), which puts it back to "not known".
 *   - CanvasScopeProbe also reads the school's answer straight from Canvas (hourly, and when an instructor opens a
 *     course at a school that isn't fully set up), without anyone granting anything.
 * Students are never moved between Canvas sections: Canvas would need their enrollments deleted and re-created,
 * which a school's student information system often undoes, and many schools don't let teachers do it.
 */
class CanvasSectionWrite
{
    const SCOPES = ['url:POST|/api/v1/courses/:course_id/sections',
        'url:PUT|/api/v1/sections/:id'];

    /**
     * Each of SCOPES as Canvas lists it on a developer key: [category, name].
     */
    const SCOPE_DETAILS = [
        'url:POST|/api/v1/courses/:course_id/sections' => ['Sections', 'Create course section'],
        'url:PUT|/api/v1/sections/:id' => ['Sections', 'Edit a section']];

    const ALLOWED = 'allowed';
    const ASK = 'ask';
    const RECONNECT = 'reconnect';
    const NOT_ALLOWED = 'not_allowed';

    /**
     * @param Course $course
     * @return string|null ALLOWED (ADAPT can create and rename this course's Canvas sections), RECONNECT (the school
     *                     allows it, but the instructor's Canvas access was granted without it), ASK (not known
     *                     whether the school allows it), NOT_ALLOWED (the school's API key doesn't allow it); null
     *                     when the course can't be synced (the sync
     *                     itself may still be off: sections can be matched while turning it on)
     */
    public static function status(Course $course): ?string
    {
        if (CanvasCourseContext::notSyncableReason($course, true) !== null) {
            return null;
        }
        $token = CanvasSyncPermission::token($course);
        if ($token && !empty($token->sections_scopes)) {
            return self::ALLOWED;
        }
        $lti_registration = DB::table('lti_registrations')
            ->where('id', CanvasSyncPermission::registrationId($course))
            ->first();
        if (!$lti_registration || ($lti_registration->canvas_sections_scopes ?? null) === null) {
            return self::ASK;
        }
        return (int)$lti_registration->canvas_sections_scopes === 1 ? self::RECONNECT : self::NOT_ALLOWED;
    }

    /**
     * @param object|null $lti_registration a row of lti_registrations
     * @return bool whether a grant should ask for SCOPES: unless the school's key is known not to allow them
     */
    public static function shouldAsk($lti_registration): bool
    {
        return !$lti_registration
            || !property_exists($lti_registration, 'canvas_sections_scopes')
            || $lti_registration->canvas_sections_scopes === null
            || (int)$lti_registration->canvas_sections_scopes !== 0;
    }

    /**
     * @param array $scopes endpoints Canvas wouldn't grant
     * @return bool whether they're all (and only) the optional section ones
     */
    public static function onlySectionScopes(array $scopes): bool
    {
        return $scopes && !array_diff($scopes, self::SCOPES);
    }

    /**
     * "Check again": the school may have allowed it since.  Asked for at the instructor's next grant.
     *
     * @param Course $course
     * @return void
     */
    public static function checkAgain(Course $course): void
    {
        DB::table('lti_registrations')
            ->where('id', CanvasSyncPermission::registrationId($course))
            ->where('canvas_sections_scopes', 0)
            ->update(['canvas_sections_scopes' => null]);
    }

    /**
     * Canvas granted the instructor's request, with these endpoints.
     *
     * @param Course $course
     * @param int $user_id
     * @return void
     */
    public static function granted(Course $course, int $user_id): void
    {
        DB::table('lti_registrations')
            ->where('id', CanvasSyncPermission::registrationId($course))
            ->update(['canvas_sections_scopes' => 1]);
        DB::table('lms_access_tokens')
            ->where('user_id', $user_id)
            ->where('school_id', $course->school_id)
            ->update(['sections_scopes' => 1]);
    }

    /**
     * Canvas refused these endpoints: the school's key doesn't allow them.
     *
     * @param Course $course
     * @return void
     */
    public static function refused(Course $course): void
    {
        DB::table('lti_registrations')
            ->where('id', CanvasSyncPermission::registrationId($course))
            ->update(['canvas_sections_scopes' => 0]);
        DB::table('lms_access_tokens')
            ->where('school_id', $course->school_id)
            ->update(['sections_scopes' => 0]);
    }

    /**
     * Creates a section in the course's Canvas course.
     *
     * @param Course $course
     * @param string $name
     * @return array ['type' => 'success', 'id' => Canvas section id] or ['type' => 'error', 'message' => why, in
     *               words for the instructor]
     * @throws Exception
     */
    public function create(Course $course, string $name): array
    {
        if (self::status($course) !== self::ALLOWED) {
            return ['type' => 'error', 'message' => "ADAPT doesn't have permission to create sections in your Canvas course."];
        }
        $context = new CanvasCourseContext($course);
        $result = $context->api->createSection($context->lmsCourseId(), $name);
        if ($result['type'] !== 'success' || !isset($result['message']['id'])) {
            return ['type' => 'error', 'message' => $this->_explain($course, (string)($result['message'] ?? ''), 'create the section')];
        }
        return ['type' => 'success', 'id' => (string)$result['message']['id']];
    }

    /**
     * Renames the Canvas section matched with an ADAPT section.
     *
     * @param Section $section
     * @param string $name
     * @return array ['type' => 'success'] or ['type' => 'error', 'message' => why, in words for the instructor]
     * @throws Exception
     */
    public function rename(Section $section, string $name): array
    {
        $course = $section->course;
        if (!$section->lms_section_id || self::status($course) !== self::ALLOWED) {
            return ['type' => 'error', 'message' => "ADAPT can't rename this section in Canvas."];
        }
        $context = new CanvasCourseContext($course);
        $result = $context->api->renameSection($section->lms_section_id, $name);
        if ($result['type'] !== 'success') {
            return ['type' => 'error', 'message' => $this->_explain($course, (string)$result['message'], 'rename the section')];
        }
        return ['type' => 'success'];
    }

    /**
     * @param Course $course
     * @param string $message Canvas's error
     * @param string $what e.g. 'create the section'
     * @return string
     */
    private function _explain(Course $course, string $message, string $what): string
    {
        if (stripos($message, 'Insufficient scopes') !== false) {
            //the token no longer has them (the school's key changed): ask again at the next grant
            DB::table('lms_access_tokens')
                ->where('user_id', $course->user_id)
                ->where('school_id', $course->school_id)
                ->update(['sections_scopes' => 0]);
            return "Canvas no longer lets ADAPT $what (your school's Canvas settings for ADAPT may have changed).";
        }
        if (strpos($message, '(401)') !== false || strpos($message, '(403)') !== false) {
            return "Canvas didn't let you $what: your Canvas role in this course may not allow adding or editing sections.";
        }
        return "Canvas couldn't $what: $message";
    }
}
