<?php

namespace App\Services\Canvas;

use App\Assignment;
use App\AssignToUser;
use App\Course;
use App\Enrollment;
use App\Extension;
use App\ExtraCredit;
use App\LtiGradePassback;
use App\Score;
use App\Section;
use App\Seed;
use App\Submission;
use App\SubmissionFile;
use App\User;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Canvas is the roster for a course with the two-way sync on:
 *   - Section matching: each ADAPT section can be paired with one Canvas section (sections.lms_section_id;
 *     matched by name automatically, or by the instructor).  A section either side chose to leave unpaired is
 *     remembered (sections.lms_section_unpaired, canvas_unpaired_sections) so they aren't asked again.
 *   - Section membership: a student is placed in the ADAPT section paired with their Canvas section when they
 *     first open an assignment from Canvas (launchSection), and moved there on every full sync (syncRoster).
 *     A student in a Canvas section with no pair stays where they are.
 *   - Students removed from the Canvas course (not concluded or deactivated: those keep their place, which is what
 *     happens to everyone at the end of a term) wait for the instructor in canvas_roster_pending: unenrolling deletes
 *     their work in ADAPT, so it's never done without them.  "Keep in ADAPT" is remembered (canvas_roster_kept).
 * Everything the roster sync does is recorded in canvas_roster_changes ("Recent changes").
 */
class CanvasRosterSync
{
    /** Canvas enrollment states that put a student in a section */
    const PLACING_STATES = ['active', 'invited'];

    /** In "Match sections": create a Canvas section for this ADAPT section (CanvasSectionWrite) */
    const NEW_IN_CANVAS = 'new';

    /**
     * Both sides' sections and how they're paired, for the "Match sections" screen.
     *
     * @param Course $course
     * @return array ['type', 'adapt_sections' => [...], 'canvas_sections' => [...], 'unmatched' => int, 'message'?]
     * @throws Exception
     */
    public function sectionMatching(Course $course): array
    {
        $context = new CanvasCourseContext($course);
        $canvas = $context->api->getSections($context->lmsCourseId());
        if ($canvas['type'] !== 'success') {
            return ['type' => 'error', 'message' => CanvasCourseContext::explainCanvasError($canvas['message'])];
        }
        $canvas_sections = array_values(array_filter($canvas['message'], function ($section) {
            return isset($section['id']);
        }));
        if (CanvasRosterLock::syncOn($course)) {
            self::namesFromCanvas($course, $canvas_sections);
        }
        $students_by_canvas_section = [];
        $roster = $context->api->getCourseStudentEnrollments($context->lmsCourseId());
        if ($roster['type'] === 'success' && !$this->_hasEnrollments($roster['message'])) {
            return ['type' => 'error', 'message' => CanvasCourseContext::INCLUDES_BLOCKED_MESSAGE];
        }
        if ($roster['type'] === 'success') {
            foreach ($roster['message'] as $canvas_user) {
                foreach ($this->_placingSections($canvas_user) as $canvas_section_id) {
                    $students_by_canvas_section[$canvas_section_id] = ($students_by_canvas_section[$canvas_section_id] ?? 0) + 1;
                }
            }
        }
        $adapt_sections = DB::table('sections')->where('course_id', $course->id)->orderBy('id')->get();
        $students_by_adapt_section = DB::table('enrollments')
            ->join('users', 'enrollments.user_id', '=', 'users.id')
            ->where('enrollments.course_id', $course->id)
            ->where('users.fake_student', 0)
            ->select('enrollments.section_id', DB::raw('COUNT(*) AS number'))
            ->groupBy('enrollments.section_id')
            ->pluck('number', 'section_id')
            ->toArray();
        $unpaired_canvas = DB::table('canvas_unpaired_sections')->where('course_id', $course->id)->pluck('canvas_section_id')->toArray();
        $paired = $adapt_sections->pluck('lms_section_id')->filter()->map('strval')->toArray();

        $adapt = [];
        $suggested = [];
        foreach ($adapt_sections as $section) {
            $suggestion = null;
            if (!$section->lms_section_id && !$section->lms_section_unpaired) {
                foreach ($canvas_sections as $canvas_section) {
                    $id = (string)$canvas_section['id'];
                    if (!in_array($id, $paired, true) && !in_array($id, $suggested, true)
                        && CanvasCourseContext::normalizeName($canvas_section['name']) === CanvasCourseContext::normalizeName($section->name)) {
                        $suggestion = $id;
                        $suggested[] = $id;
                        break;
                    }
                }
            }
            $adapt[] = ['id' => $section->id,
                'name' => $section->name,
                'students' => (int)($students_by_adapt_section[$section->id] ?? 0),
                'canvas_section_id' => $section->lms_section_id ? (string)$section->lms_section_id : null,
                'suggested_canvas_section_id' => $suggestion,
                'unpaired' => (bool)$section->lms_section_unpaired];
        }
        $canvas_list = array_map(function ($section) use ($students_by_canvas_section, $unpaired_canvas, $paired) {
            $id = (string)$section['id'];
            return ['id' => $id,
                'name' => CanvasCourseContext::plainName($section['name'] ?? ''),
                'students' => $students_by_canvas_section[$id] ?? 0,
                'paired' => in_array($id, $paired, true),
                'unpaired' => in_array($id, $unpaired_canvas, true)];
        }, $canvas_sections);

        $unmatched = self::countUnmatched($adapt, $canvas_list);
        Cache::forever(self::unmatchedCacheKey($course), $unmatched);
        return ['type' => 'success',
            'adapt_sections' => $adapt,
            'canvas_sections' => $canvas_list,
            'unmatched' => $unmatched,
            //optional: ADAPT can create a missing Canvas section (CanvasSectionWrite)
            'sections_in_canvas' => CanvasSectionWrite::status($course)];
    }

