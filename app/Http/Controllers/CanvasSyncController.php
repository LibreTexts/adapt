<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Cache;
use App\User;
use App\Assignment;
use App\Course;
use App\Exceptions\Handler;
use App\Jobs\ProcessCanvasAssignmentSync;
use App\Jobs\ProcessCanvasRubricPassback;
use App\Question;
use App\Services\Canvas\CanvasAssignmentSync;
use App\Services\Canvas\CanvasCourseContext;
use App\Services\Canvas\CanvasRosterSync;
use App\Services\Canvas\CanvasSectionWrite;
use App\Services\Canvas\CanvasScopeProbe;
use App\Services\Canvas\CanvasTimeZones;
use App\Services\Canvas\CanvasSyncDescriber;
use App\Services\Canvas\CanvasSyncState;
use App\Services\Canvas\CanvasGroupSync;
use App\Services\Canvas\CanvasSyncPermission;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The instructor's controls for the two-way Canvas sync (App\Services\Canvas): switching it on for a course, seeing
 * how each assignment's last sync went, and taking a Discuss-it question's groups from a Canvas group set.
 */
class CanvasSyncController extends Controller
{
    const VISIT_SYNC_SECONDS = 120;

    /**
     * Opening the course's assignments page or Students page checks Canvas (at most every couple of minutes; the
     * roster at most every 15), so what the instructor sees is current without polling every course all day.
     *
     * @param Course $course
     * @return void
     */
    public static function syncOnVisit(Course $course): void
    {
        try {
            if ($course->lms_sync_enabled && Cache::add("canvas-visit-sync-$course->id", 1, self::VISIT_SYNC_SECONDS)
                && CanvasCourseContext::isSyncable($course)) {
                ProcessCanvasAssignmentSync::dispatchIfSyncable($course->id, null, 0, 15);
            }
        } catch (Exception $e) {
            (new Handler(app()))->report($e);
        }
    }

