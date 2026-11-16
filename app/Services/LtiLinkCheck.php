<?php

namespace App\Services;

use App\Assignment;
use App\Course;
use App\LtiLaunch;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Copied Canvas courses and assignments.  When a Canvas course (or one assignment) that already uses ADAPT is copied
 * into another Canvas course, the copied "(ADAPT)" assignments are new to ADAPT, so opening one shows the "link this
 * assignment" page.  Picking last term's ADAPT assignment there would send this course's students into last term's
 * ADAPT course.  This finds, for the launch being linked, which ADAPT courses and assignments already belong to a
 * different Canvas course, so the page can say so (and the link can be refused or confirmed).
 */
class LtiLinkCheck
{
    /**
     * The Canvas course and assignment of a launch: the context (id, title), the Canvas course's number (from the
     * grade service's URL, .../api/lti/courses/123/line_items) and the assignment's number (ADAPT's Canvas setup
     * includes the custom field canvas_assignment_id=$Canvas.assignment.id).
     *
     * @param LtiLaunch|null $launch
     * @return array ['context_id' => ?string, 'course_title' => ?string, 'canvas_course_id' => ?string, 'canvas_assignment_id' => ?string, 'resource_link_id' => ?string]
     */
    public static function launchInfo(?LtiLaunch $launch): array
    {
        $data = $launch ? (json_decode($launch->jwt_body, true) ?: []) : [];
        return self::fromLaunchData($data);
    }

    /**
     * @param array $data a launch's JWT body
     * @return array
     */
    public static function fromLaunchData(array $data): array
    {
        $context = $data['https://purl.imsglobal.org/spec/lti/claim/context'] ?? [];
        $endpoint = $data['https://purl.imsglobal.org/spec/lti-ags/claim/endpoint'] ?? [];
        $canvas_course_id = null;
        foreach ([$endpoint['lineitems'] ?? '', $endpoint['lineitem'] ?? ''] as $url) {
            if (preg_match('~/api/lti/courses/(\d+)/~', (string)$url, $matches)) {
                $canvas_course_id = $matches[1];
                break;
            }
        }
        $custom = $data['https://purl.imsglobal.org/spec/lti/claim/custom'] ?? [];
        $canvas_assignment_id = $custom['canvas_assignment_id'] ?? null;
        if ($canvas_assignment_id !== null && !ctype_digit((string)$canvas_assignment_id)) {
            //(an unsubstituted "$Canvas.assignment.id")
            $canvas_assignment_id = null;
        }
        return ['context_id' => isset($context['id']) ? (string)$context['id'] : null,
            'course_title' => $context['title'] ?? null,
            'canvas_course_id' => $canvas_course_id,
            'canvas_assignment_id' => $canvas_assignment_id !== null ? (string)$canvas_assignment_id : null,
            'resource_link_id' => $data['https://purl.imsglobal.org/spec/lti/claim/resource_link']['id'] ?? null];
    }

    /**
     * The other Canvas course this ADAPT course already belongs to, or null if it doesn't (or that can't be told).
     *
     * @param Course $course
     * @param array $info launchInfo() of the launch being linked
     * @return array|null ['name' => string, 'api' => bool] api: the course is linked to that Canvas course through
     *                    the Canvas API (its sync and grade lookups use it)
     */
    public static function otherCanvasCourse(Course $course, array $info): ?array
    {
        if ($course->lms_course_id) {
            if ($info['canvas_course_id'] && (string)$course->lms_course_id !== $info['canvas_course_id']) {
                return ['name' => $course->lms_course_name ?: 'another Canvas course', 'api' => true];
            }
            return null;
        }
        if (!$info['context_id']) {
            return null;
        }
        $other_info = self::courseContext($course);
        if ($other_info && $other_info['context_id'] !== $info['context_id']) {
            return ['name' => $other_info['course_title'] ?: 'another Canvas course', 'api' => false];
        }
        return null;
    }

    /**
     * Whether this ADAPT course is already used with the Canvas course being launched from.
     *
     * @param Course $course
     * @param array $info
     * @return bool
     */
    public static function usedHere(Course $course, array $info): bool
    {
        if ($course->lms_course_id) {
            return $info['canvas_course_id'] && (string)$course->lms_course_id === $info['canvas_course_id'];
        }
        $context = self::courseContext($course);
        return $context && $info['context_id'] && $context['context_id'] === $info['context_id'];
    }

    /**
     * The Canvas course an LTI-only course's assignments were last opened from.
     *
     * @param Course $course
     * @return array|null launch info
     */
    public static function courseContext(Course $course): ?array
    {
        $launch = DB::table('lti_launches')
            ->join('assignments', 'lti_launches.assignment_id', '=', 'assignments.id')
            ->where('assignments.course_id', $course->id)
            ->orderByDesc('lti_launches.id')
            ->select('lti_launches.jwt_body')
            ->first();
        $info = $launch ? self::fromLaunchData(json_decode($launch->jwt_body, true) ?: []) : null;
        return $info && $info['context_id'] ? $info : null;
    }

    /**
     * The Canvas course an assignment was last opened from.
     *
     * @param int $assignment_id
     * @return array|null launch info
     */
    public static function assignmentContext(int $assignment_id): ?array
    {
        $launch = DB::table('lti_launches')
            ->where('assignment_id', $assignment_id)
            ->orderByDesc('id')
            ->select('jwt_body')
            ->first();
        $info = $launch ? self::fromLaunchData(json_decode($launch->jwt_body, true) ?: []) : null;
        return $info && $info['context_id'] ? $info : null;
    }

