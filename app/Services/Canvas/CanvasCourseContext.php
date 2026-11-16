<?php

namespace App\Services\Canvas;

use App\CanvasAPI;
use App\Course;
use App\User;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Everything the sync needs about one API-linked course: the Canvas API (with the instructor's token) and the
 * matching between ADAPT's sections and students and Canvas's.  Matches are worked out once per run and saved.
 */
class CanvasCourseContext
{
    /**
     * At most this many students are looked up one at a time per run (the course roster is tried first).
     */
    const MAX_SINGLE_USER_LOOKUPS = 25;

    /** @var Course */
    public $course;
    /** @var object */
    public $lti_registration;
    /** @var int */
    public $lti_registration_id;
    /** @var CanvasAPI */
    public $api;
    /** @var array|null [ADAPT section id => Canvas section id] */
    private $canvas_section_by_section_id = null;
    /** @var array|null [ADAPT user id => Canvas user id] */
    private $canvas_user_by_user_id = null;
    /** @var array [Canvas group id => [Canvas user ids]] */
    private $group_members = [];

    /**
     * @param Course $course
     * @param CanvasAPI|null $api for tests
     * @throws Exception
     */
    public function __construct(Course $course, ?CanvasAPI $api = null)
    {
        $this->course = $course;
        $this->lti_registration = $course->getLtiRegistration();
        if (!$this->lti_registration) {
            throw new Exception("Course $course->id has no LTI registration.");
        }
        $this->lti_registration_id = (int)DB::table('lti_schools')
            ->where('school_id', $course->school_id)
            ->value('lti_registration_id');
        $this->api = $api ?: new CanvasAPI($this->lti_registration, $course->user_id);
    }

    /**
     * The Canvas API endpoints the sync uses.  ADAPT asks for these (on top of its usual ones) when an instructor
     * grants it access, but only once the school's Canvas admin has added them to ADAPT's API developer key
     * (lti_registrations.canvas_sync_ready, set with lms:canvasSyncReady): asking for an endpoint the key doesn't
     * allow makes Canvas refuse the whole request.
     */
    const SYNC_SCOPES = [
        'url:GET|/api/v1/courses/:course_id/assignments/:id',
        'url:POST|/api/v1/courses/:course_id/assignments/:assignment_id/overrides',
        'url:PUT|/api/v1/courses/:course_id/assignments/:assignment_id/overrides/:id',
        'url:DELETE|/api/v1/courses/:course_id/assignments/:assignment_id/overrides/:id',
        'url:GET|/api/v1/courses/:course_id/sections',
        'url:GET|/api/v1/courses/:course_id/users',
        'url:GET|/api/v1/courses/:course_id/users/:id',
        'url:GET|/api/v1/courses/:course_id/group_categories',
        'url:GET|/api/v1/group_categories/:group_category_id/groups',
        'url:GET|/api/v1/groups/:group_id/users',
        'url:GET|/api/v1/courses/:course_id/rubrics/:id',
        'url:POST|/api/v1/courses/:course_id/rubrics',
        'url:PUT|/api/v1/courses/:course_id/rubrics/:id',
        'url:PUT|/api/v1/courses/:course_id/assignments/:assignment_id/submissions/:user_id'];

    /**
     * Each of SYNC_SCOPES as Canvas lists it on a developer key: under its API resource (the category), by its name.
     */
    const SYNC_SCOPE_DETAILS = [
        'url:GET|/api/v1/courses/:course_id/assignments/:id' => ['Assignments', 'Get a single assignment'],
        'url:POST|/api/v1/courses/:course_id/assignments/:assignment_id/overrides' => ['Assignments', 'Create an assignment override'],
        'url:PUT|/api/v1/courses/:course_id/assignments/:assignment_id/overrides/:id' => ['Assignments', 'Update an assignment override'],
        'url:DELETE|/api/v1/courses/:course_id/assignments/:assignment_id/overrides/:id' => ['Assignments', 'Delete an assignment override'],
        'url:GET|/api/v1/courses/:course_id/users' => ['Courses', 'List users in course'],
        'url:GET|/api/v1/courses/:course_id/users/:id' => ['Courses', 'Get single user'],
        'url:GET|/api/v1/courses/:course_id/group_categories' => ['Group Categories', 'List group categories for a context'],
        'url:GET|/api/v1/group_categories/:group_category_id/groups' => ['Group Categories', 'List groups in group category'],
        'url:GET|/api/v1/groups/:group_id/users' => ['Groups', "List group's users"],
        'url:GET|/api/v1/courses/:course_id/rubrics/:id' => ['Rubrics', 'Get a single rubric'],
        'url:POST|/api/v1/courses/:course_id/rubrics' => ['Rubrics', 'Create a single rubric'],
        'url:PUT|/api/v1/courses/:course_id/rubrics/:id' => ['Rubrics', 'Update a single rubric'],
        'url:GET|/api/v1/courses/:course_id/sections' => ['Sections', 'List course sections'],
        'url:PUT|/api/v1/courses/:course_id/assignments/:assignment_id/submissions/:user_id' => ['Submissions', 'Grade or comment on a submission']];

    /**
     * Whether this course can be synced: linked by API to a Canvas course that's ready for the sync, switched on,
     * and the instructor has given ADAPT API access.
     *
     * @param Course $course
     * @return bool
     */
    public static function isSyncable(Course $course): bool
    {
        return self::notSyncableReason($course) === null;
    }

    /**
     * @param Course $course
     * @return string|null why the course can't be synced, in words for the instructor; null if it can
     */
    public static function notSyncableReason(Course $course, bool $before_turning_on = false): ?string
    {
        if (!$course->lms_course_id) {
            return 'This course is not linked to a Canvas course.';
        }
        if (!$course->lms_sync_enabled && !$before_turning_on) {
            return 'The Canvas sync is off for this course.';
        }
        $lti_registration = $course->getLtiRegistration();
        if (!$lti_registration || !self::syncAllowedForIss($lti_registration->iss)) {
            return "This course's Canvas can't be synced from this ADAPT server.";
        }
        if (!self::isReady($lti_registration)) {
            return "Your school's Canvas administrator hasn't enabled ADAPT's sync permissions yet.";
        }
        $token = DB::table('lms_access_tokens')
            ->where('user_id', $course->user_id)
            ->where('school_id', $lti_registration->school_id)
            ->first();
        if (!$token) {
            return 'Please grant ADAPT access to your Canvas course.';
        }
        if (!$token->sync_scopes) {
            return 'ADAPT needs your permission in Canvas for the sync: use "Give ADAPT permission" next to the sync switch.';
        }
        return null;
    }

    /**
     * @param object|null $lti_registration as Course::getLtiRegistration() returns it
     * @return bool whether the school's Canvas admin has enabled the sync's endpoints (SYNC_SCOPES)
     */
    public static function isReady($lti_registration): bool
    {
        return $lti_registration && !empty($lti_registration->canvas_sync_ready);
    }

    /**
     * What to tell the instructor when Canvas refuses the sync.
     *
     * @param string $message from CanvasAPI
     * @return string
     */
    /**
     * "Canvas API error (400): {...json...}" as words: the JSON's distinct "message"s, without Canvas's
     * "Validation failed: Workflow state" style prefixes.  Anything else is returned as it is.
     *
     * @param string $message
     * @return string
     */
    public static function readableCanvasError(string $message): string
    {
        //Canvas not answering at all (down, restarting, or the network): say so plainly
        if (preg_match('/cURL error (6|7|28|35|52|56)\b|Connection refused|Could not resolve host|timed out|Operation timed out/i', $message)) {
            if (preg_match('/(?:connect to|resolve host:?)\s+([a-z0-9.-]+\.[a-z]{2,})/i', $message, $host_match)
                || preg_match('/https?:\/\/(?!curl\.se)([^\/\s:]+)/', $message, $host_match)) {
                $host = $host_match[1];
            } else {
                $host = 'Canvas';
            }
            return "ADAPT couldn't reach Canvas ($host isn't answering right now). "
                . 'The sync tries again on its own within the hour (or click Sync now later).';
        }
        if (preg_match('/\b(502|503|504)\b.*(Bad Gateway|Service Unavailable|Gateway Time-?out)|Canvas API error \((502|503|504)\)/i', $message)) {
            return "Canvas had a problem on its side (it answered with a server error). The sync "
                . 'tries again on its own within the hour (or click Sync now later).';
        }
        if (!preg_match('/Canvas API error \((\d+)\):\s*(.*)$/s', $message, $match)) {
            return $message;
        }
        $decoded = json_decode($match[2], true);
        if (!is_array($decoded)) {
            return $message;
        }
        $messages = [];
        array_walk_recursive($decoded, function ($value, $key) use (&$messages) {
            if ($key === 'message' && is_string($value) && trim($value) !== '') {
                $text = trim(preg_replace('/^Validation failed:\s*/i', '', $value));
                $text = preg_replace('/^Workflow state\s+/i', '', $text);
                $messages[] = rtrim($text, '.');
            }
        });
        if (!$messages) {
            return $message;
        }
        //keep the shortest wording of messages that repeat each other
        usort($messages, function ($a, $b) {
            return strlen($a) <=> strlen($b);
        });
        $kept = [];
        foreach ($messages as $text) {
            foreach ($kept as $shorter) {
                if (stripos($text, $shorter) !== false) {
                    continue 2;
                }
            }
            $kept[] = $text;
        }
        return 'Canvas said: ' . implode('; ', $kept) . " (error $match[1]).";
    }

    public static function explainCanvasError(string $message): string
    {
        if (stripos($message, 'Insufficient scopes') !== false) {
            return "Canvas didn't allow ADAPT to sync this course. Use \"Give ADAPT permission\" next to the sync "
                . "switch; if Canvas still refuses, your school's Canvas administrator will be asked to enable "
                . "ADAPT's sync permissions. ($message)";
        }
        if (strpos($message, '(401)') !== false) {
            return "Canvas didn't accept ADAPT's access to your course. Please grant ADAPT access to your Canvas course again. ($message)";
        }
        return self::readableCanvasError($message);
    }

    /**
     * Called on every LTI launch into a linked assignment: saves the student's Canvas id when the developer key
     * sends it, and (at most once a minute per assignment) syncs the assignment, so that what the instructor just
     * did in Canvas shows up in ADAPT when it's opened.
     *
     * @param User $user
     * @param \App\Assignment $assignment
     * @param array $launch_data
     * @return void
     */
    public static function onLaunch(User $user, \App\Assignment $assignment, array $launch_data): void
    {
        try {
            $course = $assignment->course;
            if (!$course || !self::syncAllowedForIss($launch_data['iss'] ?? null)) {
                return;
            }
            CanvasPreregistration::launched($user->id, $course->id);
            $canvas_user_id = self::canvasUserIdFromLaunchData($launch_data);
            if ($canvas_user_id && !$user->fake_student) {
                $lti_registration_id = DB::table('lti_schools')->where('school_id', $course->school_id)->value('lti_registration_id');
                if ($lti_registration_id) {
                    DB::table('canvas_users')->updateOrInsert(
                        ['user_id' => $user->id, 'lti_registration_id' => $lti_registration_id],
                        ['canvas_user_id' => $canvas_user_id, 'updated_at' => now(), 'created_at' => now()]);
                }
            }
            if ($course->lms_sync_enabled && $assignment->lms_assignment_id
                && Cache::add("canvas-launch-sync-$assignment->id", 1, 60)) {
                \App\Jobs\ProcessCanvasAssignmentSync::dispatchIfSyncable($course->id, [$assignment->id]);
            }
        } catch (\Throwable $e) {
            (new \App\Exceptions\Handler(app()))->report($e);
        }
    }

    /**
     * The Canvas instances the sync may talk to.  On the dev server, only LibreTexts' staging Canvas, so testing
     * never changes a real school's Canvas.
     */
    const DEV_ONLY_ISS = 'https://staging-canvas.libretexts.org';

    /**
     * With Enforce Scopes on, Canvas silently drops include[] parameters (overrides, enrollments) unless the key has
     * "Allow Include Parameters" ticked.  Without them ADAPT can't see section and student dates or which section a
     * student is in, so the sync stops rather than guess (it would otherwise re-create Canvas overrides every run).
     */
    const INCLUDES_BLOCKED_MESSAGE = "Canvas left out the section and student details ADAPT asked for, so the sync is "
        . "paused for this course. Your school's Canvas administrator needs to turn on \"Allow Include Parameters\" "
        . "on ADAPT's API key (Admin, then Developer Keys, then edit the key: it's next to \"Enforce Scopes\").";

    /**
     * Records whether the school's API key let Canvas send include parameters, for the LMS Status page (Canvas's
     * permission check can't tell; only a sync can).
     *
     * @param Course $course
     * @param bool $blocked
     * @return void
     */
    public static function noteIncludes(Course $course, bool $blocked): void
    {
        try {
            $lti_registration = $course->getLtiRegistration();
            if (!$lti_registration) {
                return;
            }
            if ($blocked) {
                DB::table('lti_registrations')->where('id', $lti_registration->id)->update(['canvas_sync_includes_blocked_at' => now()]);
            } else if (!empty($lti_registration->canvas_sync_includes_blocked_at)) {
                DB::table('lti_registrations')->where('id', $lti_registration->id)->update(['canvas_sync_includes_blocked_at' => null]);
            }
        } catch (\Throwable $e) {
            (new \App\Exceptions\Handler(app()))->report($e);
        }
    }

    /**
     * @param string|null $iss
     * @return bool
     */
    public static function syncAllowedForIss(?string $iss): bool
    {
        if (!self::isCanvas($iss)) {
            return false;
        }
        return !app()->environment('dev') || $iss === self::DEV_ONLY_ISS;
    }

    /**
     * @param string|null $iss
     * @return bool
     */
    public static function isCanvas(?string $iss): bool
    {
        return in_array($iss, ['https://canvas.instructure.com',
            'https://canvas.libretexts.org',
            'https://staging-canvas.libretexts.org',
            'https://canvas.test.instructure.com',
            'https://canvas.beta.instructure.com']);
    }

    /**
     * @return string
     */
    public function lmsCourseId(): string
    {
        return (string)$this->course->lms_course_id;
    }

    /**
     * ADAPT sections are matched to Canvas sections by name the first time (or, when each side has just one
     * section, to each other), and the match is saved on the section.  The instructor can change the pairs, or
     * leave sections unpaired, under "Match sections" (CanvasRosterSync).
     *
     * @return array [ADAPT section id => Canvas section id]
     * @throws Exception
     */
    public function canvasSectionBySectionId(): array
    {
        if ($this->canvas_section_by_section_id !== null) {
            return $this->canvas_section_by_section_id;
        }
        $sections = DB::table('sections')->where('course_id', $this->course->id)->get();
        $map = [];
        $unmatched = [];
        foreach ($sections as $section) {
            if ($section->lms_section_id) {
                $map[$section->id] = (string)$section->lms_section_id;
            } else if (empty($section->lms_section_unpaired)) {
                //sections the instructor chose to leave unpaired ("Match sections") are never paired automatically
                $unmatched[] = $section;
            }
        }
        if ($unmatched) {
            $result = $this->api->getSections($this->lmsCourseId());
            if ($result['type'] === 'success') {
                $left_unpaired = DB::table('canvas_unpaired_sections')
                    ->where('course_id', $this->course->id)
                    ->pluck('canvas_section_id')
                    ->map('strval')
                    ->toArray();
                $canvas_sections = array_values(array_filter($result['message'], function ($canvas_section) use ($left_unpaired) {
                    return !in_array((string)$canvas_section['id'], $left_unpaired, true);
                }));
                $taken = array_values($map);
                foreach ($unmatched as $section) {
                    $match = null;
                    foreach ($canvas_sections as $canvas_section) {
                        if (!in_array((string)$canvas_section['id'], $taken, true)
                            && self::normalizeName($canvas_section['name']) === self::normalizeName($section->name)) {
                            $match = $canvas_section;
                            break;
                        }
                    }
                    if (!$match && count($sections) === 1 && count($canvas_sections) === 1) {
                        $match = $canvas_sections[0];
                    }
                    if ($match) {
                        DB::table('sections')->where('id', $section->id)->update(['lms_section_id' => (string)$match['id']]);
                        $map[$section->id] = (string)$match['id'];
                        $taken[] = (string)$match['id'];
                    }
                }
            }
        }
        $this->canvas_section_by_section_id = $map;
        return $map;
    }

    /**
     * Canvas user ids for the course's real students, from (in order): saved matches, the canvas_user_id custom
     * field in their LTI launches, the course roster matched by email, and a lookup by their LTI 1.3 id.
     *
     * @return array [ADAPT user id => Canvas user id]
     * @throws Exception
     */
    public function canvasUserByUserId(): array
    {
        if ($this->canvas_user_by_user_id !== null) {
            return $this->canvas_user_by_user_id;
        }
        $students = DB::table('enrollments')
            ->join('users', 'enrollments.user_id', '=', 'users.id')
            ->where('enrollments.course_id', $this->course->id)
            ->where('users.fake_student', 0)
            ->select('users.id', 'users.email', 'users.lms_user_id')
            ->get();
        $map = DB::table('canvas_users')
            ->where('lti_registration_id', $this->lti_registration_id)
            ->whereIn('user_id', $students->pluck('id')->toArray())
            ->pluck('canvas_user_id', 'user_id')
            ->map(function ($id) {
                return (string)$id;
            })
            ->toArray();
        $missing = $students->filter(function ($student) use ($map) {
            return !isset($map[$student->id]);
        });

        if ($missing->isNotEmpty()) {
            foreach ($this->_canvasUserIdsFromLaunches($missing->pluck('id')->toArray()) as $user_id => $canvas_user_id) {
                $this->rememberCanvasUserId($user_id, $canvas_user_id);
                $map[$user_id] = $canvas_user_id;
            }
            $missing = $missing->filter(function ($student) use ($map) {
                return !isset($map[$student->id]);
            });
        }

        //the roster is read at most once an hour per course while some students are still unmatched
        $roster_cache_key = "canvas-roster-read-{$this->course->id}";
        if ($missing->isNotEmpty() && Cache::add($roster_cache_key, 1, 3600)) {
            $roster = $this->api->getCourseStudents($this->lmsCourseId());
            if ($roster['type'] === 'success') {
                $canvas_user_by_email = [];
                foreach ($roster['message'] as $canvas_user) {
                    foreach (['email', 'login_id'] as $field) {
                        if (!empty($canvas_user[$field]) && strpos($canvas_user[$field], '@') !== false) {
                            $canvas_user_by_email[strtolower(trim($canvas_user[$field]))] = (string)$canvas_user['id'];
                        }
                    }
                }
                foreach ($missing as $student) {
                    $email = strtolower(trim((string)$student->email));
                    if (isset($canvas_user_by_email[$email])) {
                        $this->rememberCanvasUserId($student->id, $canvas_user_by_email[$email]);
                        $map[$student->id] = $canvas_user_by_email[$email];
                    }
                }
            }
            $missing = $missing->filter(function ($student) use ($map) {
                return !isset($map[$student->id]);
            });
        }

        $lookups = 0;
        foreach ($missing as $student) {
            //a student Canvas didn't find isn't looked up again for 6 hours
            $miss_cache_key = "canvas-user-miss-{$this->lti_registration_id}-$student->id";
            if (!$student->lms_user_id || $lookups >= self::MAX_SINGLE_USER_LOOKUPS || Cache::has($miss_cache_key)) {
                continue;
            }
            $lookups++;
            $canvas_user_id = $this->_lookUpByLtiId($student->lms_user_id);
            if ($canvas_user_id) {
                $this->rememberCanvasUserId($student->id, $canvas_user_id);
                $map[$student->id] = $canvas_user_id;
            } else {
                Cache::put($miss_cache_key, 1, 6 * 3600);
            }
        }
        $this->canvas_user_by_user_id = $map;
        return $map;
    }

    /**
     * One student, e.g. when they first open a Discuss-it question.
     *
     * @param User $user
     * @return string|null
     * @throws Exception
     */
    public function canvasUserId(User $user): ?string
    {
        if ($this->canvas_user_by_user_id !== null && isset($this->canvas_user_by_user_id[$user->id])) {
            return $this->canvas_user_by_user_id[$user->id];
        }
        $canvas_user_id = DB::table('canvas_users')
            ->where('user_id', $user->id)
            ->where('lti_registration_id', $this->lti_registration_id)
            ->value('canvas_user_id');
        if ($canvas_user_id) {
            return (string)$canvas_user_id;
        }
        $from_launches = $this->_canvasUserIdsFromLaunches([$user->id]);
        $canvas_user_id = $from_launches[$user->id] ?? null;
        if (!$canvas_user_id && $user->lms_user_id) {
            $canvas_user_id = $this->_lookUpByLtiId($user->lms_user_id);
        }
        if ($canvas_user_id) {
            $this->rememberCanvasUserId($user->id, $canvas_user_id);
        }
        return $canvas_user_id;
    }

    /**
     * @param int $user_id
     * @param string $canvas_user_id
     * @return void
     */
    public function rememberCanvasUserId(int $user_id, string $canvas_user_id): void
    {
        DB::table('canvas_users')->updateOrInsert(
            ['user_id' => $user_id, 'lti_registration_id' => $this->lti_registration_id],
            ['canvas_user_id' => $canvas_user_id, 'updated_at' => now(), 'created_at' => now()]);
        if ($this->canvas_user_by_user_id !== null) {
            $this->canvas_user_by_user_id[$user_id] = $canvas_user_id;
        }
    }

    /**
     * @param $group_id
     * @return array Canvas user ids
     * @throws Exception
     */
    public function groupMembers($group_id): array
    {
        $group_id = (string)$group_id;
        if (!isset($this->group_members[$group_id])) {
            $result = $this->api->getGroupUsers($group_id);
            $this->group_members[$group_id] = $result['type'] === 'success'
                ? array_map(function ($user) {
                    return (string)$user['id'];
                }, $result['message'])
                : [];
        }
        return $this->group_members[$group_id];
    }

    /**
     * @param array $canvas_assignments
     * @return array [Canvas group id => [Canvas user ids]] for the group overrides in these assignments
     * @throws Exception
     */
    public function groupMembersForOverrides(array $canvas_assignments): array
    {
        $members = [];
        foreach ($canvas_assignments as $canvas_assignment) {
            foreach ($canvas_assignment['overrides'] ?? [] as $override) {
                if (isset($override['group_id'])) {
                    $members[(string)$override['group_id']] = $this->groupMembers($override['group_id']);
                }
            }
        }
        return $members;
    }

    /**
     * @param array $user_ids
     * @return array [user id => Canvas user id] from the canvas_user_id custom field of their launches
     */
    private function _canvasUserIdsFromLaunches(array $user_ids): array
    {
        $found = [];
        $launches = DB::table('lti_launches')
            ->join('assignments', 'lti_launches.assignment_id', '=', 'assignments.id')
            ->where('assignments.course_id', $this->course->id)
            ->whereIn('lti_launches.user_id', $user_ids)
            ->select('lti_launches.user_id', 'lti_launches.jwt_body')
            ->orderBy('lti_launches.updated_at', 'desc')
            ->get();
        foreach ($launches as $launch) {
            if (isset($found[$launch->user_id])) {
                continue;
            }
            $canvas_user_id = self::canvasUserIdFromLaunchData(json_decode($launch->jwt_body, true) ?: []);
            if ($canvas_user_id) {
                $found[$launch->user_id] = $canvas_user_id;
            }
        }
        return $found;
    }

    /**
     * @param array $launch_data
     * @return string|null
     */
    public static function canvasUserIdFromLaunchData(array $launch_data): ?string
    {
        $custom = $launch_data['https://purl.imsglobal.org/spec/lti/claim/custom'] ?? [];
        $canvas_user_id = $custom['canvas_user_id'] ?? null;
        //an unsubstituted variable means the developer key doesn't know it
        if ($canvas_user_id && strpos((string)$canvas_user_id, '$') === false && ctype_digit((string)$canvas_user_id)) {
            return (string)$canvas_user_id;
        }
        return null;
    }

    /**
     * @param string $lti_user_id the LTI 1.3 "sub"
     * @return string|null
     * @throws Exception
     */
    private function _lookUpByLtiId(string $lti_user_id): ?string
    {
        $result = $this->api->getCourseUser($this->lmsCourseId(), "lti_1_3_id:$lti_user_id");
        return $result['type'] === 'success' && isset($result['message']['id'])
            ? (string)$result['message']['id']
            : null;
    }

    /**
     * @param string|null $name
     * @return string
     */
    /**
     * A name that came from Canvas (a course, section, group, group set, assignment or student name), as ADAPT
     * stores and shows it: plain text.  Canvas names are typed by whoever runs the Canvas course and never went
     * through ADAPT's own forms, and some ADAPT messages show names as HTML, so any markup is removed here.
     *
     * @param mixed $name
     * @return string
     */
    public static function plainName($name): string
    {
        return trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode((string)$name, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    }

    /**
     * @param string|null $name
     * @return string
     */
    public static function normalizeName(?string $name): string
    {
        return strtolower(preg_replace('/\s+/', ' ', trim((string)$name)));
    }
}