    /**
     * @param Course $course
     * @return array
     * @throws Exception
     */
    public function show(Course $course): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($course)) {
            $response['message'] = 'You are not allowed to see the Canvas sync for this course.';
            return $response;
        }
        try {
            $lti_registration = $course->getLtiRegistration();
            //a school that isn't fully set up: ask Canvas what its key allows now (at most every few minutes), so a
            //change the admin made shows up without anyone having to confirm it.  After the response: Canvas can be
            //slow, and the page shouldn't wait for it (the answer shows at the next load)
            if ($course->lms_course_id && CanvasScopeProbe::isUnsettled($lti_registration)) {
                dispatch(function () use ($lti_registration) {
                    CanvasScopeProbe::checkIfUnsettled($lti_registration);
                })->afterResponse();
            }
            //on dev, only courses on the staging Canvas get the switch
            $response['is_canvas'] = $lti_registration && CanvasCourseContext::syncAllowedForIss($lti_registration->iss);
            $response['linked'] = (bool)$course->lms_course_id;
            $response['has_access_token'] = $lti_registration && DB::table('lms_access_tokens')
                    ->where('user_id', $course->user_id)
                    ->where('school_id', $lti_registration->school_id)
                    ->exists();
            $response['enabled'] = (bool)$course->lms_sync_enabled;
            self::syncOnVisit($course);
            //the Canvas course shows times in another time zone than the instructor's in ADAPT (same moments)
            $response['time_zone_note'] = $response['is_canvas'] && $response['linked'] && $response['has_access_token']
                ? CanvasTimeZones::note($course, request()->user()->time_zone)
                : null;
            //the school's Canvas admin has enabled the sync's endpoints on ADAPT's API key
            $response['ready'] = CanvasCourseContext::isReady($lti_registration);
            //not ready, but the admin has been asked: the instructor can check whether they've made the change
            $response['waiting_on_admin'] = $response['is_canvas'] && CanvasSyncPermission::waitingOnAdmin($lti_registration);
            //the sync is on for this course, but the school's API key stopped allowing it (e.g. the admin edited it):
            //nothing syncs until the admin fixes it and the instructor checks again
            $response['paused'] = $response['is_canvas'] && $response['enabled'] && !$response['ready'];
            $response['sync_error'] = $course->lms_sync_enabled ? $course->lms_sync_error : null;
            //turning the sync on (or keeping it working) has to go through Canvas first
            $response['needs_permission'] = $response['is_canvas'] && CanvasSyncPermission::needsPermission($course);
            //changes from Canvas waiting for the instructor, and what Canvas changed in ADAPT in the last week
            $pending_by_assignment = DB::table('canvas_sync_pending')
                ->where('course_id', $course->id)
                ->select('assignment_id', DB::raw('COUNT(*) AS number'))
                ->groupBy('assignment_id')
                ->pluck('number', 'assignment_id')
                ->toArray();
            $recent_by_assignment = [];
            $describer = new CanvasSyncDescriber($course, request()->user()->time_zone);
            foreach (DB::table('canvas_sync_changes')
                         ->where('course_id', $course->id)
                         ->where('direction', 'to_adapt')
                         ->where('created_at', '>=', now()->subDays(7))
                         ->orderBy('id')
                         ->get() as $change) {
                if ($change->to_value === null || $change->to_value === 'null') {
                    //e.g. students put in their Canvas discussion groups: nothing to summarize
                    continue;
                }
                $recent_by_assignment[$change->assignment_id] = [
                    'at' => $change->created_at,
                    'summary' => $describer->label($change->item) . ': ' . $describer->value($change->item, json_decode($change->to_value, true))];
            }
            //students removed from the Canvas course, waiting for the instructor
            $response['pending_removals'] = DB::table('canvas_roster_pending')->where('course_id', $course->id)->count();
            $response['pending_total'] = array_sum($pending_by_assignment) + $response['pending_removals'];
            //points changed in Canvas that ADAPT didn't take: shown once on the assignments page, until closed
            $response['refused_points'] = $course->lms_sync_enabled ? self::refusedPointsAlerts($course, $describer) : [];
            //sections not matched with Canvas yet (as of the last sync or "Match sections"; null = not checked yet)
            $response['sections_unmatched'] = Cache::get(CanvasRosterSync::unmatchedCacheKey($course));
            //whether ADAPT can create and rename this course's Canvas sections (optional; CanvasSectionWrite)
            $response['sections_in_canvas'] = $response['is_canvas'] ? CanvasSectionWrite::status($course) : null;
            //Discuss-it questions whose groups are kept apart from their Canvas group set
            $group_notes = CanvasGroupSync::statusNotes($course);
            $response['assignments'] = DB::table('assignments')
                ->leftJoin('canvas_assignment_sync_states', 'assignments.id', '=', 'canvas_assignment_sync_states.assignment_id')
                ->where('assignments.course_id', $course->id)
                ->whereNotNull('assignments.lms_assignment_id')
                ->orderBy('assignments.order')
                ->select('assignments.id',
                    'assignments.name',
                    'canvas_assignment_sync_states.last_synced_at',
                    'canvas_assignment_sync_states.last_error',
                    'canvas_assignment_sync_states.warnings',
                    'canvas_assignment_sync_states.late_penalty_check_at')
                ->get()
                ->map(function ($assignment) use ($pending_by_assignment, $recent_by_assignment, $group_notes) {
                    $assignment->pending = $pending_by_assignment[$assignment->id] ?? 0;
                    $assignment->recent_from_canvas = $recent_by_assignment[$assignment->id] ?? null;
                    $assignment->warnings = array_map([CanvasAssignmentSync::class, 'readableWarning'],
                        $assignment->warnings ? json_decode($assignment->warnings, true) : []);
                    $assignment->warnings = array_merge($assignment->warnings, $group_notes[$assignment->id] ?? []);
                    $assignment->late_penalty_check = (bool)$assignment->late_penalty_check_at;
                    unset($assignment->late_penalty_check_at);
                    return $assignment;
                });
            $response['type'] = 'success';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error getting the Canvas sync status.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * @param Request $request
     * @param Course $course
     * @return array
     * @throws Exception
     */
    public function update(Request $request, Course $course): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($course)) {
            $response['message'] = 'You are not allowed to change the Canvas sync for this course.';
            return $response;
        }
        try {
            $enabled = (bool)$request->enabled;
            if ($enabled && !$course->lms_course_id) {
                $response['message'] = 'Please link this course to a Canvas course first.';
                return $response;
            }
            if ($enabled && CanvasSyncPermission::needsPermission($course)) {
                //Canvas is asked for the sync's endpoints; the sync is turned on when it grants them
                $response['oauth_url'] = CanvasSyncPermission::oauthUrl($course, $course->getLtiRegistration(), true);
                $response['type'] = 'permission';
                return $response;
            }
            $first_winner = $request->first_winner === CanvasSyncState::CANVAS_WINS
                ? CanvasSyncState::CANVAS_WINS
                : CanvasSyncState::ADAPT_WINS;
            if ($enabled) {
                CanvasAssignmentSync::setFirstWinner($course, $first_winner);
            }
            //(students added from the Canvas roster only have a stand-in launch while the sync is on)
            $held_launches = !$enabled && $course->lms_sync_enabled ? \App\LtiGradePassback::heldLaunches($course->id) : [];
            $course->lms_sync_enabled = $enabled;
            $course->save();
            if ($enabled) {
                ProcessCanvasAssignmentSync::dispatchIfSyncable($course->id);
                $response['message'] = ($first_winner === CanvasSyncState::CANVAS_WINS
                        ? 'The Canvas sync is on.  The first sync makes ADAPT match Canvas.'
                        : 'The Canvas sync is on.  The first sync makes Canvas match ADAPT.')
                    . '  It usually takes less than a minute.';
            } else {
                //grades held until release would otherwise never reach Canvas: send them as ADAPT did before the sync
                \App\LtiGradePassback::releaseStaleHolds($course->id, $held_launches);
                $response['message'] = "The Canvas sync is off.  ADAPT and Canvas will no longer be kept in step.";
            }
            $response['type'] = $enabled ? 'success' : 'info';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error updating the Canvas sync.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * The Canvas page where the instructor gives ADAPT the sync's permissions (when the sync is on but its token
     * doesn't have them, e.g. it was granted before the school allowed the sync).
     *
     * @param Course $course
     * @return array
     */
    public function permissionUrl(Course $course): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($course)) {
            $response['message'] = 'You are not allowed to change the Canvas sync for this course.';
            return $response;
        }
        try {
            if (request()->query('sections_check')) {
                //"Check again" for creating sections in Canvas: the school may allow it now
                CanvasSectionWrite::checkAgain($course);
            }
            $response['oauth_url'] = CanvasSyncPermission::oauthUrl($course, $course->getLtiRegistration(), true);
            $response['type'] = 'success';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error getting the Canvas permission page.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * Canvas sent the instructor back without the sync's permissions (from lms_access_granted.vue).
     *
     * @param Request $request
     * @param Course $course
     * @return array
     */
    public function permissionRefused(Request $request, Course $course): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($course)) {
            $response['message'] = 'You are not allowed to change the Canvas sync for this course.';
            return $response;
        }
        try {
            if ($request->error === 'invalid_scope') {
                $refused = CanvasSyncPermission::refused($course, $request->user(), $request->error_description, (bool)$request->sections);
                if (!empty($refused['retry'])) {
                    //Canvas refused only the optional section endpoints: ask again without them
                    $response['type'] = 'retry';
                    $response['oauth_url'] = CanvasSyncPermission::oauthUrl($course, $course->getLtiRegistration(), true);
                    return $response;
                }
                $response['type'] = 'info';
                $response['message'] = $refused['message'];
                if (!$refused['notified']) {
                    //the instructor can send the request to their Canvas admin themselves
                    $response = array_merge($response, CanvasSyncPermission::adminContact($course));
                }
            } else {
                $response['message'] = 'Canvas did not give ADAPT permission for the sync: '
                    . ($request->error_description ?: $request->error ?: 'no reason given') . '.';
            }
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            if ($request->error === 'invalid_scope') {
                //ADAPT couldn't record it or email the admin, but the instructor can still ask them
                $response['type'] = 'info';
                $response['message'] = "Your school's Canvas doesn't allow ADAPT's sync yet: your Canvas administrator needs to enable a few permissions for ADAPT.";
                try {
                    $response = array_merge($response, CanvasSyncPermission::adminContact($course));
                } catch (Exception $e) {
                    $h->report($e);
                }
                $response['message'] .= !empty($response['admin_email'])
                    ? " We weren't able to email them, so please send them the request below."
                    : ' Please contact us so we can reach them.';
            } else {
                $response['message'] = 'Canvas did not give ADAPT permission for the sync. Please try again or contact us for assistance.';
            }
        }
        return $response;
    }

    /**
     * @param Course $course
     * @return array
     * @throws Exception
     */
    public function syncNow(Course $course): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($course)) {
            $response['message'] = 'You are not allowed to sync this course.';
            return $response;
        }
        $not_syncable_reason = CanvasCourseContext::notSyncableReason($course);
        if ($not_syncable_reason) {
            $response['message'] = $not_syncable_reason;
            return $response;
        }
        ProcessCanvasAssignmentSync::dispatchIfSyncable($course->id);
        $response['type'] = 'info';
        $response['message'] = 'The sync has started.  It usually takes less than a minute.';
        return $response;
    }

    /**
     * What differs between ADAPT and Canvas, for the "Turn on the sync" popup.
     *
     * @param Course $course
     * @return array
     * @throws Exception
     */
    public function firstSyncPreview(Course $course): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($course)) {
            $response['message'] = 'You are not allowed to turn on the Canvas sync for this course.';
            return $response;
        }
        try {
            $response = (new CanvasAssignmentSync())->preview($course);
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "ADAPT couldn't compare this course with Canvas.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * Changes made in Canvas that are waiting for the instructor, by assignment.
     *
     * @param Course $course
     * @return array
     * @throws Exception
     */
    public function assignmentPending(\App\Assignment $assignment): array
    {
        //for the notice on an assignment's own pages: what's waiting for this assignment (nothing for anyone but the
        //course's owner, or when the sync is off)
        $course = $assignment->course;
        if (!$this->_ownsCourse($course) || !$course->lms_sync_enabled) {
            return ['type' => 'success', 'course_id' => $course ? $course->id : null, 'changes' => []];
        }
        $all = $this->pending($course);
        if ($all['type'] !== 'success') {
            return $all;
        }
        $mine = collect($all['assignments'])->firstWhere('id', $assignment->id);
        $changes = $mine['changes'] ?? [];
        //ADAPT's points as they are now (the waiting row has them as of the last sync, a few seconds behind a change
        //to the questions)
        foreach ($changes as $index => $change) {
            if ($change['item'] === 'points') {
                $total = (new \App\Assignment())->getTotalPointsByAssignmentId([$assignment], [$assignment->id])[$assignment->id] ?? null;
                if ($total === null && $assignment->points_per_question === 'question weight') {
                    $total = $assignment->total_points;
                }
                $changes[$index]['adapt'] = (new CanvasSyncDescriber($course, request()->user()->time_zone))->value('points', $total === null ? 0 : (float)$total);
            }
        }
        return ['type' => 'success', 'course_id' => $course->id, 'changes' => $changes];
    }

    /**
     * @param Course $course
     * @return array
     */
    public function pending(Course $course): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($course)) {
            $response['message'] = 'You are not allowed to see the Canvas changes for this course.';
            return $response;
        }
        try {
            $describer = new CanvasSyncDescriber($course, request()->user()->time_zone);
            $rows = DB::table('canvas_sync_pending')
                ->join('assignments', 'canvas_sync_pending.assignment_id', '=', 'assignments.id')
                ->where('canvas_sync_pending.course_id', $course->id)
                ->orderBy('assignments.order')
                ->orderBy('canvas_sync_pending.id')
                ->select('canvas_sync_pending.*', 'assignments.name AS assignment_name', 'assignments.late_policy')
                ->get();
            $assignments = [];
            foreach ($rows as $row) {
                if (!isset($assignments[$row->assignment_id])) {
                    $assignments[$row->assignment_id] = ['id' => $row->assignment_id,
                        'name' => $row->assignment_name,
                        'late_penalties_may_change' => $row->late_policy === 'deduction',
                        'changes' => []];
                }
                $assignments[$row->assignment_id]['changes'][] = [
                    'item' => $row->item,
                    'label' => $describer->label($row->item),
                    'adapt' => $describer->value($row->item, json_decode($row->adapt_value, true)),
                    'canvas' => $describer->value($row->item, json_decode($row->canvas_value, true)),
                    'since' => $row->created_at];
            }
            $response['assignments'] = array_values($assignments);
            $response['removals'] = CanvasRosterSync::pendingRemovals($course);
            $response['type'] = 'success';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error getting the changes from Canvas.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * The instructor's decision on changes made in Canvas: accept them (ADAPT takes Canvas's values) or keep
     * ADAPT's (Canvas is set back).
     *
     * @param Request $request
     * @param Course $course
     * @return array
     * @throws Exception
     */
    public function decidePending(Request $request, Course $course): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($course)) {
            $response['message'] = 'You are not allowed to change the Canvas sync for this course.';
            return $response;
        }
        $assignment = Assignment::find($request->assignment_id);
        $decision = $request->decision;
        if (!$assignment || (int)$assignment->course_id !== (int)$course->id || !in_array($decision, ['accept', 'keep_adapt'])) {
            $response['message'] = 'Please choose an assignment in this course and whether to accept the changes.';
            return $response;
        }
        $items = DB::table('canvas_sync_pending')
            ->where('assignment_id', $assignment->id)
            ->when(is_array($request->items) && $request->items, function ($query) use ($request) {
                $query->whereIn('item', array_map('strval', $request->items));
            })
            ->pluck('item')
            ->toArray();
        if (!$items) {
            $response['type'] = 'info';
            $response['message'] = 'There are no changes from Canvas waiting for this assignment.';
            return $response;
        }
        $not_syncable_reason = CanvasCourseContext::notSyncableReason($course);
        if ($not_syncable_reason) {
            $response['message'] = $not_syncable_reason;
            return $response;
        }
        try {
            if ($decision === 'keep_adapt') {
                CanvasAssignmentSync::keepAdapt($assignment, $items);
            }
            $result = (new CanvasAssignmentSync())->syncCourse($course, [$assignment->id],
                $decision === 'accept' ? [$assignment->id => $items] : []);
            $assignment_result = $result['results'][$assignment->id] ?? null;
            if ($result['type'] === 'locked') {
                $response['message'] = 'The sync is running for this course right now.  Please try again in a minute.';
                return $response;
            }
            if ($result['type'] !== 'success' || !$assignment_result || $assignment_result['type'] !== 'success') {
                $response['message'] = $assignment_result['message'] ?? $result['message'];
                return $response;
            }
            $failed = array_intersect_key($assignment_result['failed'], array_flip($items));
            if ($failed) {
                $response['message'] = implode(' ', array_unique(array_values($failed)));
                return $response;
            }
            $response['late_penalty_check'] = (bool)DB::table('canvas_assignment_sync_states')
                ->where('assignment_id', $assignment->id)
                ->value('late_penalty_check_at');
            $response['type'] = 'success';
            $response['message'] = $decision === 'accept'
                ? "ADAPT now has the changes from Canvas for $assignment->name."
                : "ADAPT kept its settings for $assignment->name, and Canvas has been set back to match.";
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error saving your decision.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * What the sync has changed, newest first.
     *
     * @param Course $course
     * @return array
     * @throws Exception
     */
    public function changes(Course $course): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($course)) {
            $response['message'] = 'You are not allowed to see the Canvas changes for this course.';
            return $response;
        }
        try {
            $describer = new CanvasSyncDescriber($course, request()->user()->time_zone);
            $response['changes'] = DB::table('canvas_sync_changes')
                ->join('assignments', 'canvas_sync_changes.assignment_id', '=', 'assignments.id')
                ->where('canvas_sync_changes.course_id', $course->id)
                ->orderBy('canvas_sync_changes.id', 'desc')
                ->limit(200)
                ->select('canvas_sync_changes.*', 'assignments.name AS assignment_name')
                ->get()
                ->map(function ($change) use ($describer) {
                    return ['id' => $change->id,
                        'at' => $change->created_at,
                        'assignment_name' => $change->assignment_name,
                        'direction' => $change->direction,
                        'label' => $describer->label($change->item),
                        'from' => $describer->value($change->item, json_decode($change->from_value, true)),
                        'to' => $describer->value($change->item, json_decode($change->to_value, true)),
                        'note' => $change->note];
                })
                ->merge(DB::table('canvas_roster_changes')
                    ->where('course_id', $course->id)
                    ->orderBy('id', 'desc')
                    ->limit(200)
                    ->get()
                    ->map(function ($change) {
                        return ['id' => "roster-$change->id",
                            'at' => $change->created_at,
                            'assignment_name' => $change->student_name,
                            'direction' => "roster_$change->kind",
                            'label' => $change->kind === 'renamed' ? 'Section name' : (in_array($change->kind, ['moved', 'placed', 'added']) ? 'Section' : 'Enrollment'),
                            'from' => $change->from_section ?? '',
                            'to' => $change->to_section ?? ($change->kind === 'unenrolled' ? 'Unenrolled' : ''),
                            'note' => $change->note];
                    }))
                ->sortByDesc('at')
                ->values()
                ->take(200);
            $response['type'] = 'success';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error getting the sync's changes.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * Both sides' sections and how they're paired ("Match sections").
     *
     * @param Course $course
     * @return array
     * @throws Exception
     */
    public function sections(Course $course): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($course)) {
            $response['message'] = 'You are not allowed to match the sections for this course.';
            return $response;
        }
        $not_syncable_reason = CanvasCourseContext::notSyncableReason($course, true);
        if ($not_syncable_reason) {
            $response['message'] = $not_syncable_reason;
            return $response;
        }
        try {
            $response = (new CanvasRosterSync())->sectionMatching($course);
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "ADAPT couldn't get the Canvas sections.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * Saves the instructor's section pairs; with the sync on, students are placed in their sections right away.
     *
     * @param Request $request
     * @param Course $course
     * @return array
     * @throws Exception
     */
    public function updateSections(Request $request, Course $course): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($course)) {
            $response['message'] = 'You are not allowed to match the sections for this course.';
            return $response;
        }
        $not_syncable_reason = CanvasCourseContext::notSyncableReason($course, true);
        if ($not_syncable_reason) {
            $response['message'] = $not_syncable_reason;
            return $response;
        }
        if (!is_array($request->pairs)) {
            $response['message'] = 'Please choose a Canvas section, or "Leave unmatched", for each ADAPT section.';
            return $response;
        }
        try {
            $response = (new CanvasRosterSync())->saveMatching($course, $request->pairs,
                is_array($request->unpaired_canvas_section_ids) ? $request->unpaired_canvas_section_ids : [],
                is_array($request->add_in_adapt_canvas_section_ids) ? $request->add_in_adapt_canvas_section_ids : []);
            if (($response['type'] === 'success' || !empty($response['saved'])) && $course->lms_sync_enabled) {
                ProcessCanvasAssignmentSync::dispatchIfSyncable($course->id);
                if ($response['type'] === 'success') {
                    $response['message'] = 'The sections are matched. Students are being placed in their sections now.';
                }
            }
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error saving the sections.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * Students in the Canvas course who haven't opened ADAPT yet (the Students page).  Courses that can't read the
     * Canvas roster get type "unavailable", and the page shows nothing.
     *
     * @param Course $course
     * @return array
     * @throws Exception
     */
    public function notStarted(Course $course): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($course)) {
            $response['message'] = 'You are not allowed to see the Canvas roster for this course.';
            return $response;
        }
        $lti_registration = $course->getLtiRegistration();
        if (!$lti_registration || !CanvasCourseContext::syncAllowedForIss($lti_registration->iss)
            || CanvasCourseContext::notSyncableReason($course, true)) {
            return ['type' => 'unavailable'];
        }
        try {
            $response = (new CanvasRosterSync())->notStarted($course);
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "ADAPT couldn't read the Canvas roster.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * The instructor's decision on a student removed from the Canvas course: unenroll them from ADAPT (deleting
     * their work in the course) or keep them.
     *
     * @param Request $request
     * @param Course $course
     * @return array
     * @throws Exception
     */
    public function decideRemoved(Request $request, Course $course): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($course)) {
            $response['message'] = 'You are not allowed to change the enrollments for this course.';
            return $response;
        }
        $user = User::find($request->user_id);
        if (!$user || !in_array($request->decision, ['unenroll', 'keep'])) {
            $response['message'] = 'Please choose a student and whether to unenroll them.';
            return $response;
        }
        try {
            $response = (new CanvasRosterSync())->decideRemoved($course, $user, $request->decision);
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error saving your decision.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * @param Course $course
     * @return array
     * @throws Exception
     */
    public function groupSets(Course $course): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($course)) {
            $response['message'] = 'You are not allowed to see the Canvas group sets for this course.';
            return $response;
        }
        if (!CanvasCourseContext::isSyncable($course)) {
            $response['message'] = 'Turn on the Canvas sync for this course to use Canvas group sets.';
            return $response;
        }
        try {
            return (new CanvasGroupSync())->groupSets($course);
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error getting the Canvas group sets.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * @param Assignment $assignment
     * @return array
     * @throws Exception
     */
    public function groupSetsByAssignment(Assignment $assignment): array
    {
        return $this->groupSets($assignment->course);
    }

    /**
     * @param Request $request
     * @param Assignment $assignment
     * @param Question $question
     * @return array
     * @throws Exception
     */
    public function updateGroupSet(Request $request, Assignment $assignment, Question $question): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($assignment->course)) {
            $response['message'] = 'You are not allowed to change the groups for this question.';
            return $response;
        }
        if (!CanvasCourseContext::isSyncable($assignment->course)) {
            $response['message'] = 'Turn on the Canvas sync for this course to use Canvas group sets.';
            return $response;
        }
        if (!DB::table('assignment_question')->where('assignment_id', $assignment->id)->where('question_id', $question->id)->exists()) {
            $response['message'] = 'That question is not in this assignment.';
            return $response;
        }
        try {
            $group_category_id = $request->lms_group_category_id ? (string)$request->lms_group_category_id : null;
            return (new CanvasGroupSync())->bind($assignment, $question->id, $group_category_id);
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error taking the groups from Canvas.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * "Refresh from Canvas" under "Groups from Canvas" in a question's Discuss-it settings.
     *
     * @param Assignment $assignment
     * @param Question $question
     * @return array
     * @throws Exception
     */
    public function refreshGroupSet(Assignment $assignment, Question $question): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($assignment->course)) {
            $response['message'] = 'You are not allowed to refresh the groups for this question.';
            return $response;
        }
        if (!CanvasCourseContext::isSyncable($assignment->course)) {
            $response['message'] = 'Turn on the Canvas sync for this course to use Canvas group sets.';
            return $response;
        }
        try {
            return (new CanvasGroupSync())->refreshNow($assignment, $question->id);
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error getting the groups from Canvas.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * @param Assignment $assignment
     * @return array
     * @throws Exception
     */
    public function passBackRubrics(Assignment $assignment): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($assignment->course)) {
            $response['message'] = 'You are not allowed to send these rubrics to Canvas.';
            return $response;
        }
        if (!$assignment->show_scores) {
            $response['message'] = 'Rubric results are sent to Canvas once scores are released.';
            return $response;
        }
        ProcessCanvasRubricPassback::dispatchIfSyncable($assignment->id);
        $response['type'] = 'info';
        $response['message'] = 'The rubric results are being sent to Canvas.';
        return $response;
    }

    /**
     * The instructor has been asked about late penalties after due dates came from Canvas.
     *
     * @param Assignment $assignment
     * @return array
     */
    /**
     * Points changed in Canvas that ADAPT didn't take (CanvasPointsPull), whose alert hasn't been closed:
     * the latest for each assignment.
     *
     * @param Course $course
     * @param CanvasSyncDescriber $describer
     * @return array
     */
    public static function refusedPointsAlerts(Course $course, CanvasSyncDescriber $describer): array
    {
        $alerts = [];
        foreach (DB::table('canvas_sync_changes')
                     ->join('assignments', 'canvas_sync_changes.assignment_id', '=', 'assignments.id')
                     ->where('canvas_sync_changes.course_id', $course->id)
                     ->where('canvas_sync_changes.item', 'points')
                     ->where('canvas_sync_changes.direction', 'refused')
                     ->whereNull('canvas_sync_changes.alert_closed_at')
                     ->orderBy('canvas_sync_changes.id')
                     ->select('canvas_sync_changes.*', 'assignments.name AS assignment_name')
                     ->get() as $change) {
            $ids = isset($alerts[$change->assignment_id]) ? $alerts[$change->assignment_id]['ids'] : [];
            $ids[] = $change->id;
            $alerts[$change->assignment_id] = [
                'ids' => $ids,
                'assignment_id' => $change->assignment_id,
                'assignment_name' => $change->assignment_name,
                'canvas_points' => $describer->value('points', json_decode($change->from_value, true)),
                'adapt_points' => $describer->value('points', json_decode($change->to_value, true)),
                'reason' => $change->note];
        }
        return array_values($alerts);
    }

    /**
     * The instructor closed the alert about points from Canvas ADAPT didn't take: it isn't shown again.
     *
     * @param Request $request
     * @param Course $course
     * @return array
     */
    public function closeRefusedPointsAlert(Request $request, Course $course): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($course)) {
            $response['message'] = 'You are not allowed to update this course.';
            return $response;
        }
        DB::table('canvas_sync_changes')
            ->where('course_id', $course->id)
            ->where('item', 'points')
            ->where('direction', 'refused')
            ->whereIn('id', array_map('intval', (array)$request->input('ids', [])))
            ->update(['alert_closed_at' => now()]);
        $response['type'] = 'success';
        return $response;
    }

    public function latePenaltyCheckDone(Assignment $assignment): array
    {
        $response['type'] = 'error';
        if (!$this->_ownsCourse($assignment->course)) {
            $response['message'] = 'You are not allowed to update this assignment.';
            return $response;
        }
        DB::table('canvas_assignment_sync_states')
            ->where('assignment_id', $assignment->id)
            ->update(['late_penalty_check_at' => null]);
        $response['type'] = 'success';
        return $response;
    }

    /**
     * @param Course|null $course
     * @return bool
     */
    private function _ownsCourse(?Course $course): bool
    {
        return $course && request()->user() && (int)$course->user_id === (int)request()->user()->id;
    }
}