    /**
     * @param Course $course
     * @return bool the course's end date has passed
     */
    public static function ended(Course $course): bool
    {
        return $course->end_date && Carbon::parse($course->end_date)->isPast();
    }

    /**
     * Whether an ADAPT course (and, if given, one of its assignments) may be linked to the Canvas assignment being
     * launched.
     *  - refuse: the course is linked to another Canvas course through the Canvas API, or it's used with another
     *    Canvas course and has ended (last term's course), or the assignment is linked in another Canvas course.
     *    The instructor makes a copy of the ADAPT course for this Canvas course instead.
     *  - share: the course is in use with another Canvas course (separate sections sharing one ADAPT course): allowed
     *    once the instructor confirms that's intended.
     *  - move: the assignment is linked to another assignment in this same Canvas course (deleted and re-created, or
     *    linked by mistake): allowed once the instructor confirms.
     *
     * @param Course $course
     * @param Assignment|object|null $assignment
     * @param array $info launchInfo() of the launch being linked
     * @return array ['action' => 'ok'|'refuse'|'share'|'move', 'message' => string, 'other' => ?string]
     */
    public static function decide(Course $course, $assignment, array $info): array
    {
        $here = $info['course_title'] ?: 'this Canvas course';
        $other = self::otherCanvasCourse($course, $info);
        $copy_instead = " Make a copy of the ADAPT course for $here instead.";
        if ($other && $other['api']) {
            return ['action' => 'refuse', 'other' => $other['name'],
                'message' => "$course->name is linked to the Canvas course {$other['name']} through the Canvas API, so it can't also be used in $here." . $copy_instead];
        }
        if ($other && self::ended($course)) {
            return ['action' => 'refuse', 'other' => $other['name'],
                'message' => "$course->name was used with the Canvas course {$other['name']} and ended on "
                    . Carbon::parse($course->end_date)->format('F j, Y') . ". If $here was copied from that course, this is last term's ADAPT course." . $copy_instead];
        }
        if ($assignment) {
            $elsewhere = self::linkedElsewhere($assignment, $info);
            if ($elsewhere) {
                $context = self::assignmentContext((int)$assignment->id);
                $same_canvas_course = $context ? $context['context_id'] === $info['context_id'] : !$other;
                if (!$same_canvas_course) {
                    $where = $context['course_title'] ?? ($other['name'] ?? 'another Canvas course');
                    return ['action' => 'refuse', 'other' => $where,
                        'message' => "$assignment->name is linked to $elsewhere in the Canvas course $where. Links can't be moved from one Canvas course to another, because $here's students would end up in that course's ADAPT assignment." . $copy_instead];
                }
                return ['action' => 'move', 'other' => null,
                    'message' => "$assignment->name is already linked to $elsewhere in this Canvas course. Moving the link means $elsewhere stops opening it. Only do this if $elsewhere is no longer used, for example it was deleted or linked by mistake."];
            }
        }
        if ($other) {
            return ['action' => 'share', 'other' => $other['name'],
                'message' => "$course->name is already used with the Canvas course {$other['name']}. Linking here makes both Canvas courses share it: one set of ADAPT assignments and one gradebook. Only do this if that's intended, for example separate sections of the same class. If $here was copied from {$other['name']}, make a copy of the ADAPT course for $here instead."];
        }
        return ['action' => 'ok', 'other' => null, 'message' => ''];
    }

    /**
     * A trail for support: links made after a warning, and copies made for a Canvas course.
     *
     * @param int $user_id
     * @param int $course_id
     * @param int|null $assignment_id
     * @param string $action share, move or copy
     * @param array $info
     * @param string|null $other
     * @param string $note
     */
    public static function record(int $user_id, int $course_id, ?int $assignment_id, string $action, array $info, ?string $other, string $note = ''): void
    {
        DB::table('lti_link_events')->insert([
            'user_id' => $user_id,
            'course_id' => $course_id,
            'assignment_id' => $assignment_id,
            'action' => $action,
            'canvas_course' => mb_substr(trim(($info['course_title'] ?? '') . ' ' . ($info['canvas_course_id'] ? "({$info['canvas_course_id']})" : '')), 0, 191) ?: null,
            'other_canvas_course' => $other ? mb_substr($other, 0, 191) : null,
            'note' => $note ?: null,
            'created_at' => now(),
            'updated_at' => now()]);
    }

    /**
     * Where this ADAPT assignment is already linked in Canvas, if not to the assignment being launched.
     *
     * @param Assignment|object $assignment
     * @param array $info
     * @param string|null $canvas_course_name the assignment's course's other Canvas course, if known
     * @return string|null e.g. 'Points A (ADAPT) in Canvas test'
     */
    public static function linkedElsewhere($assignment, array $info, ?string $canvas_course_name = null): ?string
    {
        $elsewhere = ($assignment->lms_resource_link_id && $assignment->lms_resource_link_id !== $info['resource_link_id'])
            || ($assignment->lms_assignment_id && $info['canvas_assignment_id']
                && (string)$assignment->lms_assignment_id !== $info['canvas_assignment_id']);
        if (!$elsewhere) {
            return null;
        }
        $name = $assignment->lms_assignment_name ?: (($assignment->name ?? 'an assignment') . ' (ADAPT)');
        return $canvas_course_name ? "$name in $canvas_course_name" : $name;
    }
}
