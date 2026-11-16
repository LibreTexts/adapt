<?php

namespace App\Services\Canvas;

use App\Course;
use App\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * With the two-way sync on, Canvas is the roster (CanvasRosterSync), so ADAPT doesn't change what Canvas decides:
 *   - Moving a student into or out of a section matched to a Canvas section is done in Canvas: a move made in ADAPT
 *     would be undone by the next sync.  Moves between unmatched sections are still allowed.
 *   - A student still in the Canvas course can't be unenrolled in ADAPT: they'd be enrolled again the next time they
 *     open an assignment from Canvas, with their work already deleted.  They're removed in Canvas first, and the
 *     sync then asks the instructor (canvas_roster_pending).
 */
class CanvasRosterLock
{
    public static function syncOn(Course $course): bool
    {
        return $course->lms_course_id && $course->lms_sync_enabled && !CanvasCourseContext::notSyncableReason($course);
    }

    /**
     * @param Course $course
     * @return int[] ADAPT sections matched to a Canvas section
     */
    public static function matchedSectionIds(Course $course): array
    {
        return DB::table('sections')
            ->where('course_id', $course->id)
            ->whereNotNull('lms_section_id')
            ->pluck('id')
            ->map('intval')
            ->toArray();
    }

    /**
     * For the Students page.
     *
     * @param Course $course
     * @return array ['sync_on' => bool, 'matched_section_ids' => int[], 'preregister' => bool, 'not_started_user_ids' => int[]]
     */
    public static function forStudentsPage(Course $course): array
    {
        try {
            $sync_on = self::syncOn($course);
        } catch (Throwable $e) {
            $sync_on = false;
        }
        $preregister = $sync_on && CanvasPreregistration::allowed($course);
        return ['sync_on' => $sync_on,
            'matched_section_ids' => $sync_on ? self::matchedSectionIds($course) : [],
            //students are added from the Canvas roster before they open ADAPT (CanvasPreregistration)
            'preregister' => $preregister,
            'not_started_user_ids' => $preregister ? CanvasPreregistration::notStartedUserIds($course) : [],
            //the trash icon is only shown for these: students ADAPT knows aren't in the Canvas course
            'unenrollable_user_ids' => $sync_on ? self::unenrollableUserIds($course) : []];
    }

    /**
     * Students who can be unenrolled here with the sync on, without asking Canvas: the ones the sync found removed
     * from the Canvas course (waiting for the instructor), and ones it can't match to anyone in Canvas.  Everyone
     * else is removed in Canvas first (unenrollRefusal still checks Canvas for anyone).
     *
     * @param Course $course
     * @return int[]
     */
    public static function unenrollableUserIds(Course $course): array
    {
        $lti_registration_id = DB::table('lti_schools')->where('school_id', $course->school_id)->value('lti_registration_id');
        $removed = DB::table('canvas_roster_pending')->where('course_id', $course->id)->pluck('user_id');
        $unmatched = DB::table('enrollments')
            ->join('users', 'users.id', '=', 'enrollments.user_id')
            ->where('enrollments.course_id', $course->id)
            ->where('users.fake_student', 0)
            ->whereNotExists(function ($query) use ($lti_registration_id) {
                $query->select(DB::raw(1))
                    ->from('canvas_users')
                    ->whereColumn('canvas_users.user_id', 'users.id')
                    ->where('canvas_users.lti_registration_id', $lti_registration_id);
            })
            ->whereNotExists(function ($query) use ($course) {
                $query->select(DB::raw(1))
                    ->from('canvas_preregistrations')
                    ->whereColumn('canvas_preregistrations.user_id', 'users.id')
                    ->where('canvas_preregistrations.course_id', $course->id);
            })
            ->pluck('users.id');
        return $removed->merge($unmatched)->map('intval')->unique()->values()->toArray();
    }

    /**
     * @param Course $course
     * @param User $user
     * @param int $from_section_id
     * @param int $to_section_id
     * @return string|null why the move has to be made in Canvas, or null if it can be made in ADAPT
     */
    public static function moveRefusal(Course $course, User $user, int $from_section_id, int $to_section_id): ?string
    {
        if (!self::syncOn($course)) {
            return null;
        }
        $matched = self::matchedSectionIds($course);
        if (!in_array($from_section_id, $matched, true) && !in_array($to_section_id, $matched, true)) {
            return null;
        }
        $name = trim("$user->first_name $user->last_name");
        return "This course's sections come from Canvas, so a move made here would be undone by the next sync. "
            . "Move $name to the new section in Canvas: ADAPT follows within a few hours, "
            . "or right away when you click Sync now on the Assignments page.";
    }

    /**
     * @param Course $course
     * @param User $user
     * @return string|null why the student can't be unenrolled in ADAPT yet, or null if they can
     */
    public static function unenrollRefusal(Course $course, User $user): ?string
    {
        if (!self::syncOn($course)) {
            return null;
        }
        if (DB::table('canvas_roster_pending')->where('course_id', $course->id)->where('user_id', $user->id)->exists()) {
            //already gone from Canvas: this is the instructor's decision the sync asked for
            return null;
        }
        $name = trim("$user->first_name $user->last_name");
        try {
            $context = new CanvasCourseContext($course);
            $canvas_user_id = $context->canvasUserByUserId()[$user->id] ?? null;
            if (!$canvas_user_id) {
                //a student ADAPT can't match to Canvas is never placed or re-enrolled by the sync
                return null;
            }
            $result = $context->api->getCourseUserWithEnrollments($context->lmsCourseId(), (string)$canvas_user_id);
        } catch (Throwable $e) {
            $result = ['type' => 'error', 'status' => 0];
        }
        if ($result['type'] !== 'success') {
            if ((int)($result['status'] ?? 0) === 404) {
                //not in the Canvas course
                return null;
            }
            return "ADAPT couldn't check whether $name is still in the Canvas course, so they weren't unenrolled. "
                . "Please try again in a few minutes.";
        }
        if (!CanvasRosterSync::placingSectionsOf($result['message'])) {
            //their Canvas enrollment has ended or is inactive
            return null;
        }
        return "$name is still in the Canvas course. Remove them in Canvas first: the sync will then ask you "
            . "whether to unenroll them here (their work is kept until you decide). If they were unenrolled here "
            . "now, they'd be added back the next time they open an assignment from Canvas, with their work gone.";
    }
}
