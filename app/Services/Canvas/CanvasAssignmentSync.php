<?php

namespace App\Services\Canvas;

use App\Assignment;
use App\CanvasAPI;
use App\Jobs\ProcessCanvasAssignmentSync;
use App\Course;
use App\Exceptions\Handler;
use App\LtiGradePassback;
use App\LtiLaunch;
use App\Section;
use App\Services\LatePenaltyRecalculator;
use App\Submission;
use App\User;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Keeps each ADAPT assignment and its Canvas assignment in step, both ways:
 *   - shown in ADAPT        <-> published in Canvas
 *   - assign-to dates       <-> Canvas dates ("Everyone" and section/student overrides; Canvas group overrides
 *                               become per-student dates in ADAPT)
 *   - total points          <-> Canvas points possible (from Canvas only when CanvasPointsPull allows it)
 *
 * Each run compares both sides with the last state they agreed on (canvas_assignment_sync_states).  What ADAPT
 * changed is copied to Canvas.  What Canvas changed: "published" is copied to ADAPT straight away; dates and points
 * wait in canvas_sync_pending until the instructor accepts them (or keeps ADAPT's), on the assignments page or from
 * the hourly email (email:canvasLatePenaltyChecks).  When both changed the same thing, the more recent change wins.
 * The first time an assignment is synced, the side the instructor chose when turning the sync on wins (ADAPT unless
 * they chose Canvas); that choice was their confirmation, so nothing is held.  Every change is recorded in
 * canvas_sync_changes ("Recent changes").
 *
 * A change Canvas or ADAPT refuses (e.g. Canvas won't unpublish an assignment with submissions) is recorded and not
 * retried until one side changes again, so it isn't retried every few minutes.
 */
class CanvasAssignmentSync
{
    /**
     * @param Course $course
     * @param array|null $assignment_ids only these (null = every linked assignment in the course)
     * @param array $accept_items [assignment id => [items]] changes from Canvas the instructor just accepted
     * @param int $roster_every_minutes a full sync also takes the roster from Canvas, unless it did in the last this
     *                                  many minutes (0: always, as for "Sync now")
     * @return array ['type' => 'success'|'error'|'skipped', 'message' => string, 'results' => [assignment id => ...]]
     */
    public function syncCourse(Course $course, ?array $assignment_ids = null, array $accept_items = [], int $roster_every_minutes = 0): array
    {
        $not_syncable_reason = CanvasCourseContext::notSyncableReason($course);
        if ($not_syncable_reason) {
            if ($course->lms_sync_enabled) {
                $this->_saveCourseError($course, $not_syncable_reason);
            }
            return ['type' => 'skipped', 'message' => $not_syncable_reason, 'results' => []];
        }
        $lock = Cache::lock("canvas-sync-course-$course->id", 300);
        if (!$lock->get()) {
            return ['type' => 'locked', 'message' => "Course $course->id is already being synced.", 'results' => []];
        }
        try {
            $context = new CanvasCourseContext($course);
            if ($assignment_ids === null && self::rosterDue($course, $roster_every_minutes)) {
                //a full sync also takes the roster from Canvas: section membership, and students removed there
                Cache::put(self::rosterCacheKey($course), now()->timestamp, now()->addDay());
                try {
                    (new CanvasRosterSync())->syncRoster($course, $context);
                } catch (Throwable $e) {
                    $this->_report($e);
                }
                //and adds the Canvas students who haven't opened ADAPT yet
                try {
                    (new CanvasPreregistration())->sync($course, $context);
                } catch (Throwable $e) {
                    $this->_report($e);
                }
            }
            $assignments = Assignment::where('course_id', $course->id)
                ->whereNotNull('lms_assignment_id')
                ->when($assignment_ids !== null, function ($query) use ($assignment_ids) {
                    $query->whereIn('id', $assignment_ids);
                })
                ->get();
            if ($assignments->isEmpty()) {
                $this->_saveCourseError($course, null);
                return ['type' => 'success', 'message' => 'No linked assignments.', 'results' => []];
            }
            $canvas_assignments = $this->_canvasAssignments($context, $assignments);
            if ($canvas_assignments['type'] === 'error') {
                if (stripos($canvas_assignments['message'], 'Insufficient scopes') !== false) {
                    //the token doesn't have the sync's endpoints after all: ask for them again
                    DB::table('lms_access_tokens')
                        ->where('user_id', $course->user_id)
                        ->where('school_id', $course->school_id)
                        ->update(['sync_scopes' => 0]);
                }
                $message = CanvasCourseContext::explainCanvasError($canvas_assignments['message']);
                $this->_saveCourseError($course, $message);
                return ['type' => 'error', 'message' => $message, 'results' => []];
            }
            $canvas_assignments = $canvas_assignments['assignments'];
            $group_members = $context->groupMembersForOverrides(array_values($canvas_assignments));
            $results = [];
            foreach ($assignments as $assignment) {
                $canvas_assignment = $canvas_assignments[(string)$assignment->lms_assignment_id] ?? null;
                if (!$canvas_assignment) {
                    $results[$assignment->id] = $this->_saveError($assignment, self::notFoundInCanvasMessage($assignment));
                    continue;
                }
                try {
                    $results[$assignment->id] = $this->syncAssignment($context, $assignment, $canvas_assignment, $group_members, $accept_items[$assignment->id] ?? []);
                    if ($results[$assignment->id]['type'] === 'success') {
                        $this->_holdOrReleaseGrades($assignment);
                        $this->_showRubric($context, $assignment);
                    }
                } catch (Throwable $e) {
                    $this->_report($e);
                    $results[$assignment->id] = $this->_saveError($assignment, CanvasCourseContext::readableCanvasError($e->getMessage()));
                }
            }
            if ($assignment_ids === null) {
                //scores Canvas didn't take without a launch (e.g. while an assignment was unpublished)
                try {
                    CanvasPreregistration::retryHeld($course);
                } catch (Throwable $e) {
                    $this->_report($e);
                }
            }
            $this->_saveCourseError($course, null);
            return ['type' => 'success', 'message' => 'Synced.', 'results' => $results];
        } catch (Throwable $e) {
            $this->_report($e);
            $readable = CanvasCourseContext::readableCanvasError($e->getMessage());
            $this->_saveCourseError($course, $readable === $e->getMessage() ? "The sync stopped with an error: $readable" : $readable);
            return ['type' => 'error', 'message' => $e->getMessage(), 'results' => []];
        } finally {
            $lock->release();
        }
    }

    /**
     * @param CanvasCourseContext $context
     * @param Assignment $assignment
     * @param array $canvas_assignment
     * @param array $group_members
     * @param array $accept_items changes from Canvas the instructor just accepted (canvas_sync_pending items)
     * @return array ['type' => 'success', 'pushed' => [keys], 'pulled' => [keys], 'held' => [keys], 'failed' => [key => message]]
     * @throws Exception
     */
    public function syncAssignment(CanvasCourseContext $context,
                                   Assignment          $assignment,
                                   array               $canvas_assignment,
                                   array               $group_members,
                                   array               $accept_items = []): array
    {
        $states = $this->states($context, $assignment, $canvas_assignment, $group_members);
        $timings = $states['timings'];
        $adapt = $states['adapt'];
        $canvas = $states['canvas'];

        $sync_state = DB::table('canvas_assignment_sync_states')->where('assignment_id', $assignment->id)->first();
        //values read back from MySQL's JSON columns are put back in the shape they're compared in (canonicalValue)
        $last_agreed = $sync_state ? CanvasSyncState::decodeState($sync_state->state) : null;
        $failures = [];
        foreach ($sync_state && $sync_state->failures ? json_decode($sync_state->failures, true) : [] as $key => $failure) {
            $failure['adapt'] = CanvasSyncState::canonicalValue($failure['adapt'] ?? null);
            $failure['canvas'] = CanvasSyncState::canonicalValue($failure['canvas'] ?? null);
            $failures[$key] = $failure;
        }
        $first_sync = $last_agreed === null;
        //the first sync was confirmed by the instructor when they turned the sync on (or ADAPT created the
        //Canvas assignment), so it isn't held for them again
        //(a Canvas assignment ADAPT created is a copy of ADAPT's: always made to match ADAPT)
        $first_winner = $sync_state && $sync_state->first_winner === CanvasSyncState::CANVAS_WINS
            && !DB::table('canvas_created_by_adapt')
                ->where('lms_course_id', (string)$context->lmsCourseId())
                ->where('lms_assignment_id', (string)$assignment->lms_assignment_id)
                ->exists()
            ? CanvasSyncState::CANVAS_WINS
            : CanvasSyncState::ADAPT_WINS;
        $tie_breaker = $first_sync ? $first_winner : $this->_tieBreaker($assignment, $timings, $canvas_assignment);
        $merge = CanvasSyncState::merge($adapt['state'], $canvas['state'], $last_agreed, $tie_breaker);
        $merged = $merge['merged'];
        $notes = [];

        //points from Canvas are only taken when that can't quietly change grades (CanvasPointsPull); otherwise
        //ADAPT keeps its points, Canvas is set back, and the instructor is told why
        if (array_key_exists('points', $adapt['state'])
            && ($merge['winners']['points'] ?? null) === CanvasSyncState::CANVAS_WINS) {
            $reason = CanvasPointsPull::refusalReason($assignment, $merged['points'] ?? null);
            if ($reason) {
                $this->_logChange($assignment, 'points', 'refused', $canvas['state']['points'] ?? null, $adapt['state']['points'], $reason);
                $merged['points'] = $adapt['state']['points'];
                $notes['points'] = 'skip_log';
            }
        }

        //a change that was refused before, with neither side changed since, is left alone
        $skipped_keys = [];
        foreach ($failures as $key => $failure) {
            $a = $adapt['state'][$key] ?? null;
            $c = $canvas['state'][$key] ?? null;
            if ($failure['adapt'] === $a && $failure['canvas'] === $c) {
                $skipped_keys[] = $key;
            } else {
                unset($failures[$key]);
            }
        }
        $push_keys = array_values(array_diff(CanvasSyncState::changedKeys($canvas['state'], $merged), $skipped_keys));
        $canvas_won_keys = array_values(array_diff(CanvasSyncState::changedKeys($adapt['state'], $merged), $skipped_keys));

        //what Canvas changed: published goes straight through; dates and points wait for the instructor, unless
        //they've just accepted them or chose "Make ADAPT match Canvas" for the first sync
        $pull_keys = [];
        $held_keys = [];
        foreach ($canvas_won_keys as $key) {
            if ($key === 'published' || $first_sync || in_array($key, $accept_items, true)) {
                $pull_keys[] = $key;
            } else {
                $held_keys[] = $key;
            }
        }

        $warnings = array_map(function ($unmapped) {
            return self::unmappedMessage($unmapped);
        }, $adapt['unmapped']);
        $failed = [];
        if ($push_keys) {
            $push = $this->_push($context, $assignment, $canvas_assignment, $canvas, $merged, $push_keys);
            $failed = array_merge($failed, $push['failed']);
            $warnings = array_merge($warnings, $push['warnings']);
        }
        if ($pull_keys) {
            $failed = array_merge($failed, $this->_pull($context, $assignment, $timings, $merged, $pull_keys));
        }

        $new_agreed = $merged;
        //held changes and failures keep the last agreed value, so the next run still sees them
        foreach (array_merge($skipped_keys, array_keys($failed), $held_keys) as $key) {
            if (isset($failed[$key])) {
                $failures[$key] = ['adapt' => $adapt['state'][$key] ?? null,
                    'canvas' => $canvas['state'][$key] ?? null,
                    'message' => $failed[$key]];
            }
            if ($last_agreed !== null && array_key_exists($key, $last_agreed)) {
                $new_agreed[$key] = $last_agreed[$key];
            } else {
                unset($new_agreed[$key]);
            }
        }
        DB::table('canvas_assignment_sync_states')->updateOrInsert(
            ['assignment_id' => $assignment->id],
            ['lms_assignment_id' => (string)$assignment->lms_assignment_id,
                'state' => json_encode(CanvasSyncState::sortState($new_agreed)),
                'failures' => $failures ? json_encode($failures) : null,
                'warnings' => $warnings ? json_encode(array_values(array_unique($warnings))) : null,
                'last_synced_at' => now(),
                'last_error' => $failed ? implode(' ', array_unique(array_values($failed))) : null,
                'updated_at' => now(),
                'created_at' => $sync_state->created_at ?? now()]);

        $pushed = array_values(array_diff($push_keys, array_keys($failed)));
        $pulled = array_values(array_diff($pull_keys, array_keys($failed)));
        foreach ($pushed as $key) {
            if (($notes[$key] ?? null) !== 'skip_log') {
                $this->_logChange($assignment, $key, 'to_canvas', $canvas['state'][$key] ?? null, $merged[$key] ?? null,
                    $first_sync ? 'First sync: Canvas was made to match ADAPT.' : null);
            }
        }
        foreach ($pulled as $key) {
            $note = $first_sync
                ? 'First sync: ADAPT was made to match Canvas, as you chose.'
                : (in_array($key, $accept_items, true) ? 'You accepted this change from Canvas.' : 'Changed in Canvas; copied automatically.');
            $this->_logChange($assignment, $key, 'to_adapt', $adapt['state'][$key] ?? null, $merged[$key] ?? null, $note);
        }
        $this->_updatePending($assignment, $adapt['state'], $canvas['state'], $held_keys, $pushed);

        //the name: renamed in ADAPT goes to Canvas; renamed in Canvas waits for the instructor's OK
        $name_failure = $this->_syncName($context, $assignment, $canvas_assignment, $sync_state,
            $first_sync ? $first_winner : null, $tie_breaker, in_array('name', $accept_items, true));
        if ($name_failure) {
            $failed['name'] = $name_failure;
            DB::table('canvas_assignment_sync_states')
                ->where('assignment_id', $assignment->id)
                ->update(['last_error' => implode(' ', array_unique(array_values($failed)))]);
        } else if ($this->_namePushed !== null) {
            $pushed[] = 'name';
        }

        return ['type' => 'success',
            'pushed' => $pushed,
            'pulled' => $pulled,
            'held' => $held_keys,
            'failed' => $failed];
    }

    /**
     * Both sides of one linked assignment, as CanvasSyncState states.
     *
     * @param CanvasCourseContext $context
     * @param Assignment $assignment
     * @param array $canvas_assignment
     * @param array $group_members
     * @return array ['adapt' => [...], 'canvas' => [...], 'timings' => [...]]
     * @throws Exception
     */
    public function states(CanvasCourseContext $context, Assignment $assignment, array $canvas_assignment, array $group_members): array
    {
        $canvas_user_by_user_id = $context->canvasUserByUserId();
        $canvas_section_by_section_id = $context->canvasSectionBySectionId();
        $timings = $this->adaptTimings($assignment);
        $adapt = CanvasSyncState::fromAdapt((bool)$assignment->shown,
            $timings,
            $canvas_section_by_section_id,
            $canvas_user_by_user_id,
            $this->_totalPoints($assignment));
        $canvas = CanvasSyncState::fromCanvas($canvas_assignment,
            array_values($canvas_section_by_section_id),
            array_values($canvas_user_by_user_id),
            $group_members);
        if (!array_key_exists('points', $adapt['state'])) {
            //formative assignments: Canvas's points are left as they are
            unset($canvas['state']['points']);
        }
        return ['adapt' => $adapt, 'canvas' => $canvas, 'timings' => $timings];
    }

    /**
     * For the "Turn on the sync" popup: what differs between ADAPT and Canvas for each linked assignment that
     * hasn't been synced yet, so the instructor can choose which side the first sync keeps.
     *
     * @param Course $course
     * @return array ['type' => ..., 'assignments' => [['id', 'name', 'differences' => [['item', 'label', 'adapt',
     *               'canvas', 'canvas_note'], ...]], ...], 'message' => ...]
     */
    public function preview(Course $course): array
    {
        $not_syncable_reason = CanvasCourseContext::notSyncableReason($course, true);
        if ($not_syncable_reason) {
            return ['type' => 'error', 'message' => $not_syncable_reason, 'assignments' => []];
        }
        $context = new CanvasCourseContext($course);
        //assignments synced before (the sync was on, then turned off) aren't part of the first sync: they carry on
        //from what both sides last agreed on, so what changed on either side since then is shown separately
        $last_agreed_by_id = DB::table('canvas_assignment_sync_states')
            ->join('assignments', 'canvas_assignment_sync_states.assignment_id', '=', 'assignments.id')
            ->where('assignments.course_id', $course->id)
            ->whereNotNull('canvas_assignment_sync_states.state')
            ->pluck('canvas_assignment_sync_states.state', 'canvas_assignment_sync_states.assignment_id')
            ->toArray();
        $last_names_by_id = DB::table('canvas_assignment_sync_states')
            ->whereIn('assignment_id', array_keys($last_agreed_by_id))
            ->get(['assignment_id', 'adapt_name', 'canvas_name'])
            ->keyBy('assignment_id');
        $all_assignments = Assignment::where('course_id', $course->id)
            ->whereNotNull('lms_assignment_id')
            ->orderBy('order')
            ->get();
        if ($all_assignments->isEmpty()) {
            return ['type' => 'success', 'assignments' => [], 'already_synced' => []];
        }
        $canvas_assignments = $this->_canvasAssignments($context, $all_assignments);
        if ($canvas_assignments['type'] === 'error') {
            return ['type' => 'error', 'message' => CanvasCourseContext::explainCanvasError($canvas_assignments['message']), 'assignments' => []];
        }
        $canvas_assignments = $canvas_assignments['assignments'];
        $group_members = $context->groupMembersForOverrides(array_values($canvas_assignments));
        $describer = new CanvasSyncDescriber($course, optional(request()->user())->time_zone);
        $already_synced = [];
        foreach ($all_assignments->filter(function ($assignment) use ($last_agreed_by_id) {
            return isset($last_agreed_by_id[$assignment->id]);
        }) as $assignment) {
            $canvas_assignment = $canvas_assignments[(string)$assignment->lms_assignment_id] ?? null;
            if (!$canvas_assignment) {
                $already_synced[] = ['id' => $assignment->id, 'name' => $assignment->name, 'differences' => [],
                    'error' => self::notFoundInCanvasMessage($assignment)];
                continue;
            }
            $differences = $this->_whatTheNextSyncDoes($context, $assignment, $canvas_assignment, $group_members,
                CanvasSyncState::decodeState($last_agreed_by_id[$assignment->id]), $describer);
            $canvas_name = (string)($canvas_assignment['name'] ?? '');
            $wanted = $this->_canvasName($context, $assignment);
            $last_names = $last_names_by_id[$assignment->id] ?? null;
            $name_outcome = self::nameOutcome($canvas_name, $wanted, (string)$assignment->name, $last_names->adapt_name ?? null,
                $last_names->canvas_name ?? null, CanvasSyncState::ADAPT_WINS,
                $this->_tieBreaker($assignment, $this->adaptTimings($assignment), $canvas_assignment), $assignment->isBetaAssignment());
            if ($name_outcome !== self::NAME_NONE) {
                $differences[] = ['item' => 'name', 'label' => 'Name in Canvas', 'adapt' => $wanted, 'canvas' => $canvas_name,
                    'outcome' => $name_outcome,
                    'note' => $name_outcome === self::NAME_REFUSED
                        ? "it's a Beta assignment, so its name comes from the Alpha assignment" : null];
            }
            if ($differences) {
                $already_synced[] = ['id' => $assignment->id, 'name' => $assignment->name, 'differences' => $differences];
            }
        }
        //Canvas assignments ADAPT created are copies of ADAPT's: their first sync makes Canvas match ADAPT
        $created_by_adapt = self::createdByAdapt($course);
        foreach ($all_assignments as $assignment) {
            if (isset($last_agreed_by_id[$assignment->id])
                || !in_array((string)$assignment->lms_assignment_id, $created_by_adapt, true)) {
                continue;
            }
            $canvas_assignment = $canvas_assignments[(string)$assignment->lms_assignment_id] ?? null;
            if (!$canvas_assignment) {
                continue;
            }
            $states = $this->states($context, $assignment, $canvas_assignment, $group_members);
            $differences = [];
            foreach (array_unique(array_merge(array_keys($states['adapt']['state']), array_keys($states['canvas']['state']))) as $item) {
                $a = $states['adapt']['state'][$item] ?? null;
                $c = $states['canvas']['state'][$item] ?? null;
                if ($a !== $c) {
                    $differences[] = ['item' => $item,
                        'label' => $describer->label($item),
                        'adapt' => $describer->value($item, $a),
                        'canvas' => $describer->value($item, $c),
                        'outcome' => 'to_canvas',
                        'note' => null];
                }
            }
            $wanted = $this->_canvasName($context, $assignment);
            if ((string)($canvas_assignment['name'] ?? '') !== $wanted) {
                $differences[] = ['item' => 'name', 'label' => 'Name in Canvas', 'adapt' => $wanted,
                    'canvas' => (string)($canvas_assignment['name'] ?? ''), 'outcome' => 'to_canvas', 'note' => null];
            }
            if ($differences) {
                $already_synced[] = ['id' => $assignment->id, 'name' => $assignment->name, 'differences' => $differences,
                    'created_in_adapt' => true];
            }
        }
        $assignments = $all_assignments->filter(function ($assignment) use ($last_agreed_by_id, $created_by_adapt) {
            return !isset($last_agreed_by_id[$assignment->id])
                && !in_array((string)$assignment->lms_assignment_id, $created_by_adapt, true);
        });
        $preview = [];
        foreach ($assignments as $assignment) {
            $canvas_assignment = $canvas_assignments[(string)$assignment->lms_assignment_id] ?? null;
            if (!$canvas_assignment) {
                $preview[] = ['id' => $assignment->id, 'name' => $assignment->name, 'differences' => [],
                    'error' => self::notFoundInCanvasMessage($assignment)];
                continue;
            }
            $states = $this->states($context, $assignment, $canvas_assignment, $group_members);
            $adapt = $states['adapt']['state'];
            $canvas = $states['canvas']['state'];
            $differences = [];
            foreach (array_unique(array_merge(array_keys($adapt), array_keys($canvas))) as $item) {
                $a = $adapt[$item] ?? null;
                $c = $canvas[$item] ?? null;
                if ($a === $c) {
                    continue;
                }
                $differences[] = ['item' => $item,
                    'label' => $describer->label($item),
                    'adapt' => $describer->value($item, $a),
                    'canvas' => $describer->value($item, $c),
                    //if they choose "Make ADAPT match Canvas"
                    'canvas_note' => $item === 'points' ? CanvasPointsPull::refusalReason($assignment, $c) : null];
            }
            $wanted = $this->_canvasName($context, $assignment);
            if ((string)($canvas_assignment['name'] ?? '') !== $wanted) {
                //"Make ADAPT match Canvas" renames the assignment in ADAPT (Canvas then gets "(ADAPT)" added back), except a
                //Beta assignment's, which comes from its Alpha assignment
                $differences[] = ['item' => 'name', 'label' => 'Name in Canvas', 'adapt' => $wanted,
                    'canvas' => (string)($canvas_assignment['name'] ?? ''),
                    'canvas_note' => $assignment->isBetaAssignment()
                        ? "Not copied: it's a Beta assignment, so its name comes from the Alpha assignment." : null];
            }
            if ($differences) {
                $preview[] = ['id' => $assignment->id, 'name' => $assignment->name, 'differences' => $differences];
            }
        }
        return ['type' => 'success', 'assignments' => $preview, 'already_synced' => $already_synced];
    }

    /** @var string|null set by _syncName when it renamed the Canvas assignment */
    private $_namePushed = null;

    /**
     * The name as ADAPT gives it in Canvas.
     *
     * @param CanvasCourseContext $context
     * @param Assignment $assignment
     * @return string
     */
    private function _canvasName(CanvasCourseContext $context, Assignment $assignment): string
    {
        return $context->api->addADAPT((string)$assignment->name);
    }

    const NAME_TO_CANVAS = 'to_canvas';
    const NAME_WAITS = 'waits';
    const NAME_REFUSED = 'refused';
    const NAME_TO_ADAPT = 'to_adapt';
    const NAME_NONE = 'none';

    /**
     * What the sync does with the assignment's name, three-way like the rest: against the names both sides last
     * agreed on.  Renamed in ADAPT: sent to Canvas.  Renamed in Canvas: waits for the instructor's OK (refused for a
     * Beta assignment, whose name comes from its Alpha assignment).  Renamed on both sides: whichever changed last.
     *
     * @param string $canvas_name what Canvas has
     * @param string $wanted ADAPT's name as it is in Canvas ("Name (ADAPT)")
     * @param string $adapt_name ADAPT's name
     * @param string|null $last_adapt_name ADAPT's name as of the last sync (null: names never synced)
     * @param string|null $last_canvas_name Canvas's name as of the last sync (null: synced before Canvas's was kept)
     * @param string|null $first_winner for names never synced: the instructor's first-sync choice
     * @param string $tie_breaker for both renamed: which side changed last
     * @param bool $is_beta
     * @return string NAME_*
     */
    public static function nameOutcome(string $canvas_name, string $wanted, string $adapt_name, ?string $last_adapt_name,
                                       ?string $last_canvas_name, ?string $first_winner, string $tie_breaker, bool $is_beta): string
    {
        if ($canvas_name === $wanted) {
            return self::NAME_NONE;
        }
        if ($last_adapt_name === null) {
            if ($first_winner === CanvasSyncState::CANVAS_WINS) {
                return $is_beta ? self::NAME_REFUSED : self::NAME_TO_ADAPT;
            }
            return self::NAME_TO_CANVAS;
        }
        //synced before Canvas's name was kept: it's taken to have been ADAPT's then
        $last_canvas_name = $last_canvas_name ?? CanvasAPI::nameInCanvas($last_adapt_name);
        $adapt_changed = $last_adapt_name !== $adapt_name;
        $canvas_changed = $last_canvas_name !== $canvas_name;
        if (!$canvas_changed) {
            return $adapt_changed ? self::NAME_TO_CANVAS : self::NAME_NONE;
        }
        if ($adapt_changed && $tie_breaker !== CanvasSyncState::CANVAS_WINS) {
            return self::NAME_TO_CANVAS;
        }
        return $is_beta ? self::NAME_REFUSED : self::NAME_WAITS;
    }

    /**
     * @param CanvasCourseContext $context
     * @param Assignment $assignment
     * @param array $canvas_assignment
     * @param object|null $sync_state the row before this sync
     * @param string|null $first_winner for a first sync
     * @param string $tie_breaker
     * @param bool $accepted the instructor accepted Canvas's name
     * @return string|null why Canvas refused the new name; null if fine
     * @throws Exception
     */
    private function _syncName(CanvasCourseContext $context, Assignment $assignment, array $canvas_assignment, $sync_state,
                               ?string $first_winner, string $tie_breaker, bool $accepted): ?string
    {
        $this->_namePushed = null;
        $canvas_name = (string)($canvas_assignment['name'] ?? '');
        $wanted = $this->_canvasName($context, $assignment);
        $is_beta = $assignment->isBetaAssignment();
        $waiting = DB::table('canvas_sync_pending')->where('assignment_id', $assignment->id)->where('item', 'name')->first();
        $outcome = $accepted && $waiting && !$is_beta
            ? self::NAME_TO_ADAPT
            : self::nameOutcome($canvas_name, $wanted, (string)$assignment->name, $sync_state->adapt_name ?? null,
                $sync_state->canvas_name ?? null, $first_winner, $tie_breaker, $is_beta);

        if ($outcome === self::NAME_WAITS) {
            //held: both sides keep their names, and the last agreed ones stay as they were
            if (!$waiting) {
                DB::table('canvas_sync_pending')->insert(['course_id' => $assignment->course_id,
                    'assignment_id' => $assignment->id,
                    'item' => 'name',
                    'adapt_value' => json_encode($wanted),
                    'canvas_value' => json_encode($canvas_name),
                    'created_at' => now(),
                    'updated_at' => now()]);
            } else if (CanvasSyncState::decodeValue($waiting->canvas_value) !== $canvas_name
                || CanvasSyncState::decodeValue($waiting->adapt_value) !== $wanted) {
                DB::table('canvas_sync_pending')->where('id', $waiting->id)->update([
                    'adapt_value' => json_encode($wanted),
                    'canvas_value' => json_encode($canvas_name),
                    'emailed_at' => CanvasSyncState::decodeValue($waiting->canvas_value) !== $canvas_name ? null : $waiting->emailed_at,
                    'updated_at' => now()]);
            }
            return null;
        }
        if ($outcome === self::NAME_TO_ADAPT) {
            $new_name = trim(str_replace(' (ADAPT)', '', $canvas_name));
            if ($new_name !== '' && $new_name !== $assignment->name) {
                $this->_renameInAdapt($assignment, $new_name);
                $this->_logChange($assignment, 'name', 'to_adapt', $wanted, $canvas_name,
                    $accepted ? 'You accepted this change from Canvas.' : 'First sync: ADAPT was made to match Canvas, as you chose.');
            }
            $wanted = $this->_canvasName($context, $assignment->fresh());
        }
        if ($outcome === self::NAME_REFUSED) {
            //logged once: a second sync that finds the same rename (e.g. before Canvas shows the name set back) adds nothing
            $last = DB::table('canvas_sync_changes')
                ->where('assignment_id', $assignment->id)
                ->where('item', 'name')
                ->orderByDesc('id')
                ->first();
            if (!$last || $last->direction !== 'refused'
                || CanvasSyncState::decodeValue($last->from_value) !== $canvas_name
                || CanvasSyncState::decodeValue($last->to_value) !== $wanted) {
                $this->_logChange($assignment, 'name', 'refused', $canvas_name, $wanted,
                    "This is a Beta assignment, so its name comes from the Alpha assignment and can't be changed from Canvas.");
            }
        }
        if ($outcome !== self::NAME_NONE && $canvas_name !== $wanted) {
            //renamed in ADAPT, Canvas's accepted (sent back with "(ADAPT)"), or Canvas's refused (set back)
            $result = $context->api->updateAssignmentFields($context->lmsCourseId(), $assignment->lms_assignment_id, ['name' => $wanted]);
            if ($result['type'] !== 'success') {
                //tried again at the next sync
                return "Canvas wouldn't take the new name. " . CanvasCourseContext::readableCanvasError($result['message']);
            }
            if ($outcome === self::NAME_TO_CANVAS) {
                $this->_logChange($assignment, 'name', 'to_canvas', $canvas_name, $wanted);
            }
            $this->_namePushed = $wanted;
            $canvas_name = $wanted;
        }
        if ($waiting) {
            if ($outcome === self::NAME_TO_CANVAS) {
                $this->_logChange($assignment, 'name', 'dropped', CanvasSyncState::decodeValue($waiting->canvas_value), $wanted,
                    'Changed in ADAPT before you decided, so ADAPT\'s change was kept and sent to Canvas.');
            }
            DB::table('canvas_sync_pending')->where('id', $waiting->id)->delete();
        }
        DB::table('canvas_assignment_sync_states')
            ->where('assignment_id', $assignment->id)
            ->update(['adapt_name' => (string)$assignment->fresh()->name, 'canvas_name' => $canvas_name]);
        return null;
    }

    /**
     * Renames an assignment in ADAPT, as editing it would: an Alpha assignment's Beta assignments are renamed too
     * (and their courses synced, so their Canvas assignments follow).
     *
     * @param Assignment $assignment
     * @param string $name
     * @return void
     */
    private function _renameInAdapt(Assignment $assignment, string $name): void
    {
        $name = CanvasCourseContext::plainName($name);
        if ($name === '') {
            return;
        }
        $ids = [$assignment->id];
        if ($assignment->course && $assignment->course->alpha) {
            $ids = array_merge($ids, DB::table('beta_assignments')->where('alpha_assignment_id', $assignment->id)->pluck('id')->toArray());
        }
        DB::table('assignments')->whereIn('id', $ids)->update(['name' => $name, 'updated_at' => now()]);
        self::syncBetaCourses($assignment);
    }

    /**
     * After an Alpha assignment changed: sync its Beta assignments' courses now, rather than at their next scheduled
     * sync (only those with the sync on).
     *
     * @param Assignment $assignment
     * @return void
     */
    public static function syncBetaCourses(Assignment $assignment): void
    {
        if (!$assignment->course || !$assignment->course->alpha) {
            return;
        }
        $by_course = DB::table('beta_assignments')
            ->join('assignments', 'beta_assignments.id', '=', 'assignments.id')
            ->where('beta_assignments.alpha_assignment_id', $assignment->id)
            ->whereNotNull('assignments.lms_assignment_id')
            ->get(['assignments.id', 'assignments.course_id'])
            ->groupBy('course_id');
        foreach ($by_course as $course_id => $rows) {
            ProcessCanvasAssignmentSync::dispatchIfSyncable((int)$course_id, $rows->pluck('id')->map('intval')->toArray());
        }
    }

    /**
     * @param Course $course
     * @return array the course's Canvas assignment ids that ADAPT created (canvas_created_by_adapt)
     */
    public static function createdByAdapt(Course $course): array
    {
        return DB::table('canvas_created_by_adapt')
            ->where('lms_course_id', (string)$course->lms_course_id)
            ->pluck('lms_assignment_id')
            ->map('strval')
            ->toArray();
    }

    /**
     * For an assignment synced before: what differs between ADAPT and Canvas now, and what the next sync does about
     * it (the same three-way decision as syncAssignment, without changing anything).
     *
     * @param CanvasCourseContext $context
     * @param Assignment $assignment
     * @param array $canvas_assignment
     * @param array $group_members
     * @param array $last_agreed
     * @param CanvasSyncDescriber $describer
     * @return array [['item', 'label', 'adapt', 'canvas', 'outcome' => to_canvas|to_adapt|waits|refused, 'note'?], ...]
     * @throws Exception
     */
    private function _whatTheNextSyncDoes(CanvasCourseContext $context, Assignment $assignment, array $canvas_assignment,
                                          array $group_members, array $last_agreed, CanvasSyncDescriber $describer): array
    {
        $states = $this->states($context, $assignment, $canvas_assignment, $group_members);
        $adapt = $states['adapt']['state'];
        $canvas = $states['canvas']['state'];
        $merge = CanvasSyncState::merge($adapt, $canvas, $last_agreed,
            $this->_tieBreaker($assignment, $states['timings'], $canvas_assignment));
        $differences = [];
        foreach (array_unique(array_merge(array_keys($adapt), array_keys($canvas))) as $item) {
            $a = $adapt[$item] ?? null;
            $c = $canvas[$item] ?? null;
            if ($a === $c) {
                continue;
            }
            $note = null;
            if (($merge['winners'][$item] ?? null) !== CanvasSyncState::CANVAS_WINS) {
                $outcome = 'to_canvas';
            } else if ($item === 'published') {
                $outcome = 'to_adapt';
            } else if ($item === 'points' && ($note = CanvasPointsPull::refusalReason($assignment, $c))) {
                $outcome = 'refused';
            } else {
                $outcome = 'waits';
            }
            $differences[] = ['item' => $item,
                'label' => $describer->label($item),
                'adapt' => $describer->value($item, $a),
                'canvas' => $describer->value($item, $c),
                'outcome' => $outcome,
                'note' => $note];
        }
        return $differences;
    }

    /**
     * The instructor's choice for the first sync of every linked assignment that hasn't been synced yet.
     *
     * @param Course $course
     * @param string $first_winner CanvasSyncState::ADAPT_WINS|CANVAS_WINS
     * @return void
     */
    public static function setFirstWinner(Course $course, string $first_winner): void
    {
        $assignments = DB::table('assignments')
            ->where('course_id', $course->id)
            ->whereNotNull('lms_assignment_id')
            ->get(['id', 'lms_assignment_id']);
        $created_by_adapt = self::createdByAdapt($course);
        foreach ($assignments as $assignment) {
            $existing = DB::table('canvas_assignment_sync_states')->where('assignment_id', $assignment->id)->first();
            //synced before, or created by ADAPT (always made to match ADAPT): not part of the choice
            if (($existing && $existing->state) || in_array((string)$assignment->lms_assignment_id, $created_by_adapt, true)) {
                continue;
            }
            DB::table('canvas_assignment_sync_states')->updateOrInsert(
                ['assignment_id' => $assignment->id],
                ['lms_assignment_id' => (string)$assignment->lms_assignment_id,
                    'first_winner' => $first_winner,
                    'updated_at' => now(),
                    'created_at' => $existing->created_at ?? now()]);
        }
    }

    /**
     * The instructor keeps ADAPT's value for changes made in Canvas: Canvas is set back on the next sync.
     *
     * @param Assignment $assignment
     * @param array $items
     * @return void
     */
    public static function keepAdapt(Assignment $assignment, array $items): void
    {
        $sync_state = DB::table('canvas_assignment_sync_states')->where('assignment_id', $assignment->id)->first();
        $agreed = ($sync_state ? CanvasSyncState::decodeState($sync_state->state) : null) ?? [];
        $pending = DB::table('canvas_sync_pending')
            ->where('assignment_id', $assignment->id)
            ->whereIn('item', $items)
            ->get();
        foreach ($pending as $change) {
            //recording Canvas's value as agreed makes ADAPT's the side that changed, so ADAPT's is sent to Canvas
            $canvas_value = CanvasSyncState::decodeValue($change->canvas_value);
            if ($change->item === 'name') {
                //(an empty last ADAPT name: ADAPT's is always the side that changed)
                if ($sync_state) {
                    DB::table('canvas_assignment_sync_states')->where('id', $sync_state->id)
                        ->update(['adapt_name' => '', 'canvas_name' => (string)$canvas_value]);
                }
                self::logChange($assignment, 'name', 'kept_adapt', $canvas_value, CanvasSyncState::decodeValue($change->adapt_value),
                    "You kept ADAPT's; Canvas is set back to match ADAPT.");
                continue;
            }
            if ($canvas_value === null && $change->item !== 'base') {
                unset($agreed[$change->item]);
            } else {
                $agreed[$change->item] = $canvas_value;
            }
            self::logChange($assignment, $change->item, 'kept_adapt', $canvas_value, CanvasSyncState::decodeValue($change->adapt_value),
                "You kept ADAPT's; Canvas is set back to match ADAPT.");
        }
        if ($sync_state) {
            DB::table('canvas_assignment_sync_states')
                ->where('id', $sync_state->id)
                ->update(['state' => json_encode(CanvasSyncState::sortState($agreed)), 'updated_at' => now()]);
        }
        DB::table('canvas_sync_pending')
            ->where('assignment_id', $assignment->id)
            ->whereIn('item', $items)
            ->delete();
    }

    /**
     * @param Assignment $assignment
     * @param string $item
     * @param string $direction to_canvas|to_adapt|kept_adapt|dropped
     * @param mixed $from_value
     * @param mixed $to_value
     * @param string|null $note
     * @return void
     */
    public static function logChange(Assignment $assignment, string $item, string $direction, $from_value, $to_value, ?string $note = null): void
    {
        DB::table('canvas_sync_changes')->insert([
            'course_id' => $assignment->course_id,
            'assignment_id' => $assignment->id,
            'item' => $item,
            'direction' => $direction,
            'from_value' => json_encode($from_value),
            'to_value' => json_encode($to_value),
            'note' => $note,
            'created_at' => now(),
            'updated_at' => now()]);
    }

    /**
     * @param Assignment $assignment
     * @param string $item
     * @param string $direction
     * @param $from_value
     * @param $to_value
     * @param string|null $note
     * @return void
     */
    private function _logChange(Assignment $assignment, string $item, string $direction, $from_value, $to_value, ?string $note = null): void
    {
        self::logChange($assignment, $item, $direction, $from_value, $to_value, $note);
    }

    /**
     * Keeps canvas_sync_pending in step: held changes are added (or updated, and emailed about again, if Canvas
     * changed them again); pending changes that no longer apply are removed, noting the ones ADAPT overrode.
     *
     * @param Assignment $assignment
     * @param array $adapt_state
     * @param array $canvas_state
     * @param array $held_keys
     * @param array $pushed_keys
     * @return void
     */
    private function _updatePending(Assignment $assignment, array $adapt_state, array $canvas_state, array $held_keys, array $pushed_keys): void
    {
        $existing = DB::table('canvas_sync_pending')
            ->where('assignment_id', $assignment->id)
            ->get()
            ->keyBy('item');
        foreach ($held_keys as $item) {
            $adapt_value = json_encode($adapt_state[$item] ?? null);
            $canvas_value = json_encode($canvas_state[$item] ?? null);
            $row = $existing[$item] ?? null;
            if (!$row) {
                DB::table('canvas_sync_pending')->insert([
                    'course_id' => $assignment->course_id,
                    'assignment_id' => $assignment->id,
                    'item' => $item,
                    'adapt_value' => $adapt_value,
                    'canvas_value' => $canvas_value,
                    'created_at' => now(),
                    'updated_at' => now()]);
            } else if (CanvasSyncState::decodeValue($row->canvas_value) !== ($canvas_state[$item] ?? null)
                || CanvasSyncState::decodeValue($row->adapt_value) !== ($adapt_state[$item] ?? null)) {
                $canvas_changed_again = CanvasSyncState::decodeValue($row->canvas_value) !== ($canvas_state[$item] ?? null);
                DB::table('canvas_sync_pending')->where('id', $row->id)->update([
                    'adapt_value' => $adapt_value,
                    'canvas_value' => $canvas_value,
                    'emailed_at' => $canvas_changed_again ? null : $row->emailed_at,
                    'updated_at' => now()]);
            }
        }
        foreach ($existing as $item => $row) {
            //(the name is waited on by _syncName)
            if ($item === 'name' || in_array($item, $held_keys, true)) {
                continue;
            }
            if (in_array($item, $pushed_keys, true)) {
                $this->_logChange($assignment, $item, 'dropped', CanvasSyncState::decodeValue($row->canvas_value), $adapt_state[$item] ?? null,
                    'Changed in ADAPT before you decided, so ADAPT\'s change was kept and sent to Canvas.');
            }
            DB::table('canvas_sync_pending')->where('id', $row->id)->delete();
        }
    }

    /**
     * One row per assigned group, with that group's timing.
     *
     * @param Assignment $assignment
     * @return array
     */
    public function adaptTimings(Assignment $assignment): array
    {
        return DB::table('assign_to_timings')
            ->join('assign_to_groups', 'assign_to_timings.id', '=', 'assign_to_groups.assign_to_timing_id')
            ->where('assign_to_timings.assignment_id', $assignment->id)
            ->select('assign_to_timings.id AS assign_to_timing_id',
                'assign_to_groups.group',
                'assign_to_groups.group_id',
                'assign_to_timings.available_from',
                'assign_to_timings.due',
                'assign_to_timings.final_submission_deadline',
                'assign_to_timings.time_limit',
                'assign_to_timings.updated_at')
            ->orderBy('assign_to_timings.id')
            ->get()
            ->map(function ($row) {
                return (array)$row;
            })
            ->toArray();
    }

    /**
     * @param CanvasCourseContext $context
     * @param $assignments
     * @return array
     * @throws Exception
     */
    private function _canvasAssignments(CanvasCourseContext $context, $assignments): array
    {
        $by_id = [];
        if ($assignments->count() <= 3) {
            foreach ($assignments as $assignment) {
                $result = $context->api->getAssignmentWithOverrides($context->lmsCourseId(), $assignment->lms_assignment_id);
                if ($result['type'] === 'success') {
                    $by_id[(string)$result['message']['id']] = $result['message'];
                } else if ($result['status'] !== 404) {
                    return ['type' => 'error', 'message' => $result['message']];
                }
            }
        } else {
            $result = $context->api->getAssignmentsWithOverrides($context->lmsCourseId());
            if ($result['type'] === 'error') {
                return ['type' => 'error', 'message' => $result['message']];
            }
            foreach ($result['message'] as $canvas_assignment) {
                $by_id[(string)$canvas_assignment['id']] = $canvas_assignment;
            }
        }
        foreach ($by_id as $canvas_assignment) {
            //include[]=overrides was dropped by Canvas (the key doesn't allow include parameters)
            if (!array_key_exists('overrides', $canvas_assignment)) {
                CanvasCourseContext::noteIncludes($context->course, true);
                return ['type' => 'error', 'message' => CanvasCourseContext::INCLUDES_BLOCKED_MESSAGE];
            }
        }
        if ($by_id) {
            CanvasCourseContext::noteIncludes($context->course, false);
        }
        return ['type' => 'success', 'assignments' => $by_id];
    }

    /**
     * When both sides changed the same thing, the side changed most recently wins.  (The first sync goes the way
     * the instructor chose: syncAssignment.)
     *
     * @param Assignment $assignment
     * @param array $timings
     * @param array $canvas_assignment
     * @return string
     */
    private function _tieBreaker(Assignment $assignment, array $timings, array $canvas_assignment): string
    {
        if (empty($canvas_assignment['updated_at'])) {
            return CanvasSyncState::ADAPT_WINS;
        }
        $adapt_updated_at = Carbon::parse($assignment->updated_at, 'UTC');
        foreach ($timings as $timing) {
            if ($timing['updated_at'] && Carbon::parse($timing['updated_at'], 'UTC')->gt($adapt_updated_at)) {
                $adapt_updated_at = Carbon::parse($timing['updated_at'], 'UTC');
            }
        }
        return Carbon::parse($canvas_assignment['updated_at'])->gt($adapt_updated_at)
            ? CanvasSyncState::CANVAS_WINS
            : CanvasSyncState::ADAPT_WINS;
    }

    /**
     * @param Assignment $assignment
     * @return float|null
     */
    private function _totalPoints(Assignment $assignment): ?float
    {
        if ($assignment->formative) {
            return null;
        }
        $total_points = (new Assignment())->getTotalPointsByAssignmentId([$assignment], [$assignment->id]);
        if (isset($total_points[$assignment->id])) {
            return (float)$total_points[$assignment->id];
        }
        //no questions yet: a question-weight assignment already has its total; otherwise it's worth 0 so far (not
        //"unknown", which would leave Canvas's points alone, e.g. the 100 a new Canvas assignment gets)
        return $assignment->points_per_question === 'question weight' && $assignment->total_points !== null
            ? (float)$assignment->total_points
            : 0.0;
    }

    /*
    |--------------------------------------------------------------------------
    | ADAPT -> Canvas
    |--------------------------------------------------------------------------
    */

    /**
     * @param CanvasCourseContext $context
     * @param Assignment $assignment
     * @param array $canvas_assignment
     * @param array $canvas ['state' => ..., 'group_derived' => ...]
     * @param array $merged
     * @param array $push_keys
     * @return array ['failed' => [key => message], 'warnings' => [...]]
     * @throws Exception
     */
    private function _push(CanvasCourseContext $context,
                           Assignment          $assignment,
                           array               $canvas_assignment,
                           array               $canvas,
                           array               $merged,
                           array               $push_keys): array
    {
        $failed = [];
        $warnings = [];
        $course_id = $context->lmsCourseId();
        $lms_assignment_id = (string)$assignment->lms_assignment_id;

        //published on its own: Canvas refuses to unpublish an assignment with submissions, and that shouldn't
        //stop the dates from being updated
        if (in_array('published', $push_keys)) {
            $result = $context->api->updateAssignmentFields($course_id, $lms_assignment_id, ['published' => (bool)$merged['published']]);
            if ($result['type'] === 'error') {
                if ($merged['published']) {
                    $failed['published'] = "Canvas wouldn't publish the assignment. " . CanvasCourseContext::readableCanvasError($result['message']);
                } else if (stripos($result['message'], "unpublish") !== false) {
                    $failed['published'] = "Hidden in ADAPT, but still published in Canvas: students have already submitted to it there, "
                        . "and Canvas doesn't allow unpublishing after that, so they can still see it listed in Canvas. To "
                        . "clear this, show it again in ADAPT.";
                } else {
                    $failed['published'] = "Canvas wouldn't unpublish the assignment. " . CanvasCourseContext::readableCanvasError($result['message']);
                }
            }
        }

        $fields = [];
        //Canvas's "Available until" (lock_at) isn't synced, but Canvas refuses dates past it ("Due at must be
        //between availability dates"): when ADAPT's new dates would be, it's cleared, since ADAPT decides when
        //students can submit
        $base_lock_at = $canvas_assignment['lock_at'] ?? null;
        if (in_array('base', $push_keys)) {
            if ($merged['base'] === null) {
                $fields['only_visible_to_overrides'] = true;
            } else {
                $fields['only_visible_to_overrides'] = false;
                $fields['unlock_at'] = CanvasSyncState::toIso($merged['base']['unlock_at']);
                $fields['due_at'] = CanvasSyncState::toIso($merged['base']['due_at']);
                if (self::_lockAtConflicts($base_lock_at, $merged['base'])) {
                    $fields['lock_at'] = null;
                }
            }
        }
        if (in_array('points', $push_keys) && isset($merged['points'])) {
            $fields['points_possible'] = $merged['points'];
        }
        if ($fields) {
            $result = $context->api->updateAssignmentFields($course_id, $lms_assignment_id, $fields);
            if ($result['type'] === 'error') {
                foreach (['base', 'points'] as $key) {
                    if (in_array($key, $push_keys)) {
                        $failed[$key] = "Canvas wouldn't update the assignment: {$result['message']}";
                    }
                }
            } else {
                if (array_key_exists('lock_at', $fields)) {
                    self::logChange($assignment, 'lock_at', 'to_canvas', CanvasSyncState::normalizeDate($base_lock_at), null,
                        "Cleared in Canvas: it was before ADAPT's new dates, and Canvas doesn't allow that. ADAPT decides when students can submit.");
                    $base_lock_at = null;
                }
                if (isset($fields['points_possible'])) {
                    $this->_rePassBackGrades($assignment);
                }
            }
        }

        $overrides = $canvas_assignment['overrides'] ?? [];
        foreach ($push_keys as $key) {
            if (strpos($key, 'section:') !== 0) {
                continue;
            }
            $canvas_section_id = substr($key, strlen('section:'));
            $existing = null;
            foreach ($overrides as $override) {
                if (isset($override['course_section_id']) && (string)$override['course_section_id'] === $canvas_section_id) {
                    $existing = $override;
                }
            }
            $dates = $merged[$key] ?? null;
            if ($dates === null) {
                $result = $existing
                    ? $context->api->deleteOverride($course_id, $lms_assignment_id, $existing['id'])
                    : ['type' => 'success'];
            } else {
                $override_fields = ['unlock_at' => CanvasSyncState::toIso($dates['unlock_at']),
                    'due_at' => CanvasSyncState::toIso($dates['due_at'])];
                //the section's own "Available until", or the assignment's when the section doesn't set one
                $section_lock_at = $existing && !empty($existing['lock_at_overridden'])
                    ? ($existing['lock_at'] ?? null)
                    : $base_lock_at;
                if (self::_lockAtConflicts($section_lock_at, $dates)) {
                    $override_fields['lock_at'] = null;
                }
                $result = $existing
                    ? $context->api->updateOverride($course_id, $lms_assignment_id, $existing['id'], $override_fields)
                    : $context->api->createOverride($course_id, $lms_assignment_id, ['course_section_id' => $canvas_section_id] + $override_fields);
            }
            if ($result['type'] === 'error') {
                $failed[$key] = "Canvas wouldn't update the section dates: {$result['message']}";
            }
        }

        $student_keys = array_values(array_filter($push_keys, function ($key) {
            return strpos($key, 'student:') === 0;
        }));
        if ($student_keys) {
            $student_push = $this->_pushStudentOverrides($context, $lms_assignment_id, $overrides, $canvas, $merged, $base_lock_at);
            if ($student_push['error']) {
                foreach ($student_keys as $key) {
                    $failed[$key] = "Canvas wouldn't update the student dates: {$student_push['error']}";
                }
            }
            $warnings = array_merge($warnings, $student_push['warnings']);
        }
        return ['failed' => $failed, 'warnings' => $warnings];
    }

    /**
     * Whether a Canvas "Available until" (lock_at) comes before the dates ADAPT is sending, which Canvas refuses.
     *
     * @param string|null $lock_at Canvas's, ISO 8601
     * @param array|null $dates ['unlock_at', 'due_at'] in 'Y-m-d H:i' UTC
     * @return bool
     */
    private static function _lockAtConflicts(?string $lock_at, ?array $dates): bool
    {
        $lock_at = CanvasSyncState::normalizeDate($lock_at);
        if (!$lock_at || !$dates) {
            return false;
        }
        foreach (['due_at', 'unlock_at'] as $key) {
            if (!empty($dates[$key]) && strcmp($lock_at, $dates[$key]) < 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Makes Canvas's per-student overrides match $merged for the students both sides know.  Students Canvas has
     * that ADAPT doesn't know are left in their overrides.
     *
     * @param CanvasCourseContext $context
     * @param string $lms_assignment_id
     * @param array $overrides
     * @param array $canvas
     * @param array $merged
     * @param string|null $base_lock_at the Canvas assignment's "Available until" (after any clearing)
     * @return array ['error' => string|null, 'warnings' => [...]]
     * @throws Exception
     */
    private function _pushStudentOverrides(CanvasCourseContext $context,
                                           string              $lms_assignment_id,
                                           array               $overrides,
                                           array               $canvas,
                                           array               $merged,
                                           ?string             $base_lock_at = null): array
    {
        $course_id = $context->lmsCourseId();
        $managed = array_map('strval', array_values($context->canvasUserByUserId()));
        $desired = [];
        foreach ($merged as $key => $dates) {
            if (strpos($key, 'student:') === 0) {
                $desired[substr($key, strlen('student:'))] = $dates;
            }
        }
        $warnings = [];
        $satisfied = [];
        //students whose dates come from a Canvas group override, and still match it, need nothing of their own
        foreach ($canvas['group_derived'] as $key) {
            $student_id = substr($key, strlen('student:'));
            if (!isset($desired[$student_id])) {
                $warnings[] = self::groupDatesMessage((string)$student_id);
                $satisfied[] = $student_id;
            } else if ($desired[$student_id] === $canvas['state'][$key]) {
                $satisfied[] = $student_id;
            }
        }

        foreach ($overrides as $override) {
            if (!isset($override['student_ids'])) {
                continue;
            }
            $override_dates = CanvasSyncState::dates($override['unlock_at'] ?? null, $override['due_at'] ?? null);
            $student_ids = array_map('strval', $override['student_ids']);
            $keep = [];
            foreach ($student_ids as $student_id) {
                if (!in_array($student_id, $managed, true)) {
                    $keep[] = $student_id;
                } else if (isset($desired[$student_id]) && $desired[$student_id] === $override_dates && !in_array($student_id, $satisfied, true)) {
                    $keep[] = $student_id;
                    $satisfied[] = $student_id;
                }
            }
            if (count($keep) === count($student_ids)) {
                continue;
            }
            $result = $keep
                ? $context->api->updateOverride($course_id, $lms_assignment_id, $override['id'], ['student_ids' => $keep])
                : $context->api->deleteOverride($course_id, $lms_assignment_id, $override['id']);
            if ($result['type'] === 'error') {
                return ['error' => $result['message'], 'warnings' => $warnings];
            }
        }

        $to_create = [];
        foreach ($desired as $student_id => $dates) {
            if (!in_array((string)$student_id, $satisfied, true)) {
                $to_create["student:$student_id"] = $dates;
            }
        }
        foreach (CanvasSyncState::studentOverrideGroups($to_create) as $group) {
            $number = count($group['student_ids']);
            $override_fields = [
                'student_ids' => $group['student_ids'],
                'title' => $number === 1 ? '1 student' : "$number students",
                'unlock_at' => CanvasSyncState::toIso($group['dates']['unlock_at']),
                'due_at' => CanvasSyncState::toIso($group['dates']['due_at'])];
            if (self::_lockAtConflicts($base_lock_at, $group['dates'])) {
                $override_fields['lock_at'] = null;
            }
            $result = $context->api->createOverride($course_id, $lms_assignment_id, $override_fields);
            if ($result['type'] === 'error') {
                return ['error' => $result['message'], 'warnings' => $warnings];
            }
        }
        return ['error' => null, 'warnings' => $warnings];
    }

    /**
     * The roster (section membership, removals, students added before they open ADAPT) is most of a full sync's Canvas
     * calls and rarely changes, so the hourly pass takes it every few hours; "Sync now" and a page visit sooner.
     *
     * @param Course $course
     * @param int $every_minutes
     * @return bool
     */
    public static function rosterDue(Course $course, int $every_minutes): bool
    {
        if ($every_minutes <= 0) {
            return true;
        }
        $last = Cache::get(self::rosterCacheKey($course));
        return !$last || $last < now()->subMinutes($every_minutes)->timestamp;
    }

    public static function rosterCacheKey(Course $course): string
    {
        return "canvas-roster-synced-$course->id";
    }

    /**
     * Canvas keeps each score as a share of the points possible at the time, so after the points change the
     * scores are sent again (as CanvasAPI::updateCanvasAssignments does for the 'points' update).
     *
     * @param Assignment $assignment
     * @return void
     */
    private function _rePassBackGrades(Assignment $assignment): void
    {
        if (!in_array(app()->environment(), ['dev', 'production']) || $assignment->lms_grade_passback !== 'automatic') {
            return;
        }
        $ltiGradePassback = new LtiGradePassback();
        $lti_grade_passbacks = DB::table('lti_grade_passbacks')->where('assignment_id', $assignment->id)->get();
        //the scores were just scaled with the points: send each student's score as it is now, not the one last sent
        $scores = DB::table('scores')
            ->where('assignment_id', $assignment->id)
            ->pluck('score', 'user_id');
        foreach ($lti_grade_passbacks as $lti_grade_passback) {
            $lti_launch = LtiGradePassback::launchFor($lti_grade_passback);
            if ($lti_launch) {
                $score = $scores[$lti_grade_passback->user_id] ?? $lti_grade_passback->score;
                $ltiGradePassback->passBackByUserIdAndAssignmentId($score, $lti_launch);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Canvas -> ADAPT
    |--------------------------------------------------------------------------
    */

    /**
     * @param CanvasCourseContext $context
     * @param Assignment $assignment
     * @param array $timings ADAPT's current timings (adaptTimings)
     * @param array $merged
     * @param array $pull_keys
     * @return array [key => message] for what couldn't be saved
     * @throws Exception
     */
    private function _pull(CanvasCourseContext $context,
                           Assignment          $assignment,
                           array               $timings,
                           array               $merged,
                           array               $pull_keys): array
    {
        $failed = [];
        if (in_array('published', $pull_keys)) {
            $assignment->shown = (int)$merged['published'];
            $assignment->save();
        }
        if (in_array('points', $pull_keys) && isset($merged['points'])) {
            $reason = CanvasPointsPull::refusalReason($assignment, (float)$merged['points']);
            if ($reason) {
                $failed['points'] = $reason;
            } else {
                DB::beginTransaction();
                try {
                    CanvasPointsPull::apply($assignment, (float)$merged['points']);
                    DB::commit();
                    $assignment->refresh();
                    $this->_rePassBackGrades($assignment);
                } catch (Throwable $e) {
                    DB::rollBack();
                    $this->_report($e);
                    $failed['points'] = "ADAPT couldn't save the points from Canvas: {$e->getMessage()}";
                }
            }
        }
        $date_keys = array_values(array_diff($pull_keys, ['published', 'points']));
        if (!$date_keys) {
            return $failed;
        }
        //(a Beta assignment's dates are its own course's: Beta instructors set them, as in ADAPT)
        $assign_tos = $this->assignTosFromMerged($assignment,
            $timings,
            $merged,
            $context->canvasSectionBySectionId(),
            $context->canvasUserByUserId());
        if ($assign_tos['error']) {
            foreach ($date_keys as $key) {
                $failed[$key] = $assign_tos['error'];
            }
            return $failed;
        }
        $latePenaltyRecalculator = new LatePenaltyRecalculator(new Submission());
        DB::beginTransaction();
        try {
            $due_dates_before = $latePenaltyRecalculator->dueDatesByUser($assignment->id);
            $utc_user = new User();
            $utc_user->time_zone = 'UTC';
            (new AssignToWriter())->addAssignTos($assignment, $assign_tos['assign_tos'], new Section(), $utc_user);
            if ($due_dates_before !== $latePenaltyRecalculator->dueDatesByUser($assignment->id)) {
                $this->_flagLatePenaltyCheck($assignment);
            }
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            $this->_report($e);
            foreach ($date_keys as $key) {
                $failed[$key] = "ADAPT couldn't save the dates from Canvas: {$e->getMessage()}";
            }
        }
        return $failed;
    }

    /**
     * Due dates copied from Canvas can change late penalties, so the instructor is asked whether to recalculate
     * them, as after saving new due dates in ADAPT, the next time they open the course's assignments
     * (CanvasSyncSettings.vue -> RecalculateLatePenaltiesModal.vue).
     *
     * @param Assignment $assignment
     * @return void
     */
    private function _flagLatePenaltyCheck(Assignment $assignment): void
    {
        if (!LatePenaltyRecalculator::$askInstructorsAfterDueDateChanges || $assignment->late_policy !== 'deduction') {
            return;
        }
        $existing = DB::table('canvas_assignment_sync_states')->where('assignment_id', $assignment->id)->first();
        DB::table('canvas_assignment_sync_states')->updateOrInsert(
            ['assignment_id' => $assignment->id],
            ['lms_assignment_id' => (string)$assignment->lms_assignment_id,
                'late_penalty_check_at' => now(),
                'updated_at' => now(),
                'created_at' => $existing->created_at ?? now()]);
    }

    /**
     * The assign-tos (in the assignment form's shape) that give ADAPT the merged dates.  Groups Canvas doesn't
     * know about (a section with no Canvas section, a student with no Canvas id) keep their timing.  Each group
     * keeps its own final submission deadline and time limit; a new group takes the course group's.
     *
     * @param Assignment $assignment
     * @param array $timings
     * @param array $merged
     * @param array $canvas_section_by_section_id
     * @param array $canvas_user_by_user_id
     * @return array ['assign_tos' => [...], 'error' => string|null]
     */
    public function assignTosFromMerged(Assignment $assignment,
                                        array      $timings,
                                        array      $merged,
                                        array      $canvas_section_by_section_id,
                                        array      $canvas_user_by_user_id): array
    {
        $section_by_canvas_section = array_flip(array_map('strval', $canvas_section_by_section_id));
        $user_by_canvas_user = array_flip(array_map('strval', $canvas_user_by_user_id));
        $existing = [];
        $course_timing = null;
        foreach ($timings as $timing) {
            $existing["{$timing['group']}:{$timing['group_id']}"] = $timing;
            if ($timing['group'] === 'course') {
                $course_timing = $timing;
            }
        }

        //start from what ADAPT has, then apply the merged dates to everything Canvas knows about
        $targets = [];
        foreach ($existing as $target => $timing) {
            $targets[$target] = ['available_from' => $timing['available_from'], 'due' => $timing['due']];
        }
        unset($targets["course:$assignment->course_id"]);
        foreach ($canvas_section_by_section_id as $section_id => $canvas_section_id) {
            unset($targets["section:$section_id"]);
        }
        foreach ($canvas_user_by_user_id as $user_id => $canvas_user_id) {
            unset($targets["user:$user_id"]);
        }
        $merged_dates = [];
        foreach ($merged as $key => $dates) {
            if ($key === 'base' && $dates !== null) {
                $merged_dates["course:$assignment->course_id"] = $dates;
            } else if (strpos($key, 'section:') === 0 && isset($section_by_canvas_section[substr($key, 8)])) {
                $merged_dates['section:' . $section_by_canvas_section[substr($key, 8)]] = $dates;
            } else if (strpos($key, 'student:') === 0 && isset($user_by_canvas_user[substr($key, 8)])) {
                $merged_dates['user:' . $user_by_canvas_user[substr($key, 8)]] = $dates;
            }
        }
        foreach ($merged_dates as $target => $dates) {
            //ADAPT needs both dates; where Canvas has none, ADAPT's own (or the course's) are kept
            $fallback = $existing[$target] ?? $course_timing;
            $available_from = $dates['unlock_at'] !== null
                ? CanvasSyncState::toMysql($dates['unlock_at'])
                : ($fallback['available_from'] ?? null);
            $due = $dates['due_at'] !== null
                ? CanvasSyncState::toMysql($dates['due_at'])
                : ($fallback['due'] ?? null);
            if ($available_from === null || $due === null) {
                continue;
            }
            $targets[$target] = ['available_from' => $available_from, 'due' => $due];
        }
        if (!$targets) {
            return ['assign_tos' => [], 'error' => "Canvas would leave this assignment assigned to no one in ADAPT, so its dates weren't copied."];
        }

        $assign_tos = [];
        foreach ($targets as $target => $dates) {
            [$group, $group_id] = explode(':', $target);
            $source = $existing[$target] ?? $course_timing;
            $final_submission_deadline = null;
            if ($assignment->late_policy !== 'not accepted') {
                $final_submission_deadline = $source['final_submission_deadline'] ?? null;
                if (!$final_submission_deadline || Carbon::parse($final_submission_deadline, 'UTC')->lt(Carbon::parse($dates['due'], 'UTC'))) {
                    $final_submission_deadline = $dates['due'];
                }
            }
            $time_limit = $source['time_limit'] ?? null;
            $signature = json_encode([$dates['available_from'], $dates['due'], $final_submission_deadline, $time_limit]);
            if (!isset($assign_tos[$signature])) {
                $final = $final_submission_deadline ? Carbon::parse($final_submission_deadline, 'UTC') : null;
                $assign_tos[$signature] = [
                    'available_from_date' => Carbon::parse($dates['available_from'], 'UTC')->format('Y-m-d'),
                    'available_from_time' => Carbon::parse($dates['available_from'], 'UTC')->format('H:i:00'),
                    'due_date' => Carbon::parse($dates['due'], 'UTC')->format('Y-m-d'),
                    'due_time' => Carbon::parse($dates['due'], 'UTC')->format('H:i:00'),
                    'final_submission_deadline_date' => $final ? $final->format('Y-m-d') : null,
                    'final_submission_deadline_time' => $final ? $final->format('H:i:00') : null,
                    'time_limit' => $time_limit,
                    'groups' => []];
            }
            $value_key = $group === 'user' ? 'user_id' : ($group === 'section' ? 'section_id' : 'course_id');
            $assign_tos[$signature]['groups'][] = ['value' => [$value_key => (int)$group_id]];
        }
        //the course group last, as the assignment form saves it, so it reads the same in ADAPT
        uasort($assign_tos, function ($a, $b) {
            $a_has_course = isset($a['groups'][0]['value']['course_id']) ? 1 : 0;
            $b_has_course = isset($b['groups'][0]['value']['course_id']) ? 1 : 0;
            return $a_has_course <=> $b_has_course;
        });
        return ['assign_tos' => array_values($assign_tos), 'error' => null];
    }

    /*
    |--------------------------------------------------------------------------
    | Status
    |--------------------------------------------------------------------------
    */

    /**
     * Why the whole course couldn't be synced (shown at the top of the instructor's status window), or null once
     * it syncs again.
     *
     * @param Course $course
     * @param string|null $message
     * @return void
     */
    private function _saveCourseError(Course $course, ?string $message): void
    {
        DB::table('courses')->where('id', $course->id)->update(['lms_sync_error' => $message ? substr($message, 0, 2000) : null]);
    }

    /**
     * @param Assignment $assignment
     * @param string $message
     * @return array
     */
    /**
     * @param Assignment $assignment
     * @return string for an assignment whose Canvas assignment no longer exists (usually deleted in Canvas)
     */
    const NOT_FOUND_IN_CANVAS = 'is linked to a Canvas assignment that no longer exists';

    /**
     * @param Course $course
     * @return int[] assignments whose last sync found their Canvas assignment gone
     */
    public static function missingInCanvasAssignmentIds(Course $course): array
    {
        return DB::table('canvas_assignment_sync_states')
            ->join('assignments', 'assignments.id', '=', 'canvas_assignment_sync_states.assignment_id')
            ->where('assignments.course_id', $course->id)
            ->whereNotNull('assignments.lms_assignment_id')
            ->whereColumn('canvas_assignment_sync_states.lms_assignment_id', 'assignments.lms_assignment_id')
            ->where('canvas_assignment_sync_states.last_error', 'like', '%' . self::NOT_FOUND_IN_CANVAS . '%')
            ->pluck('assignments.id')
            ->map('intval')
            ->toArray();
    }

    public static function notFoundInCanvasMessage(Assignment $assignment): string
    {
        return "\"$assignment->name\" " . self::NOT_FOUND_IN_CANVAS . " (it was probably deleted in "
            . "Canvas), so it isn't synced. Nothing was deleted in ADAPT. To fix it, either restore the assignment in "
            . "Canvas (go to your Canvas course's address followed by /undelete) and the sync carries on by itself, or "
            . "use the link icon on this assignment's row to link it to another Canvas assignment or create a new one.";
    }

    /**
     * Notes saved by earlier versions named people by id: shown by name.
     *
     * @param string $warning
     * @return string
     */
    public static function readableWarning(string $warning): string
    {
        if (preg_match('/^Not in Canvas, so not synced: ((section|user) \d+)$/', $warning, $match)) {
            return self::unmappedMessage($match[1]);
        }
        if (preg_match('/^Canvas user (\d+) gets their dates from a Canvas group/', $warning, $match)) {
            return self::groupDatesMessage($match[1]);
        }
        return $warning;
    }

    /**
     * @param string $canvas_user_id
     * @return string for a student whose dates come from a Canvas group override but who has none of their own in ADAPT
     */
    public static function groupDatesMessage(string $canvas_user_id): string
    {
        $user = DB::table('canvas_users')
            ->join('users', 'users.id', '=', 'canvas_users.user_id')
            ->where('canvas_users.canvas_user_id', $canvas_user_id)
            ->select('users.first_name', 'users.last_name')
            ->first();
        $name = $user ? trim("$user->first_name $user->last_name") : 'A student';
        return "$name gets their dates from a Canvas group's dates in Canvas, so ADAPT can't remove them; "
            . "change or remove the group's dates in Canvas.";
    }

    /**
     * @param string $unmapped "section <id>" or "user <id>" (CanvasSyncState::adaptState)
     * @return string why that "assign to"'s dates aren't copied to Canvas, and what to do
     */
    public static function unmappedMessage(string $unmapped): string
    {
        [$kind, $id] = array_pad(explode(' ', $unmapped, 2), 2, '');
        if ($kind === 'section') {
            $name = DB::table('sections')->where('id', (int)$id)->value('name') ?: "Section $id";
            return "\"$name\" has its own dates in ADAPT, but it isn't matched with a Canvas section, so those dates "
                . "aren't copied to Canvas. Match it with its Canvas section (Match sections) to sync them.";
        }
        if ($kind === 'user') {
            $user = DB::table('users')->where('id', (int)$id)->first();
            $name = $user ? trim("$user->first_name $user->last_name") : "A student";
            return "$name has their own dates in ADAPT, but ADAPT can't find them in the Canvas course, so those "
                . "dates aren't copied to Canvas. This usually means they're no longer in the Canvas course; if they "
                . "are, they'll be matched at the next sync.";
        }
        return "Not in Canvas, so not synced: $unmapped";
    }

    private function _saveError(Assignment $assignment, string $message): array
    {
        $existing = DB::table('canvas_assignment_sync_states')->where('assignment_id', $assignment->id)->first();
        DB::table('canvas_assignment_sync_states')->updateOrInsert(
            ['assignment_id' => $assignment->id],
            ['lms_assignment_id' => (string)$assignment->lms_assignment_id,
                'last_error' => substr($message, 0, 2000),
                //notes from an earlier sync no longer apply
                'warnings' => null,
                'last_synced_at' => now(),
                'updated_at' => now(),
                'created_at' => $existing->created_at ?? now()]);
        return ['type' => 'error', 'message' => $message];
    }

    /**
     * @param Throwable $e
     * @return void
     */
    private function _report(Throwable $e): void
    {
        try {
            $h = new Handler(app());
            $h->report($e);
        } catch (Throwable $ignored) {
        }
    }

    /**
     * The rubric on the Canvas assignment, before scores are released too (CanvasRubricSync::showRubric).  A problem
     * there doesn't stop the sync: it's shown in Status with the assignment's other notes.
     *
     * @param CanvasCourseContext $context
     * @param Assignment $assignment
     * @return void
     */
    private function _showRubric(CanvasCourseContext $context, Assignment $assignment): void
    {
        try {
            $rubric_sync = new CanvasRubricSync();
            $error = $rubric_sync->showRubric($context, $assignment);
            if (!$error && $assignment->show_scores) {
                //results not sent yet (e.g. Canvas was unreachable when scores were released): only changed ones go
                $passed_back = $rubric_sync->passBack($assignment);
                $error = $passed_back['type'] === 'error' ? $passed_back['message'] : null;
            }
        } catch (Throwable $e) {
            $this->_report($e);
            $error = CanvasCourseContext::readableCanvasError($e->getMessage());
        }
        if ($error) {
            CanvasRubricSync::noteProblem($assignment, $error);
        }
    }

    /**
     * Grades reach Canvas only once scores are released in ADAPT (LtiGradePassback::heldUntilReleased holds them
     * until then).  When "scores released" changes, this catches Canvas up: released, every held score is sent;
     * hidden again, each student's grade is removed from Canvas (kept in ADAPT, sent again on release).  Rubric
     * results already in Canvas stay: Canvas's API can't remove them.
     *
     * @param Assignment $assignment
     * @return void
     */
    private function _holdOrReleaseGrades(Assignment $assignment): void
    {
        try {
            if ($assignment->formative) {
                return;
            }
            $released = (bool)$assignment->show_scores || Assignment::scoresAlwaysReleased($assignment->assessment_type);
            $last = DB::table('canvas_assignment_sync_states')->where('assignment_id', $assignment->id)->value('grades_released');
            if ($last !== null && (bool)$last === $released) {
                return;
            }
            DB::table('canvas_assignment_sync_states')->where('assignment_id', $assignment->id)
                ->update(['grades_released' => $released ? 1 : 0]);
            $ltiGradePassback = new LtiGradePassback();
            $rows = DB::table('lti_grade_passbacks')->where('assignment_id', $assignment->id)->get();
            $changed = 0;
            foreach ($rows as $row) {
                $launch = LtiGradePassback::launchFor($row);
                if (!$launch) {
                    continue;
                }
                if ($released) {
                    //(the first time, only what was held: released scores have been going to Canvas all along)
                    if ($assignment->lms_grade_passback === 'automatic' && ($last !== null || $row->status === LtiGradePassback::HELD)) {
                        $ltiGradePassback->passBackByUserIdAndAssignmentId($row->score, $launch);
                        $changed++;
                    }
                } else if ($row->status !== LtiGradePassback::HELD || strpos((string)$row->message, "Couldn't remove") === 0) {
                    //(a score that was never sent has nothing to remove)
                    if ($ltiGradePassback->clearInLms($launch)) {
                        $changed++;
                    }
                }
            }
            if ($changed) {
                self::logChange($assignment, 'grades', 'to_canvas', null, "$changed " . ($changed === 1 ? 'student' : 'students'),
                    $released ? 'Scores released in ADAPT: grades sent to Canvas.' : 'Scores hidden in ADAPT: grades removed from Canvas until they\'re released.');
            }
            if (!$released) {
                //the rubric stays, without results (they go back when scores are released)
                (new CanvasRubricSync())->clearResults($assignment);
            }
        } catch (Throwable $e) {
            $this->_report($e);
        }
    }
}
