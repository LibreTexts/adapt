<?php

namespace App\Services\Canvas;

use App\Assignment;
use App\Course;
use App\DiscussItChain;
use App\User;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Discuss-it groups taken from a Canvas group set: the question gets one ADAPT group per Canvas group (in name
 * order) and each student goes to the group Canvas has them in.  Students Canvas hasn't put in a group are spread
 * over the groups as usual.  Changes to the Canvas groups are picked up by the sync:canvas command; a student who
 * has already commented stays where they are, since moving them would hide their comments from them.  What the
 * sync did or couldn't do is listed under the sync's Recent changes (item "groups:<question id>"), and anything
 * still kept apart from Canvas shows in Status (the binding's message).
 */
class CanvasGroupSync
{
    /**
     * ADAPT stores the group number in an unsigned tinyint.
     */
    const MAX_GROUPS = 255;

    /**
     * A question's Canvas group set is re-read at most this often when students open it (refreshOnOpen).
     */
    const REFRESH_ON_OPEN_SECONDS = 300;

    /**
     * @param Course $course
     * @return array ['type' => ..., 'group_sets' => [['id', 'name', 'groups_count'], ...]]
     * @throws Exception
     */
    public function groupSets(Course $course): array
    {
        $context = new CanvasCourseContext($course);
        $result = $context->api->getGroupCategories($context->lmsCourseId());
        if ($result['type'] === 'error') {
            return ['type' => 'error', 'message' => $result['message']];
        }
        $group_sets = [];
        foreach ($result['message'] as $group_category) {
            //Canvas lists a set without its groups: the picker shows them, so instructors recognize the set
            //(Canvas shows the set's name as a tab, and its groups under it)
            $groups = $this->_canvasGroups($context, (string)$group_category['id']);
            $names = $groups['type'] === 'success' ? array_column($groups['groups'], 'name') : null;
            $group_sets[] = ['id' => (string)$group_category['id'],
                'name' => CanvasCourseContext::plainName($group_category['name'] ?? ''),
                'groups_count' => $names !== null ? count($names) : ($group_category['groups_count'] ?? null),
                'group_names' => $names];
        }
        return ['type' => 'success', 'group_sets' => $group_sets];
    }

    /**
     * The Canvas group set this question's groups come from, if any.
     *
     * @param int $assignment_id
     * @param int $question_id
     * @return object|null
     */
    public static function binding(int $assignment_id, int $question_id)
    {
        return DB::table('canvas_group_sets')
            ->whereIn('assignment_id', DiscussItChain::linkedAssignmentIds($assignment_id, $question_id))
            ->where('question_id', $question_id)
            ->orderBy('id')
            ->first();
    }

    /**
     * Takes the question's groups from a Canvas group set (or, with null, stops doing so and leaves students
     * where they are).  Applied to every assignment the question is linked in.
     *
     * @param Assignment $assignment
     * @param int $question_id
     * @param string|null $group_category_id
     * @return array
     * @throws Exception
     */
    public function bind(Assignment $assignment, int $question_id, ?string $group_category_id): array
    {
        $linked_assignment_ids = DiscussItChain::linkedAssignmentIds($assignment->id, $question_id);
        if (!$group_category_id) {
            DB::table('canvas_group_sets')
                ->whereIn('assignment_id', $linked_assignment_ids)
                ->where('question_id', $question_id)
                ->delete();
            return ['type' => 'success', 'message' => 'Students will no longer be grouped by Canvas.'];
        }
        if (DiscussItChain::realStudentCommentsExist(DiscussItChain::withBetaAssignmentIds($linked_assignment_ids), $question_id)) {
            return ['type' => 'error',
                'message' => 'Students have already commented on this question, so its groups can no longer be taken from Canvas.'];
        }
        $context = new CanvasCourseContext($assignment->course);
        $groups = $this->_canvasGroups($context, $group_category_id);
        if ($groups['type'] === 'error') {
            return $groups;
        }
        $groups = $groups['groups'];
        if (!$groups) {
            return ['type' => 'error', 'message' => 'That Canvas group set has no groups yet.'];
        }
        if (count($groups) > self::MAX_GROUPS) {
            return ['type' => 'error', 'message' => 'ADAPT supports at most ' . self::MAX_GROUPS . ' groups per question.'];
        }
        $group_category_name = null;
        $group_sets = $context->api->getGroupCategories($context->lmsCourseId());
        if ($group_sets['type'] === 'success') {
            foreach ($group_sets['message'] as $group_set) {
                if ((string)$group_set['id'] === $group_category_id) {
                    $group_category_name = CanvasCourseContext::plainName($group_set['name'] ?? '');
                }
            }
        }

        DB::beginTransaction();
        try {
            foreach ($linked_assignment_ids as $linked_assignment_id) {
                //sets number_of_groups and re-creates the empty groups
                DiscussItChain::setNumberOfGroups($linked_assignment_id, $question_id, count($groups));
                DB::table('canvas_group_sets')->updateOrInsert(
                    ['assignment_id' => $linked_assignment_id, 'question_id' => $question_id],
                    ['lms_group_category_id' => $group_category_id,
                        'lms_group_category_name' => $group_category_name,
                        'groups' => json_encode($groups),
                        'synced_at' => now(),
                        'message' => null,
                        'updated_at' => now(),
                        'created_at' => now()]);
            }
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $this->refreshMemberships($context, $group_category_id, $groups);
        $placed = $this->applyMemberships($context, $assignment->id, $question_id);
        return ['type' => 'success',
            'number_of_groups' => count($groups),
            'groups' => $groups,
            'message' => count($groups) . " groups were taken from the Canvas group set" . ($group_category_name ? " $group_category_name" : '')
                . ". {$placed['placed']} enrolled students were placed in their Canvas groups; the rest will be placed when they first open the question."];
    }

    /**
     * Saves who is in each Canvas group.
     *
     * @param CanvasCourseContext $context
     * @param string $group_category_id
     * @param array $groups
     * @return void
     * @throws Exception
     */
    public function refreshMemberships(CanvasCourseContext $context, string $group_category_id, array $groups): void
    {
        $rows = [];
        foreach ($groups as $group) {
            foreach ($context->groupMembers($group['lms_group_id']) as $canvas_user_id) {
                $rows[$canvas_user_id] = ['course_id' => $context->course->id,
                    'lms_group_category_id' => $group_category_id,
                    'lms_group_id' => (string)$group['lms_group_id'],
                    'canvas_user_id' => $canvas_user_id,
                    'created_at' => now(),
                    'updated_at' => now()];
            }
        }
        DB::transaction(function () use ($context, $group_category_id, $rows) {
            DB::table('canvas_group_memberships')
                ->where('course_id', $context->course->id)
                ->where('lms_group_category_id', $group_category_id)
                ->delete();
            foreach (array_chunk(array_values($rows), 500) as $chunk) {
                DB::table('canvas_group_memberships')->insert($chunk);
            }
        });
    }

    /**
     * Puts each enrolled student whose Canvas group is known in that group, in every linked assignment.  Students
     * who have commented on the question are left where they are.
     *
     * @param CanvasCourseContext $context
     * @param int $assignment_id
     * @param int $question_id
     * @return array ['placed' => int, 'not_moved' => int]
     * @throws Exception
     */
    public function applyMemberships(CanvasCourseContext $context, int $assignment_id, int $question_id): array
    {
        $binding = self::binding($assignment_id, $question_id);
        if (!$binding) {
            return ['placed' => 0, 'not_moved' => 0];
        }
        $group_by_lms_group_id = $this->_groupNumberByLmsGroupId(json_decode($binding->groups, true));
        $lms_group_by_canvas_user = DB::table('canvas_group_memberships')
            ->where('course_id', $context->course->id)
            ->where('lms_group_category_id', $binding->lms_group_category_id)
            ->pluck('lms_group_id', 'canvas_user_id')
            ->toArray();
        $linked_assignment_ids = DiscussItChain::linkedAssignmentIds($assignment_id, $question_id);
        $commenters = DB::table('discussion_comments')
            ->join('discussions', 'discussion_comments.discussion_id', '=', 'discussions.id')
            ->whereIn('discussion_comments.posted_in_assignment_id', $linked_assignment_ids)
            ->where('discussions.question_id', $question_id)
            ->pluck('discussion_comments.user_id')
            ->unique()
            ->toArray();
        $placed = 0;
        $not_moved = 0;
        foreach ($context->canvasUserByUserId() as $user_id => $canvas_user_id) {
            $lms_group_id = $lms_group_by_canvas_user[$canvas_user_id] ?? null;
            $group = $lms_group_id !== null ? ($group_by_lms_group_id[(string)$lms_group_id] ?? null) : null;
            if (!$group) {
                continue;
            }
            $current_groups = DB::table('discussion_groups')
                ->whereIn('assignment_id', $linked_assignment_ids)
                ->where('question_id', $question_id)
                ->where('user_id', $user_id)
                ->pluck('group')
                ->map(function ($group) {
                    return (int)$group;
                })
                ->unique()
                ->toArray();
            if ($current_groups === [$group]) {
                continue;
            }
            if ($current_groups && in_array($user_id, $commenters)) {
                $not_moved++;
                continue;
            }
            foreach ($linked_assignment_ids as $linked_assignment_id) {
                DB::table('discussion_groups')->updateOrInsert(
                    ['assignment_id' => $linked_assignment_id, 'question_id' => $question_id, 'user_id' => $user_id],
                    ['group' => $group, 'updated_at' => now(), 'created_at' => now()]);
            }
            $placed++;
        }
        return ['placed' => $placed, 'not_moved' => $not_moved];
    }

    /**
     * For DiscussionGroup::store: the group a student without one should go to, or null to place them as usual.
     *
     * @param int $assignment_id
     * @param int $question_id
     * @param int $user_id
     * @return int|null
     */
    public static function groupForStudent(int $assignment_id, int $question_id, int $user_id): ?int
    {
        try {
            $binding = self::binding($assignment_id, $question_id);
            if (!$binding) {
                return null;
            }
            $assignment = Assignment::find($assignment_id);
            $user = User::find($user_id);
            if (!$assignment || !$user || (int)$user->role !== 3 || $user->fake_student) {
                return null;
            }
            $course = $assignment->course;
            $canvas_user_id = DB::table('canvas_users')
                ->where('user_id', $user_id)
                ->where('lti_registration_id', DB::table('lti_schools')->where('school_id', $course->school_id)->value('lti_registration_id'))
                ->value('canvas_user_id');
            if (!$canvas_user_id && CanvasCourseContext::isSyncable($course)) {
                $canvas_user_id = (new CanvasCourseContext($course))->canvasUserId($user);
            }
            if (!$canvas_user_id) {
                return null;
            }
            $lms_group_id = DB::table('canvas_group_memberships')
                ->where('course_id', $course->id)
                ->where('lms_group_category_id', $binding->lms_group_category_id)
                ->where('canvas_user_id', (string)$canvas_user_id)
                ->value('lms_group_id');
            if (!$lms_group_id) {
                return null;
            }
            $groups = (new self())->_groupNumberByLmsGroupId(json_decode($binding->groups, true));
            return $groups[(string)$lms_group_id] ?? null;
        } catch (Throwable $e) {
            (new \App\Exceptions\Handler(app()))->report($e);
            return null;
        }
    }

    /**
     * For the sync:canvas command: picks up changes to the Canvas groups of every bound question in the course.
     * When the groups themselves changed (added, removed) and nobody has commented, the question is re-bound;
     * otherwise the old groups are kept and the change is noted.
     *
     * @param Course $course
     * @param int $older_than_minutes only bindings not refreshed for this long
     * @return void
     * @throws Exception
     */
    public function refreshCourse(Course $course, int $older_than_minutes = 60): void
    {
        $bindings = DB::table('canvas_group_sets')
            ->join('assignments', 'canvas_group_sets.assignment_id', '=', 'assignments.id')
            ->where('assignments.course_id', $course->id)
            ->where(function ($query) use ($older_than_minutes) {
                $query->whereNull('canvas_group_sets.synced_at')
                    ->orWhere('canvas_group_sets.synced_at', '<', now()->subMinutes($older_than_minutes));
            })
            ->select('canvas_group_sets.*')
            ->get();
        if ($bindings->isEmpty()) {
            return;
        }
        $context = new CanvasCourseContext($course);
        $refreshed_categories = [];
        $done = [];
        foreach ($bindings as $binding) {
            $key = "$binding->question_id:" . implode(',', DiscussItChain::linkedAssignmentIds($binding->assignment_id, $binding->question_id));
            if (isset($done[$key])) {
                continue;
            }
            $done[$key] = true;
            $this->_refreshBinding($context, $binding, $refreshed_categories);
        }
    }

    /**
     * A student who hasn't commented yet opens a question whose groups come from Canvas: re-reads the Canvas group
     * set first (at most every REFRESH_ON_OPEN_SECONDS for the set), so someone just moved in Canvas lands in their
     * new group now, not at the next hourly sync.  Never stops the student: if Canvas can't be reached, they keep the
     * group they have.
     *
     * @param Assignment $assignment
     * @param int $question_id
     * @param int $user_id
     * @return void
     */
    public static function refreshOnOpen(Assignment $assignment, int $question_id, int $user_id): void
    {
        try {
            $binding = self::binding($assignment->id, $question_id);
            if (!$binding) {
                return;
            }
            $user = User::find($user_id);
            if (!$user || (int)$user->role !== 3 || $user->fake_student) {
                return;
            }
            //commenters stay where they are, so there's nothing to look up for them
            $commented = DB::table('discussion_comments')
                ->join('discussions', 'discussion_comments.discussion_id', '=', 'discussions.id')
                ->whereIn('discussion_comments.posted_in_assignment_id', DiscussItChain::linkedAssignmentIds($assignment->id, $question_id))
                ->where('discussions.question_id', $question_id)
                ->where('discussion_comments.user_id', $user_id)
                ->exists();
            if ($commented || !CanvasCourseContext::isSyncable($assignment->course)) {
                return;
            }
            $course = $assignment->course;
            if (!Cache::add("canvas-groups-on-open-$course->id-$binding->lms_group_category_id-$question_id", 1, self::REFRESH_ON_OPEN_SECONDS)) {
                return;
            }
            $refreshed_categories = [];
            (new self())->_refreshBinding(new CanvasCourseContext($course), $binding, $refreshed_categories);
        } catch (Throwable $e) {
            (new \App\Exceptions\Handler(app()))->report($e);
        }
    }

    /**
     * "Refresh from Canvas" under "Groups from Canvas": right away, for the instructor.
     *
     * @param Assignment $assignment
     * @param int $question_id
     * @return array ['type', 'message', 'group_set' => as the Discuss-it settings give it]
     * @throws Exception
     */
    public function refreshNow(Assignment $assignment, int $question_id): array
    {
        $binding = self::binding($assignment->id, $question_id);
        if (!$binding) {
            return ['type' => 'error', 'message' => "This question's groups don't come from Canvas."];
        }
        $refreshed_categories = [];
        $result = $this->_refreshBinding(new CanvasCourseContext($assignment->course), $binding, $refreshed_categories);
        $binding = self::binding($assignment->id, $question_id);
        $group_set = ['id' => $binding->lms_group_category_id,
            'name' => $binding->lms_group_category_name,
            'groups' => json_decode($binding->groups, true),
            'message' => $binding->message];
        if ($result['error']) {
            return ['type' => 'error', 'message' => $result['error'], 'group_set' => $group_set];
        }
        $parts = [];
        if ($result['rebuilt']) {
            $parts[] = 'The groups changed in Canvas, so the discussion groups were set up again';
        }
        if ($result['renamed']) {
            $parts[] = "$result[renamed] " . ($result['renamed'] === 1 ? 'group was' : 'groups were') . ' renamed';
        }
        if ($result['placed']) {
            $parts[] = "$result[placed] " . ($result['placed'] === 1 ? 'student was' : 'students were') . ' put in their Canvas group';
        }
        if ($result['not_moved']) {
            $parts[] = "$result[not_moved] " . ($result['not_moved'] === 1 ? 'student who has' : 'students who have') . ' already commented stayed in their group';
        }
        return ['type' => $binding->message ? 'info' : 'success',
            'message' => $parts ? implode('. ', $parts) . '.' : 'Everyone is already in their Canvas group.',
            'group_set' => $group_set];
    }

    /**
     * Picks up what changed in one question's Canvas group set: groups added or removed, renamed, students moved.
     *
     * @param CanvasCourseContext $context
     * @param object $binding
     * @param array $refreshed_categories group sets whose memberships were already re-read in this run
     * @return array ['error' => ?string, 'rebuilt' => bool, 'renamed' => int, 'placed' => int, 'not_moved' => int]
     * @throws Exception
     */
    private function _refreshBinding(CanvasCourseContext $context, $binding, array &$refreshed_categories): array
    {
        $result = ['error' => null, 'rebuilt' => false, 'renamed' => 0, 'placed' => 0, 'not_moved' => 0];
        $groups = $this->_canvasGroups($context, $binding->lms_group_category_id);
        if ($groups['type'] === 'error') {
            $this->_note($binding, $groups['message']);
            $result['error'] = $groups['message'];
            return $result;
        }
        $groups = $groups['groups'];
        $old_groups = json_decode($binding->groups, true);
        //the same groups, maybe renamed (which can change their name order): not a change of groups
        $ids = array_column($groups, 'lms_group_id');
        $old_ids = array_column($old_groups, 'lms_group_id');
        sort($ids);
        sort($old_ids);
        if ($ids !== $old_ids) {
            $assignment = Assignment::find($binding->assignment_id);
            $rebind = $this->bind($assignment, (int)$binding->question_id, (string)$binding->lms_group_category_id);
            if ($rebind['type'] === 'error') {
                $message = 'The groups in Canvas changed, but ADAPT kept the old groups: ' . $rebind['message'];
                if ($binding->message !== $message) {
                    $this->_logChange($binding, 'kept_adapt', $this->_names($old_groups), $this->_names($groups), $message);
                }
                $this->_note($binding, $message);
            } else {
                $this->_logChange($binding, 'to_adapt', $this->_names($old_groups), $this->_names($groups),
                    'The groups changed in Canvas, so the discussion groups were set up again.');
                $refreshed_categories[$binding->lms_group_category_id] = true;
                $result['rebuilt'] = true;
            }
            return $result;
        }
        $result['renamed'] = $this->_renamed($binding, $old_groups, $groups);
        if (!isset($refreshed_categories[$binding->lms_group_category_id])) {
            $this->refreshMemberships($context, (string)$binding->lms_group_category_id, $groups);
            $refreshed_categories[$binding->lms_group_category_id] = true;
        }
        $applied = $this->applyMemberships($context, (int)$binding->assignment_id, (int)$binding->question_id);
        $result['placed'] = $applied['placed'];
        $result['not_moved'] = $applied['not_moved'];
        if ($applied['placed']) {
            $this->_logChange($binding, 'to_adapt', null, null,
                "{$applied['placed']} " . ($applied['placed'] === 1 ? 'student was' : 'students were')
                . ' put in their Canvas group (they had changed groups in Canvas, or had just been added to one).');
        }
        $message = $applied['not_moved']
            ? "{$applied['not_moved']} " . ($applied['not_moved'] === 1 ? 'student changed Canvas groups after commenting and was' : 'students changed Canvas groups after commenting and were')
            . ' left in their ADAPT group, so they still see their comments.'
            : null;
        if ($message && $binding->message !== $message) {
            $this->_logChange($binding, 'kept_adapt', null, null, $message);
        }
        $this->_note($binding, $message);
        return $result;
    }

    /**
     * For Status: each assignment's Discuss-it questions whose groups are kept apart from Canvas, and why.
     *
     * @param Course $course
     * @return array [assignment id => ['Discuss-it groups, question 3: ...', ...]]
     */
    public static function statusNotes(Course $course): array
    {
        $notes = [];
        $bindings = DB::table('canvas_group_sets')
            ->join('assignments', 'canvas_group_sets.assignment_id', '=', 'assignments.id')
            ->where('assignments.course_id', $course->id)
            ->whereNotNull('canvas_group_sets.message')
            ->select('canvas_group_sets.assignment_id', 'canvas_group_sets.question_id', 'canvas_group_sets.message')
            ->get();
        foreach ($bindings as $binding) {
            $notes[$binding->assignment_id][] = 'Discuss-it groups, ' . self::questionLabel((int)$binding->assignment_id, (int)$binding->question_id)
                . ': ' . $binding->message;
        }
        return $notes;
    }

    /**
     * @param int $assignment_id
     * @param int $question_id
     * @return string "question 3"
     */
    public static function questionLabel(int $assignment_id, int $question_id): string
    {
        $order = DB::table('assignment_question')
            ->where('assignment_id', $assignment_id)
            ->where('question_id', $question_id)
            ->value('order');
        return $order ? "question $order" : 'a question';
    }

    /**
     * Canvas groups renamed (same ids): the discussion shows the new names.
     *
     * @param object $binding
     * @param array $old_groups
     * @param array $groups
     * @return void
     */
    private function _renamed($binding, array $old_groups, array $groups): int
    {
        $names = [];
        foreach ($groups as $group) {
            $names[(string)$group['lms_group_id']] = CanvasCourseContext::plainName($group['name'] ?? '');
        }
        $from = [];
        $to = [];
        //the group numbers stay as they were: only the names change
        foreach ($old_groups as $index => $old_group) {
            $name = $names[(string)$old_group['lms_group_id']] ?? $old_group['name'];
            if ($name !== $old_group['name']) {
                $from[] = $old_group['name'];
                $to[] = $name;
                $old_groups[$index]['name'] = $name;
            }
        }
        if (!$to) {
            return 0;
        }
        $groups = $old_groups;
        DB::table('canvas_group_sets')
            ->whereIn('assignment_id', DiscussItChain::linkedAssignmentIds((int)$binding->assignment_id, (int)$binding->question_id))
            ->where('question_id', $binding->question_id)
            ->update(['groups' => json_encode($groups), 'updated_at' => now()]);
        $this->_logChange($binding, 'to_adapt', implode(', ', $from), implode(', ', $to), 'Groups renamed in Canvas.');
        return count($to);
    }

    /**
     * @param array $groups
     * @return string
     */
    private function _names(array $groups): string
    {
        return count($groups) . ' groups: ' . implode(', ', array_column($groups, 'name'));
    }

    /**
     * Under Recent changes, for the assignment the binding belongs to.
     *
     * @param object $binding
     * @param string $direction to_adapt or kept_adapt
     * @param string|null $from
     * @param string|null $to
     * @param string $note
     * @return void
     */
    private function _logChange($binding, string $direction, ?string $from, ?string $to, string $note): void
    {
        $assignment = Assignment::find($binding->assignment_id);
        if (!$assignment) {
            return;
        }
        CanvasAssignmentSync::logChange($assignment, "groups:$binding->question_id", $direction, $from, $to,
            ucfirst(self::questionLabel((int)$binding->assignment_id, (int)$binding->question_id)) . ": $note");
    }

    /**
     * @param CanvasCourseContext $context
     * @param string $group_category_id
     * @return array ['type' => ..., 'groups' => [['group' => 1, 'lms_group_id' => ..., 'name' => ...], ...]]
     * @throws Exception
     */
    private function _canvasGroups(CanvasCourseContext $context, string $group_category_id): array
    {
        $result = $context->api->getGroupsInCategory($group_category_id);
        if ($result['type'] === 'error') {
            return ['type' => 'error', 'message' => "Canvas didn't return the groups: {$result['message']}"];
        }
        $canvas_groups = $result['message'];
        usort($canvas_groups, function ($a, $b) {
            return strnatcasecmp($a['name'], $b['name']) ?: ($a['id'] <=> $b['id']);
        });
        $groups = [];
        foreach (array_values($canvas_groups) as $index => $canvas_group) {
            $groups[] = ['group' => $index + 1, 'lms_group_id' => (string)$canvas_group['id'], 'name' => CanvasCourseContext::plainName($canvas_group['name'] ?? '')];
        }
        return ['type' => 'success', 'groups' => $groups];
    }

    /**
     * @param array $groups
     * @return array [Canvas group id => ADAPT group number]
     */
    private function _groupNumberByLmsGroupId(array $groups): array
    {
        $numbers = [];
        foreach ($groups as $group) {
            $numbers[(string)$group['lms_group_id']] = (int)$group['group'];
        }
        return $numbers;
    }

    /**
     * @param object $binding
     * @param string|null $message
     * @return void
     */
    private function _note($binding, ?string $message): void
    {
        DB::table('canvas_group_sets')
            ->where('lms_group_category_id', $binding->lms_group_category_id)
            ->where('question_id', $binding->question_id)
            ->update(['synced_at' => now(), 'message' => $message, 'updated_at' => now()]);
    }
}
