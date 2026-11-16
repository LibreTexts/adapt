<?php

namespace App\Services\Canvas;

use App\Assignment;
use App\Course;
use App\Enrollment;
use App\Section;
use App\User;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * With the two-way sync on, every student in the Canvas course is in ADAPT from the start, not only once they first
 * open an assignment from Canvas:
 *   - Canvas's Names and Roles service lists the course's members with their LTI user ids, so each student gets an
 *     ADAPT account (or their existing one is used) carrying the id Canvas will send at their first launch: no
 *     duplicate accounts, and no matching by email at launch.
 *   - They're enrolled in the ADAPT section matched with their Canvas section.
 *   - Their scores go back to Canvas without a launch: the gradebook column comes from the Canvas assignment's
 *     lti_context_id (= the line item's resourceLinkId), and the score is posted with ADAPT's own credentials.  Until
 *     they launch, LtiGradePassback gets a stand-in launch (launch_id LAUNCH_ID) from Assignment::ltiLaunchesByUserId.
 *     Canvas refuses scores while its assignment is unpublished: those are sent again at each full sync.
 */
class CanvasPreregistration
{
    //lti_grade_passbacks.launch_id for scores sent without a launch
    const LAUNCH_ID = 'canvas-sync-no-launch';
    const LEARNER = 'http://purl.imsglobal.org/vocab/lis/v2/membership#Learner';

    /**
     * @param Course $course
     * @return bool whether students are added before they open ADAPT
     */
    public static function allowed(Course $course): bool
    {
        try {
            return CanvasRosterLock::syncOn($course);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Adds the Canvas course's students who aren't in ADAPT yet.  Run with each full sync.
     *
     * @param Course $course
     * @param CanvasCourseContext $context
     * @return array ['added' => int, 'linked' => int, 'skipped' => int]
     * @throws Exception
     */
    public function sync(Course $course, CanvasCourseContext $context): array
    {
        $counts = ['added' => 0, 'linked' => 0, 'skipped' => 0];
        if (!self::allowed($course)) {
            return $counts;
        }
        $members = app(CanvasLtiServices::class)->members($course);
        //added before and still enrolled; someone unenrolled since (e.g. their ADAPT section was deleted) who is still
        //active in Canvas is enrolled again: Canvas is the roster
        $known = DB::table('canvas_preregistrations')
            ->join('enrollments', function ($join) {
                $join->on('enrollments.user_id', '=', 'canvas_preregistrations.user_id')
                    ->on('enrollments.course_id', '=', 'canvas_preregistrations.course_id');
            })
            ->where('canvas_preregistrations.course_id', $course->id)
            ->pluck('canvas_preregistrations.lti_user_id')
            ->toArray();
        $time_zone = (string)DB::table('users')->where('id', $course->user_id)->value('time_zone');
        foreach ($members as $member) {
            if (!$this->_isStudent($member) || in_array($member['user_id'], $known, true)) {
                continue;
            }
            try {
                $result = $this->_add($course, $context, $member, $time_zone);
                $counts[$result]++;
            } catch (Throwable $e) {
                (new \App\Exceptions\Handler(app()))->report($e);
                $counts['skipped']++;
            }
        }
        return $counts;
    }

    /**
     * An active learner who isn't Canvas's own "Test Student" (Student View).
     *
     * @param array $member
     * @return bool
     */
    private function _isStudent(array $member): bool
    {
        $roles = $member['roles'] ?? [];
        if (empty($member['user_id']) || !in_array(self::LEARNER, $roles, true)) {
            return false;
        }
        foreach ($roles as $role) {
            if (stripos($role, 'TestUser') !== false) {
                return false;
            }
        }
        return strtolower($member['status'] ?? 'active') === 'active';
    }

    /**
     * @param Course $course
     * @param CanvasCourseContext $context
     * @param array $member
     * @param string $time_zone
     * @return string 'added' (account made), 'linked' (existing account used) or 'skipped'
     * @throws Exception
     */
    private function _add(Course $course, CanvasCourseContext $context, array $member, string $time_zone): string
    {
        $lti_user_id = (string)$member['user_id'];
        $email = strtolower(trim((string)($member['email'] ?? '')));
        $user = User::where('lms_user_id', $lti_user_id)->first();
        if (!$user && $email) {
            $user = User::where('email', $email)->first();
            if ($user && ((int)$user->role !== 3 || $user->fake_student)) {
                //that email is an instructor's or a test account: never enroll it as a student
                return 'skipped';
            }
        }
        $created = false;
        if (!$user) {
            if (!$email) {
                //no email to make an account with: they're added when they first open ADAPT, as before
                return 'skipped';
            }
            [$first_name, $last_name] = $this->_names($member);
            $user = new User();
            $user->forceFill(['first_name' => $first_name,
                'last_name' => $last_name,
                'email' => $email,
                'role' => 3,
                'time_zone' => $time_zone ?: 'America/Los_Angeles',
                'lms_user_id' => $lti_user_id,
                'student_id' => $lti_user_id,
                'email_verified_at' => now()]);
            $user->save();
            $created = true;
        } elseif (!$user->lms_user_id) {
            $user->lms_user_id = $lti_user_id;
            $user->save();
        }

        DB::beginTransaction();
        try {
            $enrolled = DB::table('enrollments')->where('course_id', $course->id)->where('user_id', $user->id)->exists();
            if (!$enrolled) {
                //leftovers from an earlier enrollment in this course would collide with the new assign-tos
                DB::table('assign_to_users')
                    ->where('user_id', $user->id)
                    ->whereIn('assign_to_timing_id', DB::table('assign_to_timings')
                        ->join('assignments', 'assignments.id', '=', 'assign_to_timings.assignment_id')
                        ->where('assignments.course_id', $course->id)
                        ->select('assign_to_timings.id'))
                    ->delete();
                $section = $this->_section($course, $context, $user, $lti_user_id);
                (new Enrollment())->completeEnrollmentDetails($user->id, $section, $course->id, true);
                CanvasRosterSync::logAdded($course, $user, $section);
            }
            $existing = DB::table('canvas_preregistrations')->where('course_id', $course->id)->where('user_id', $user->id);
            if ($existing->exists()) {
                //enrolled again after being unenrolled in ADAPT
                $existing->update(['lti_user_id' => $lti_user_id, 'updated_at' => now()]);
            } else {
                DB::table('canvas_preregistrations')->insert(['course_id' => $course->id,
                    'user_id' => $user->id,
                    'lti_user_id' => $lti_user_id,
                    'created_account' => $created,
                    'first_launch_at' => null,
                    'created_at' => now(),
                    'updated_at' => now()]);
            }
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        return $created ? 'added' : 'linked';
    }

    /**
     * @param array $member
     * @return string[] [first name, last name]
     */
    private function _names(array $member): array
    {
        $first = CanvasCourseContext::plainName($member['given_name'] ?? '');
        $last = CanvasCourseContext::plainName($member['family_name'] ?? '');
        if ($first === '' && $last === '') {
            $parts = preg_split('/\s+/', CanvasCourseContext::plainName($member['name'] ?? '') ?: 'Canvas student', 2);
            $first = $parts[0];
            $last = $parts[1] ?? '';
        }
        return [$first, $last];
    }

    /**
     * Their matched ADAPT section, as for a first launch; otherwise the course's first section (the next roster
     * sync moves them once their Canvas section is matched).
     */
    private function _section(Course $course, CanvasCourseContext $context, User $user, string $lti_user_id): Section
    {
        $result = $context->api->getCourseUserWithEnrollments($context->lmsCourseId(), "lti_1_3_id:$lti_user_id");
        if ($result['type'] === 'success') {
            $canvas_user = $result['message'];
            if (!empty($canvas_user['id'])) {
                $context->rememberCanvasUserId($user->id, (string)$canvas_user['id']);
            }
            $section_by_canvas_section = DB::table('sections')
                ->where('course_id', $course->id)
                ->whereNotNull('lms_section_id')
                ->pluck('id', 'lms_section_id')
                ->toArray();
            foreach (CanvasRosterSync::placingSectionsOf($canvas_user) as $canvas_section_id) {
                if (isset($section_by_canvas_section[$canvas_section_id])) {
                    return Section::find($section_by_canvas_section[$canvas_section_id]);
                }
            }
        }
        return Section::where('course_id', $course->id)->orderBy('id')->firstOrFail();
    }

    /**
     * Stand-in launches for students added this way who haven't opened this assignment from Canvas.
     *
     * @param Assignment $assignment
     * @param array $launched_user_ids users with a real launch for it
     * @return array [user id => object(user_id, assignment_id, launch_id)]
     */
    public static function standInLaunches(Assignment $assignment, array $launched_user_ids): array
    {
        try {
            if (!$assignment->lms_assignment_id || !DB::table('canvas_preregistrations')->where('course_id', $assignment->course_id)->exists()) {
                return [];
            }
            if (!self::allowed($assignment->course)) {
                return [];
            }
            $user_ids = DB::table('canvas_preregistrations')
                ->join('enrollments', function ($join) {
                    $join->on('enrollments.user_id', '=', 'canvas_preregistrations.user_id')
                        ->on('enrollments.course_id', '=', 'canvas_preregistrations.course_id');
                })
                ->where('canvas_preregistrations.course_id', $assignment->course_id)
                ->whereNotIn('canvas_preregistrations.user_id', $launched_user_ids ?: [0])
                ->pluck('canvas_preregistrations.user_id');
            $launches = [];
            foreach ($user_ids as $user_id) {
                $launch = new stdClass();
                $launch->user_id = (int)$user_id;
                $launch->assignment_id = $assignment->id;
                $launch->launch_id = self::LAUNCH_ID;
                $launches[(int)$user_id] = $launch;
            }
            return $launches;
        } catch (Throwable $e) {
            (new \App\Exceptions\Handler(app()))->report($e);
            return [];
        }
    }

    /**
     * Sends a score to Canvas without a launch.
     *
     * @param float $score
     * @param float $score_maximum
     * @param int $user_id
     * @param Assignment $assignment
     * @return array ['success' => bool, 'message' => string]
     * @throws Exception
     */
    public static function passBack($score, $score_maximum, int $user_id, Assignment $assignment): array
    {
        $course = $assignment->course;
        $lti_user_id = DB::table('canvas_preregistrations')
            ->where('course_id', $course->id)
            ->where('user_id', $user_id)
            ->value('lti_user_id');
        if (!$lti_user_id) {
            return ['success' => false, 'message' => 'Not added from Canvas, so there is no Canvas id to send the score to.'];
        }
        $line_item = self::lineItemUrl($course, $assignment);
        if (!$line_item) {
            return ['success' => false, 'message' => "Canvas has no gradebook column for this assignment yet."];
        }
        $body = app(CanvasLtiServices::class)->postScore($course, $line_item, [
            'userId' => $lti_user_id,
            'scoreGiven' => 0 + $score,
            'scoreMaximum' => 0 + $score_maximum,
            'activityProgress' => 'Completed',
            'gradingProgress' => 'FullyGraded',
            'timestamp' => now()->format('Y-m-d\TH:i:s.vP')]);
        if (isset($body['errors']) || empty($body['resultUrl'])) {
            $message = $body['errors']['message'] ?? json_encode($body['errors'] ?? $body);
            return ['success' => false, 'message' => (string)$message];
        }
        return ['success' => true, 'message' => $body['resultUrl']];
    }

    /**
     * Removes the student's grade from the Canvas gradebook column (scores hidden again in ADAPT).
     *
     * @param $score_maximum
     * @param int $user_id
     * @param Assignment $assignment
     * @return array ['success' => bool, 'message' => string]
     */
    public static function clearScore($score_maximum, int $user_id, Assignment $assignment): array
    {
        $course = $assignment->course;
        $lti_user_id = DB::table('canvas_preregistrations')
            ->where('course_id', $course->id)
            ->where('user_id', $user_id)
            ->value('lti_user_id');
        $line_item = $lti_user_id ? self::lineItemUrl($course, $assignment) : null;
        if (!$line_item) {
            return ['success' => false, 'message' => 'No Canvas gradebook column or Canvas id to remove the grade from.'];
        }
        $body = app(CanvasLtiServices::class)->postScore($course, $line_item, [
            'userId' => $lti_user_id,
            'scoreMaximum' => 0 + $score_maximum,
            'activityProgress' => 'Initialized',
            'gradingProgress' => 'NotReady',
            'timestamp' => now()->format('Y-m-d\TH:i:s.vP')]);
        if (isset($body['errors'])) {
            return ['success' => false, 'message' => (string)($body['errors']['message'] ?? json_encode($body['errors']))];
        }
        return ['success' => true, 'message' => 'removed'];
    }

    /**
     * The Canvas assignment's gradebook column: its lti_context_id is the line item's resourceLinkId.
     *
     * @param Course $course
     * @param Assignment $assignment
     * @return string|null
     * @throws Exception
     */
    public static function lineItemUrl(Course $course, Assignment $assignment): ?string
    {
        $key = "canvas-line-item-$assignment->id-$assignment->lms_assignment_id";
        $cached = Cache::get($key);
        if ($cached) {
            return $cached;
        }
        $context = new CanvasCourseContext($course);
        $result = $context->api->getAssignmentWithOverrides($context->lmsCourseId(), $assignment->lms_assignment_id);
        if ($result['type'] !== 'success') {
            throw new Exception('Canvas assignment not found: ' . json_encode($result['message']));
        }
        $canvas_assignment = json_decode(json_encode($result['message']), true);
        $resource_link_id = $canvas_assignment['lti_context_id'] ?? null;
        if (!$resource_link_id) {
            return null;
        }
        foreach (app(CanvasLtiServices::class)->lineItems($course) as $line_item) {
            if (($line_item['resourceLinkId'] ?? null) === $resource_link_id) {
                Cache::put($key, $line_item['id'], now()->addDay());
                return $line_item['id'];
            }
        }
        return null;
    }

    /**
     * Sends again the scores Canvas didn't take without a launch (e.g. while its assignment was unpublished).
     *
     * @param Course $course
     * @return int how many were sent again
     */
    public static function retryHeld(Course $course): int
    {
        if (app()->environment('local')) {
            return 0;
        }
        $rows = DB::table('lti_grade_passbacks')
            ->join('assignments', 'assignments.id', '=', 'lti_grade_passbacks.assignment_id')
            ->where('assignments.course_id', $course->id)
            ->where('lti_grade_passbacks.launch_id', self::LAUNCH_ID)
            ->whereNotIn('lti_grade_passbacks.status', ['success', \App\LtiGradePassback::HELD])
            ->select('lti_grade_passbacks.*')
            ->limit(500)
            ->get();
        $sent = 0;
        foreach ($rows as $row) {
            $assignment = Assignment::find($row->assignment_id);
            if (!$assignment) {
                continue;
            }
            //a launch since then: use it
            $launch = DB::table('lti_launches')->where('assignment_id', $row->assignment_id)->where('user_id', $row->user_id)->first()
                ?: (self::standInLaunches($assignment, [])[$row->user_id] ?? null);
            if ($launch) {
                (new \App\LtiGradePassback())->passBackByUserIdAndAssignmentId($row->score, $launch);
                $sent++;
            }
        }
        return $sent;
    }

    /**
     * At their first launch from Canvas.
     *
     * @param int $user_id
     * @param int $course_id
     * @return void
     */
    public static function launched(int $user_id, int $course_id): void
    {
        DB::table('canvas_preregistrations')
            ->where('course_id', $course_id)
            ->where('user_id', $user_id)
            ->whereNull('first_launch_at')
            ->update(['first_launch_at' => now(), 'updated_at' => now()]);
    }

    /**
     * @param Course $course
     * @return int[] students added from Canvas who haven't opened ADAPT yet
     */
    public static function notStartedUserIds(Course $course): array
    {
        return DB::table('canvas_preregistrations')
            ->where('course_id', $course->id)
            ->whereNull('first_launch_at')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('lti_launches')
                    ->join('assignments', 'assignments.id', '=', 'lti_launches.assignment_id')
                    ->whereColumn('lti_launches.user_id', 'canvas_preregistrations.user_id')
                    ->whereColumn('assignments.course_id', 'canvas_preregistrations.course_id');
            })
            ->pluck('user_id')
            ->map('intval')
            ->toArray();
    }
}