    /**
     * Sections that still need the instructor: ADAPT sections with no pair and not left unpaired on purpose, and
     * Canvas sections with students, no pair, and not left unpaired on purpose.  When each side has just one
     * section, they're paired automatically (CanvasCourseContext::canvasSectionBySectionId), so nothing is asked.
     *
     * @param array $adapt_sections
     * @param array $canvas_sections
     * @return int
     */
    public static function countUnmatched(array $adapt_sections, array $canvas_sections): int
    {
        //a name match counts as matched: the sync pairs it on its own
        $suggested = [];
        $number = 0;
        foreach ($adapt_sections as $section) {
            if (!empty($section['suggested_canvas_section_id'])) {
                $suggested[] = $section['suggested_canvas_section_id'];
            } else if (!$section['canvas_section_id'] && !$section['unpaired']) {
                $number++;
            }
        }
        foreach ($canvas_sections as $section) {
            if (!$section['paired'] && !$section['unpaired'] && $section['students'] > 0 && !in_array($section['id'], $suggested, true)) {
                $number++;
            }
        }
        return $number;
    }

    /**
     * @param Course $course
     * @return string
     */
    public static function unmatchedCacheKey(Course $course): string
    {
        return "canvas-unmatched-sections-$course->id";
    }

    /**
     * The instructor's pairing.  Changing a pair that students were placed by moves them on the next roster sync,
     * so the screen confirms that first.
     *
     * @param Course $course
     * @param array $pairs [ADAPT section id => Canvas section id, null to leave it unpaired, or NEW_IN_CANVAS to
     *                     create a Canvas section with the ADAPT section's name and pair them]
     * @param array $unpaired_canvas_section_ids Canvas sections to leave without an ADAPT section
     * @return array ['type', 'message']
     * @throws Exception
     */
    public function saveMatching(Course $course, array $pairs, array $unpaired_canvas_section_ids, array $add_in_adapt_canvas_section_ids = []): array
    {
        $context = new CanvasCourseContext($course);
        $canvas = $context->api->getSections($context->lmsCourseId());
        if ($canvas['type'] !== 'success') {
            return ['type' => 'error', 'message' => CanvasCourseContext::explainCanvasError($canvas['message'])];
        }
        $canvas_ids = array_map(function ($section) {
            return (string)$section['id'];
        }, $canvas['message']);
        $adapt_ids = DB::table('sections')->where('course_id', $course->id)->pluck('id')->map('intval')->toArray();
        $used = [];
        foreach ($pairs as $section_id => $canvas_section_id) {
            if (!in_array((int)$section_id, $adapt_ids, true)) {
                return ['type' => 'error', 'message' => 'One of the ADAPT sections is not in this course.'];
            }
            if ($canvas_section_id === null || $canvas_section_id === '' || $canvas_section_id === self::NEW_IN_CANVAS) {
                continue;
            }
            $canvas_section_id = (string)$canvas_section_id;
            if (!in_array($canvas_section_id, $canvas_ids, true)) {
                return ['type' => 'error', 'message' => 'One of the Canvas sections is no longer in the Canvas course. Please reload and try again.'];
            }
            if (in_array($canvas_section_id, $used, true)) {
                return ['type' => 'error', 'message' => 'Each Canvas section can be matched with only one ADAPT section.'];
            }
            $used[] = $canvas_section_id;
        }
        //Canvas sections with no ADAPT section yet: a new ADAPT section, named after it and matched with it
        $add_in_adapt = [];
        $canvas_names = [];
        foreach ($canvas['message'] as $canvas_section) {
            $canvas_names[(string)$canvas_section['id']] = CanvasCourseContext::plainName($canvas_section['name'] ?? '');
        }
        foreach (array_unique(array_map('strval', $add_in_adapt_canvas_section_ids)) as $canvas_section_id) {
            if (in_array($canvas_section_id, $canvas_ids, true) && !in_array($canvas_section_id, $used, true)) {
                $add_in_adapt[] = $canvas_section_id;
                $used[] = $canvas_section_id;
            }
        }
        //sections to create in Canvas first; one that can't be created keeps its current pairing
        $not_created = [];
        foreach ($pairs as $section_id => $canvas_section_id) {
            if ($canvas_section_id !== self::NEW_IN_CANVAS) {
                continue;
            }
            $name = (string)DB::table('sections')->where('id', (int)$section_id)->value('name');
            $created = (new CanvasSectionWrite())->create($course, $name);
            if ($created['type'] === 'success') {
                $pairs[$section_id] = $created['id'];
                $used[] = $created['id'];
            } else {
                unset($pairs[$section_id]);
                $not_created[$name] = $created['message'];
            }
        }
        DB::beginTransaction();
        try {
            foreach ($add_in_adapt as $canvas_section_id) {
                $section = $this->_newAdaptSection($course, $canvas_names[$canvas_section_id] ?: "Canvas section $canvas_section_id");
                $pairs[$section->id] = $canvas_section_id;
            }
            foreach ($pairs as $section_id => $canvas_section_id) {
                $canvas_section_id = $canvas_section_id === null || $canvas_section_id === '' ? null : (string)$canvas_section_id;
                DB::table('sections')->where('id', (int)$section_id)->update([
                    'lms_section_id' => $canvas_section_id,
                    'lms_section_unpaired' => $canvas_section_id === null ? 1 : 0,
                    'updated_at' => now()]);
            }
            DB::table('canvas_unpaired_sections')->where('course_id', $course->id)->delete();
            foreach (array_unique(array_map('strval', $unpaired_canvas_section_ids)) as $canvas_section_id) {
                if (in_array($canvas_section_id, $canvas_ids, true) && !in_array($canvas_section_id, $used, true)) {
                    DB::table('canvas_unpaired_sections')->insert(['course_id' => $course->id,
                        'canvas_section_id' => $canvas_section_id,
                        'created_at' => now(),
                        'updated_at' => now()]);
                }
            }
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        Cache::forget(self::unmatchedCacheKey($course));
        if (CanvasRosterLock::syncOn($course)) {
            self::namesFromCanvas($course, $canvas['message']);
        }
        if ($not_created) {
            $names = implode(', ', array_keys($not_created));
            return ['type' => 'error',
                'saved' => true,
                'message' => "The other sections are saved, but $names couldn't be created in Canvas: " . reset($not_created)
                    . ' You can create it in Canvas yourself (Canvas course Settings, then Sections) and match it here.'];
        }
        return ['type' => 'success', 'message' => 'The sections are matched. Students are placed in their sections at the next sync.'];
    }

    /**
     * With the sync on, a matched ADAPT section has its Canvas section's name: Canvas owns the name.  Renaming in
     * ADAPT renames the Canvas section (SectionController::update), so the two never differ for long.  A name another
     * ADAPT section in the course already has gets " (2)", " (3)"... since names are unique within a course.
     *
     * @param Course $course
     * @param array $canvas_sections Canvas's sections, as getSections returns them
     * @return int how many ADAPT sections were renamed
     */
    public static function namesFromCanvas(Course $course, array $canvas_sections): int
    {
        $canvas_names = [];
        foreach ($canvas_sections as $canvas_section) {
            if (isset($canvas_section['id']) && CanvasCourseContext::plainName($canvas_section['name'] ?? '') !== '') {
                $canvas_names[(string)$canvas_section['id']] = mb_substr(CanvasCourseContext::plainName($canvas_section['name']), 0, 180);
            }
        }
        $sections = DB::table('sections')->where('course_id', $course->id)->orderBy('id')->get();
        $renamed = 0;
        foreach ($sections as $section) {
            $canvas_name = $section->lms_section_id ? ($canvas_names[(string)$section->lms_section_id] ?? null) : null;
            if ($canvas_name === null) {
                continue;
            }
            //names already settled: sections before this one, and unmatched sections (they keep their own).  Matched
            //sections after it get their names next, so the older section keeps the plain name and later ones are
            //numbered, even when both already had the same name (e.g. both renamed in Canvas between checks)
            $taken = DB::table('sections')
                ->where('course_id', $course->id)
                ->where('id', '<>', $section->id)
                ->get()
                ->filter(function ($other) use ($section, $canvas_names) {
                    return $other->id < $section->id
                        || !$other->lms_section_id
                        || !isset($canvas_names[(string)$other->lms_section_id]);
                })
                ->pluck('name')
                ->toArray();
            $name = $canvas_name;
            for ($number = 2; in_array($name, $taken, true); $number++) {
                $name = "$canvas_name ($number)";
            }
            if ($name === $section->name) {
                continue;
            }
            DB::table('sections')->where('id', $section->id)->update(['name' => $name, 'updated_at' => now()]);
            self::_log($course, null, $name, 'renamed', $section->name, $name, 'Renamed to match its Canvas section.');
            $renamed++;
        }
        return $renamed;
    }

    /**
     * An ADAPT section, as "Add Section" makes it: its own test student, and the course's assignments assigned.
     *
     * @param Course $course
     * @param string $name
     * @return Section
     */
    private function _newAdaptSection(Course $course, string $name): Section
    {
        $section = new Section();
        $section->name = mb_substr(CanvasCourseContext::plainName($name), 0, 191);
        $section->course_id = $course->id;
        $section->crn = '';
        $section->access_code = \App\Helpers\Helper::createAccessCode();
        $section->save();
        $enrollment = $course->enrollFakeStudent($course->id, $section->id, new \App\Enrollment());
        (new \App\AssignToUser())->assignToUserForAssignments($course->assignments, $enrollment->user_id, $section->id);
        return $section;
    }

    /**
     * Places students in their Canvas sections and notes students removed from the Canvas course.  Run with every
     * full sync of the course.
     *
     * @param Course $course
     * @param CanvasCourseContext $context
     * @return array ['type', 'moved' => int, 'removed' => int, 'message'?]
     * @throws Exception
     */
    public function syncRoster(Course $course, CanvasCourseContext $context): array
    {
        $roster = $context->api->getCourseStudentEnrollments($context->lmsCourseId());
        if ($roster['type'] !== 'success') {
            return ['type' => 'error', 'message' => $roster['message'], 'moved' => 0, 'removed' => 0];
        }
        if (!$this->_hasEnrollments($roster['message'])) {
            //without enrollments every student would look concluded: nobody is moved or flagged
            CanvasCourseContext::noteIncludes($course, true);
            return ['type' => 'error', 'message' => CanvasCourseContext::INCLUDES_BLOCKED_MESSAGE, 'moved' => 0, 'removed' => 0];
        }
        $canvas_users = [];
        foreach ($roster['message'] as $canvas_user) {
            if (isset($canvas_user['id'])) {
                $canvas_users[(string)$canvas_user['id']] = $canvas_user;
            }
        }
        $section_by_canvas_section = $this->_pairedSections($course, $context);
        $canvas_user_by_user_id = $context->canvasUserByUserId();
        $enrollments = DB::table('enrollments')
            ->join('users', 'enrollments.user_id', '=', 'users.id')
            ->where('enrollments.course_id', $course->id)
            ->where('users.fake_student', 0)
            ->select('enrollments.user_id', 'enrollments.section_id', 'users.first_name', 'users.last_name')
            ->get();
        $section_names = DB::table('sections')->where('course_id', $course->id)->pluck('name', 'id')->toArray();
        $kept = DB::table('canvas_roster_kept')->where('course_id', $course->id)->pluck('user_id')->map('intval')->toArray();
        $pending = DB::table('canvas_roster_pending')->where('course_id', $course->id)->pluck('user_id')->map('intval')->toArray();
        $moved = 0;
        $removed = 0;
        $enrolled_ids = [];
        foreach ($enrollments as $enrollment) {
            $user_id = (int)$enrollment->user_id;
            $enrolled_ids[] = $user_id;
            $canvas_user_id = $canvas_user_by_user_id[$user_id] ?? null;
            if (!$canvas_user_id) {
                //a student ADAPT can't match to Canvas is never moved or flagged
                continue;
            }
            $name = trim("$enrollment->first_name $enrollment->last_name");
            if (isset($canvas_users[$canvas_user_id])) {
                if (in_array($user_id, $pending, true)) {
                    //back in the Canvas course
                    DB::table('canvas_roster_pending')->where('course_id', $course->id)->where('user_id', $user_id)->delete();
                }
                $candidates = [];
                foreach ($this->_placingSections($canvas_users[$canvas_user_id]) as $canvas_section_id) {
                    if (isset($section_by_canvas_section[$canvas_section_id])) {
                        $candidates[] = $section_by_canvas_section[$canvas_section_id];
                    }
                }
                $current = (int)$enrollment->section_id;
                if ($candidates && !in_array($current, $candidates, true)) {
                    $this->_move($course, $user_id, $current, $candidates[0], $name, $section_names, 'moved',
                        'Moved to match their Canvas section.');
                    $moved++;
                }
            } else if ($canvas_users && !in_array($user_id, $kept, true) && !in_array($user_id, $pending, true)) {
                //removed from the Canvas course (an empty roster is never taken to mean everyone left)
                DB::table('canvas_roster_pending')->insert(['course_id' => $course->id,
                    'user_id' => $user_id,
                    'canvas_user_id' => $canvas_user_id,
                    'created_at' => now(),
                    'updated_at' => now()]);
                $removed++;
            }
        }
        //students unenrolled in ADAPT some other way
        DB::table('canvas_roster_pending')
            ->where('course_id', $course->id)
            ->whereNotIn('user_id', $enrolled_ids ?: [0])
            ->delete();
        try {
            $this->sectionMatching($course);
        } catch (Throwable $e) {
            //only refreshes the "not matched yet" note
        }
        return ['type' => 'success', 'moved' => $moved, 'removed' => $removed];
    }

    /**
     * The ADAPT section a student opening an assignment from Canvas for the first time should be enrolled in: the
     * one paired with their Canvas section, or null (then the course's first section, as without the sync).
     *
     * @param Course $course
     * @param string|null $canvas_user_id
     * @return Section|null
     */
    public static function launchSection(Course $course, ?string $canvas_user_id): ?Section
    {
        try {
            if (!$canvas_user_id || !$course->lms_sync_enabled || CanvasCourseContext::notSyncableReason($course)) {
                return null;
            }
            if (!DB::table('sections')->where('course_id', $course->id)->whereNotNull('lms_section_id')->exists()) {
                return null;
            }
            $context = new CanvasCourseContext($course);
            $result = $context->api->getCourseUserWithEnrollments($context->lmsCourseId(), $canvas_user_id);
            if ($result['type'] !== 'success') {
                return null;
            }
            $section_by_canvas_section = DB::table('sections')
                ->where('course_id', $course->id)
                ->whereNotNull('lms_section_id')
                ->pluck('id', 'lms_section_id')
                ->toArray();
            foreach ((new self())->_placingSections($result['message']) as $canvas_section_id) {
                if (isset($section_by_canvas_section[$canvas_section_id])) {
                    return Section::find($section_by_canvas_section[$canvas_section_id]);
                }
            }
        } catch (Throwable $e) {
            (new \App\Exceptions\Handler(app()))->report($e);
        }
        return null;
    }

    /**
     * Records a student added from Canvas before they opened ADAPT (CanvasPreregistration).
     *
     * @param Course $course
     * @param User $user
     * @param Section $section
     * @return void
     */
    public static function logAdded(Course $course, User $user, Section $section): void
    {
        self::_log($course, $user->id, trim("$user->first_name $user->last_name"), 'added', null, $section->name,
            'Added from the Canvas roster before opening ADAPT.');
    }

    /**
     * Records where a student was placed at their first launch.
     *
     * @param Course $course
     * @param User $user
     * @param Section $section
     * @return void
     */
    public static function logPlacedAtLaunch(Course $course, User $user, Section $section): void
    {
        self::_log($course, $user->id, trim("$user->first_name $user->last_name"), 'placed', null, $section->name,
            'Placed in their Canvas section when they first opened an assignment from Canvas.');
    }

    /**
     * The instructor's decision on a student removed from the Canvas course.
     *
     * @param Course $course
     * @param User $user
     * @param string $decision unenroll|keep
     * @return array ['type', 'message']
     * @throws Exception
     */
    public function decideRemoved(Course $course, User $user, string $decision): array
    {
        $pending = DB::table('canvas_roster_pending')->where('course_id', $course->id)->where('user_id', $user->id)->first();
        if (!$pending) {
            return ['type' => 'info', 'message' => 'There is nothing waiting for this student.'];
        }
        $name = trim("$user->first_name $user->last_name");
        if ($decision === 'keep') {
            DB::table('canvas_roster_kept')->updateOrInsert(['course_id' => $course->id, 'user_id' => $user->id],
                ['created_at' => now(), 'updated_at' => now()]);
            DB::table('canvas_roster_pending')->where('id', $pending->id)->delete();
            self::_log($course, $user->id, $name, 'kept', null, null, "You kept $name in ADAPT although they're no longer in the Canvas course.");
            return ['type' => 'success', 'message' => "$name stays in the ADAPT course."];
        }
        $enrollment = Enrollment::where('course_id', $course->id)->where('user_id', $user->id)->first();
        if (!$enrollment) {
            DB::table('canvas_roster_pending')->where('id', $pending->id)->delete();
            return ['type' => 'info', 'message' => "$name is no longer enrolled in ADAPT."];
        }
        $section = Section::find($enrollment->section_id);
        DB::beginTransaction();
        try {
            //the same as unenrolling on the Students page
            (new Enrollment())->removeAllRelatedEnrollmentInformation($user, $course->id, new AssignToUser(), new Assignment(),
                new Submission(), new SubmissionFile(), new Score(), new Extension(), new LtiGradePassback(), new Seed(),
                new ExtraCredit(), $section);
            DB::table('canvas_roster_pending')->where('id', $pending->id)->delete();
            self::_log($course, null, $name, 'unenrolled', $section->name ?? null, null,
                "You unenrolled $name from ADAPT after they were removed from the Canvas course.");
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        return ['type' => 'success', 'message' => "$name has been unenrolled from the ADAPT course."];
    }

    /**
     * Students in the Canvas course (active or invited) who haven't opened ADAPT yet, so the instructor can nudge
     * them.  Read-only: no ADAPT accounts are created (a student's account is made when they first open an
     * assignment from Canvas, which is also what lets their grade go back to Canvas).
     *
     * @param Course $course
     * @return array ['type', 'students' => [['name', 'email', 'sections', 'state'], ...], 'message'?]
     * @throws Exception
     */
    public function notStarted(Course $course): array
    {
        $context = new CanvasCourseContext($course);
        $roster = $context->api->getCourseStudentEnrollments($context->lmsCourseId());
        if ($roster['type'] !== 'success') {
            return ['type' => 'error', 'message' => CanvasCourseContext::explainCanvasError($roster['message'])];
        }
        if (!$this->_hasEnrollments($roster['message'])) {
            return ['type' => 'error', 'message' => "Canvas left out which students are active in the course, so ADAPT can't tell who hasn't started. Your school's Canvas administrator needs to turn on \"Allow Include Parameters\" on ADAPT's API key (Admin, then Developer Keys, then edit the key: it's next to \"Enforce Scopes\")."];
        }
        $section_names = [];
        $sections = $context->api->getSections($context->lmsCourseId());
        if ($sections['type'] === 'success') {
            foreach ($sections['message'] as $section) {
                $section_names[(string)$section['id']] = CanvasCourseContext::plainName($section['name'] ?? '');
            }
        }
        //students already in ADAPT: matched to their Canvas user, or (not matched yet) by email
        $enrolled = DB::table('enrollments')
            ->join('users', 'enrollments.user_id', '=', 'users.id')
            ->where('enrollments.course_id', $course->id)
            ->where('users.fake_student', 0)
            ->pluck('users.email')
            ->map(function ($email) {
                return strtolower(trim((string)$email));
            })
            ->filter()
            ->toArray();
        //matched to a Canvas user and enrolled in this course (an account matched before but not enrolled now hasn't started here)
        $enrolled_user_ids = DB::table('enrollments')->where('course_id', $course->id)->pluck('user_id')->map('intval')->toArray();
        $started_canvas_ids = [];
        foreach ($context->canvasUserByUserId() as $user_id => $canvas_user_id) {
            if (in_array((int)$user_id, $enrolled_user_ids, true)) {
                $started_canvas_ids[] = (string)$canvas_user_id;
            }
        }
        $students = [];
        foreach ($roster['message'] as $canvas_user) {
            if (!isset($canvas_user['id']) || in_array((string)$canvas_user['id'], $started_canvas_ids, true)) {
                continue;
            }
            $emails = array_filter(array_map(function ($field) use ($canvas_user) {
                return strtolower(trim((string)($canvas_user[$field] ?? '')));
            }, ['email', 'login_id']));
            if (array_intersect($emails, $enrolled)) {
                continue;
            }
            $placing = $this->_placingSections($canvas_user);
            if (!$placing) {
                //concluded or deactivated in Canvas: not expected to start
                continue;
            }
            $states = array_unique(array_map(function ($enrollment) {
                return $enrollment['enrollment_state'] ?? '';
            }, $canvas_user['enrollments'] ?? []));
            $students[] = ['name' => $canvas_user['name'] ?? ($canvas_user['sortable_name'] ?? 'Canvas user ' . $canvas_user['id']),
                'sortable_name' => $canvas_user['sortable_name'] ?? ($canvas_user['name'] ?? ''),
                'email' => $canvas_user['email'] ?? ((strpos((string)($canvas_user['login_id'] ?? ''), '@') !== false) ? $canvas_user['login_id'] : null),
                'sections' => implode(', ', array_map(function ($id) use ($section_names) {
                    return $section_names[$id] ?? "Canvas section $id";
                }, $placing)),
                'invited' => in_array('invited', $states, true) && !in_array('active', $states, true)];
        }
        usort($students, function ($a, $b) {
            return strcasecmp($a['sortable_name'], $b['sortable_name']);
        });
        return ['type' => 'success', 'students' => $students];
    }

    /**
     * Students removed from the Canvas course, waiting for the instructor.
     *
     * @param Course $course
     * @return array
     */
    public static function pendingRemovals(Course $course): array
    {
        return DB::table('canvas_roster_pending')
            ->join('users', 'canvas_roster_pending.user_id', '=', 'users.id')
            ->leftJoin('enrollments', function ($join) use ($course) {
                $join->on('enrollments.user_id', '=', 'users.id')->where('enrollments.course_id', '=', $course->id);
            })
            ->leftJoin('sections', 'enrollments.section_id', '=', 'sections.id')
            ->where('canvas_roster_pending.course_id', $course->id)
            ->orderBy('users.last_name')
            ->select('users.id', 'users.first_name', 'users.last_name', 'users.email', 'sections.name AS section_name',
                'canvas_roster_pending.created_at')
            ->get()
            ->map(function ($row) {
                return ['user_id' => $row->id,
                    'name' => trim("$row->first_name $row->last_name"),
                    'email' => $row->email,
                    'section' => $row->section_name,
                    'since' => $row->created_at];
            })
            ->toArray();
    }

    /**
     * [Canvas section id => ADAPT section id] for paired sections (pairing any new name matches first).
     *
     * @param Course $course
     * @param CanvasCourseContext $context
     * @return array
     * @throws Exception
     */
    private function _pairedSections(Course $course, CanvasCourseContext $context): array
    {
        $map = [];
        foreach ($context->canvasSectionBySectionId() as $section_id => $canvas_section_id) {
            $map[(string)$canvas_section_id] = (int)$section_id;
        }
        return $map;
    }

    /**
     * Whether Canvas sent the students' enrollments (include[]=enrollments); it drops them when ADAPT's key doesn't
     * allow include parameters.
     *
     * @param array $canvas_users
     * @return bool
     */
    private function _hasEnrollments(array $canvas_users): bool
    {
        foreach ($canvas_users as $canvas_user) {
            if (!array_key_exists('enrollments', $canvas_user)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The Canvas sections a student is actively in (as a student), in Canvas's order.
     *
     * @param array $canvas_user a Canvas user with include[]=enrollments
     * @return array
     */
    /**
     * @param array $canvas_user a Canvas user with enrollments
     * @return string[] the Canvas sections the user is an active (or invited) student in
     */
    public static function placingSectionsOf(array $canvas_user): array
    {
        return (new self())->_placingSections($canvas_user);
    }

    private function _placingSections(array $canvas_user): array
    {
        $sections = [];
        foreach ($canvas_user['enrollments'] ?? [] as $enrollment) {
            if (($enrollment['type'] ?? '') === 'StudentEnrollment'
                && in_array($enrollment['enrollment_state'] ?? '', self::PLACING_STATES, true)
                && isset($enrollment['course_section_id'])) {
                $sections[] = (string)$enrollment['course_section_id'];
            }
        }
        return array_values(array_unique($sections));
    }

    /**
     * @param Course $course
     * @param int $user_id
     * @param int $from_section_id
     * @param int $to_section_id
     * @param string $name
     * @param array $section_names
     * @param string $kind
     * @param string $note
     * @return void
     * @throws Exception
     */
    private function _move(Course $course, int $user_id, int $from_section_id, int $to_section_id, string $name,
                           array  $section_names, string $kind, string $note): void
    {
        DB::beginTransaction();
        try {
            (new Enrollment())->moveToSection($course->id, $user_id, $to_section_id);
            self::_log($course, $user_id, $name, $kind, $section_names[$from_section_id] ?? null, $section_names[$to_section_id] ?? null, $note);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * @param Course $course
     * @param int|null $user_id
     * @param string $name
     * @param string $kind
     * @param string|null $from_section
     * @param string|null $to_section
     * @param string $note
     * @return void
     */
    private static function _log(Course $course, ?int $user_id, string $name, string $kind, ?string $from_section,
                                 ?string $to_section, string $note): void
    {
        DB::table('canvas_roster_changes')->insert(['course_id' => $course->id,
            'user_id' => $user_id,
            'student_name' => $name,
            'kind' => $kind,
            'from_section' => $from_section,
            'to_section' => $to_section,
            'note' => $note,
            'created_at' => now(),
            'updated_at' => now()]);
    }
}
