<?php

namespace App\Services\Canvas;

use App\Assignment;
use App\Helpers\DynamicRubric;
use App\Helpers\RubricHelper;
use App\Helpers\StaticRubricConverter;
use Exception;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends ADAPT's rubric results to Canvas so students see them on the Canvas assignment.  ADAPT's score stays the
 * grade: it still goes back through LTI, and the Canvas rubric is attached with "use for grading" off and its total
 * hidden, so it only shows each criterion's points and comments.
 *
 * The Canvas rubric has one criterion per question whose rubric is shown to students (in question order), worth
 * the question's points, so a long assignment stays readable in Canvas:
 *   - static rubric:  the criterion lists the items; each student's comments give their points for each item
 *                     and the grader's feedback
 *   - dynamic rubric: the criterion lists the items; each student's comments list the items applied
 * As in ADAPT, students' results are only sent once scores are released, and not for a question whose score was
 * set directly (an override).  The rubric itself (criteria, no results) is on the Canvas assignment from the start,
 * as students see it in ADAPT before scores are released: each sync puts it there (showRubric).
 */
class CanvasRubricSync
{
    /**
     * Changes made to the rubric in Canvas (Canvas can't lock it), each undone at the next sync.
     */
    const CANVAS_CHANGES = [
        'edited' => 'The rubric was edited in Canvas.',
        'deleted' => 'The rubric was deleted in Canvas.',
        'replaced' => 'The rubric was edited or replaced in Canvas.',
        'grading' => 'The rubric was set to grade the assignment in Canvas.'];

    /**
     * @param Assignment $assignment
     * @return array [['key' => ..., 'question_id' => ..., 'description' => ..., 'long_description' => ..., 'points' => ...], ...]
     */
    public function definition(Assignment $assignment): array
    {
        $assignment_questions = DB::table('assignment_question')
            ->join('questions', 'assignment_question.question_id', '=', 'questions.id')
            ->where('assignment_question.assignment_id', $assignment->id)
            ->orderBy('assignment_question.order')
            ->select('assignment_question.*', 'questions.rubric AS question_rubric')
            ->get();
        $criteria = [];
        foreach ($assignment_questions->values() as $index => $assignment_question) {
            $rubric = DynamicRubric::decode(RubricHelper::assignmentQuestionRubric($assignment_question, $assignment_question->question_rubric));
            if (!$rubric || empty($rubric['rubric_shown']) || empty($rubric['rubric_items'])) {
                continue;
            }
            $question_number = $index + 1;
            $question_points = round((float)$assignment_question->points, 2);
            if (DynamicRubric::isDynamic($rubric)) {
                $criteria[] = ['key' => "q$assignment_question->question_id",
                    'question_id' => (int)$assignment_question->question_id,
                    'description' => "Question $question_number",
                    'long_description' => (self::_takesOffPoints($rubric) ? "Starts at full credit; checked items take points off.\n" : '')
                        . implode("\n", array_map(function ($item) use ($rubric) {
                            return self::_itemPoints($rubric, $item) . ' ' . $item['title'];
                        }, $rubric['rubric_items'])),
                    'points' => $question_points];
            } else {
                $maxes = StaticRubricConverter::scaledMaxes($rubric, $question_points);
                $criteria[] = ['key' => "q$assignment_question->question_id",
                    'question_id' => (int)$assignment_question->question_id,
                    'description' => "Question $question_number",
                    'long_description' => implode("\n", array_map(function ($item, $item_index) use ($maxes) {
                        return trim(($item['title'] ?? '') . ' (' . self::_number($maxes[$item_index] ?? 0) . ')'
                            . (!empty($item['description']) ? ': ' . $item['description'] : ''));
                    }, array_values($rubric['rubric_items']), array_keys(array_values($rubric['rubric_items'])))),
                    'points' => $question_points];
            }
        }
        return $criteria;
    }

    /**
     * Makes sure the Canvas assignment has a rubric matching the definition.
     *
     * @param CanvasCourseContext $context
     * @param Assignment $assignment
     * @param array $definition
     * @return array ['type' => ..., 'criterion_id_by_key' => [...]]
     * @throws Exception
     */
    public function ensureRubric(CanvasCourseContext $context, Assignment $assignment, array $definition, ?string $changed_in_canvas = null): array
    {
        $definition_hash = hash('sha256', json_encode($definition));
        $existing = DB::table('canvas_rubrics')->where('assignment_id', $assignment->id)->first();
        if ($existing && $existing->definition_hash === $definition_hash && !$changed_in_canvas) {
            return ['type' => 'success', 'criterion_id_by_key' => json_decode($existing->criteria_map, true)];
        }
        $criteria = [];
        foreach ($definition as $index => $criterion) {
            $criteria[(string)$index] = ['description' => $criterion['description'],
                'long_description' => $criterion['long_description'],
                'points' => $criterion['points'],
                'criterion_use_range' => false,
                'ratings' => ['0' => ['description' => 'Full marks', 'points' => $criterion['points']],
                    '1' => ['description' => 'No marks', 'points' => 0]]];
        }
        $data = ['rubric' => ['title' => mb_substr("ADAPT: $assignment->name", 0, 255),
            'free_form_criterion_comments' => true,
            'criteria' => $criteria],
            'rubric_association' => ['association_id' => $assignment->lms_assignment_id,
                'association_type' => 'Assignment',
                'use_for_grading' => false,
                'hide_score_total' => true,
                'purpose' => 'grading']];
        $course_id = $context->lmsCourseId();
        $result = null;
        if ($existing) {
            $update = $data;
            $update['rubric_association_id'] = $existing->lms_rubric_association_id;
            $result = $context->api->updateRubric($course_id, $existing->lms_rubric_id, $update);
        }
        if (!$result || $result['type'] === 'error') {
            //no rubric yet, or Canvas won't change it (e.g. it's used elsewhere): a new one replaces it on the assignment
            $result = $context->api->createRubric($course_id, $data);
        }
        if ($result['type'] === 'error') {
            return ['type' => 'error', 'message' => "Canvas wouldn't save the rubric: {$result['message']}"];
        }
        $rubric = $result['message']['rubric'] ?? $result['message'];
        $rubric_association = $result['message']['rubric_association'] ?? null;
        $rubric_id = (string)($rubric['id'] ?? '');
        if (!$rubric_id) {
            return ['type' => 'error', 'message' => "Canvas didn't return the rubric."];
        }
        $criteria_from_canvas = $rubric['data'] ?? null;
        if (!$criteria_from_canvas) {
            $fetched = $context->api->getRubric($course_id, $rubric_id);
            $criteria_from_canvas = $fetched['type'] === 'success' ? ($fetched['message']['data'] ?? []) : [];
        }
        if (count($criteria_from_canvas) !== count($definition)) {
            return ['type' => 'error', 'message' => "The Canvas rubric's criteria don't match ADAPT's."];
        }
        $criterion_id_by_key = [];
        foreach (array_values($definition) as $index => $criterion) {
            $criterion_id_by_key[$criterion['key']] = (string)$criteria_from_canvas[$index]['id'];
        }
        DB::table('canvas_rubrics')->updateOrInsert(['assignment_id' => $assignment->id],
            ['lms_rubric_id' => $rubric_id,
                'lms_rubric_association_id' => $rubric_association['id'] ?? ($existing->lms_rubric_association_id ?? null),
                'criteria_map' => json_encode($criterion_id_by_key),
                'definition_hash' => $definition_hash,
                'updated_at' => now(),
                'created_at' => $existing->created_at ?? now()]);
        //the criteria are new, so every student's results are sent again
        DB::table('canvas_rubric_passbacks')->where('assignment_id', $assignment->id)->update(['assessment_hash' => null]);
        if ($changed_in_canvas) {
            $from = 'Changed in Canvas';
            $note = self::CANVAS_CHANGES[$changed_in_canvas] . ' ADAPT put its rubric back: rubrics are edited in ADAPT, and ADAPT\'s score is the grade.';
        } else {
            $from = $existing ? 'Earlier version' : null;
            $note = $existing ? 'The rubric changed in ADAPT, so the Canvas rubric was updated.' : 'The rubric was put on the Canvas assignment.';
        }
        CanvasAssignmentSync::logChange($assignment, 'rubric', 'to_canvas',
            $from, count($definition) . ' ' . (count($definition) === 1 ? 'row' : 'rows') . ': ' . implode(', ', array_column($definition, 'description')),
            $note);
        return ['type' => 'success', 'criterion_id_by_key' => $criterion_id_by_key];
    }

    /**
     * A rubric Canvas didn't take: shown in Status with the assignment's other notes (the queued passback has no
     * one to tell otherwise).
     *
     * @param Assignment $assignment
     * @param string $message
     * @return void
     */
    public static function noteProblem(Assignment $assignment, string $message): void
    {
        $warnings = json_decode((string)DB::table('canvas_assignment_sync_states')->where('assignment_id', $assignment->id)->value('warnings'), true) ?: [];
        $warnings[] = "The rubric couldn't be put on the Canvas assignment: $message";
        DB::table('canvas_assignment_sync_states')->where('assignment_id', $assignment->id)
            ->update(['warnings' => json_encode(array_values(array_unique($warnings)))]);
    }

    /**
     * Puts the assignment's rubric on its Canvas assignment, without any results, so students can read it in Canvas
     * before scores are released (as in ADAPT).  Canvas is only called when the rubric changed.
     *
     * @param CanvasCourseContext $context
     * @param Assignment $assignment
     * @return string|null why Canvas didn't take it, if it didn't
     */
    public function showRubric(CanvasCourseContext $context, Assignment $assignment): ?string
    {
        if (!$assignment->lms_assignment_id) {
            return null;
        }
        $definition = $this->definition($assignment);
        if (!$definition) {
            return null;
        }
        //unchanged in ADAPT: make sure no one changed it in Canvas (Canvas can't lock a rubric)
        $existing = DB::table('canvas_rubrics')->where('assignment_id', $assignment->id)->first();
        $changed_in_canvas = $existing && $existing->definition_hash === hash('sha256', json_encode($definition))
            ? $this->changedInCanvas($context, $assignment, $existing, $definition)
            : null;
        if ($existing && $existing->definition_hash === hash('sha256', json_encode($definition)) && !$changed_in_canvas) {
            return null;
        }
        $rubric = $this->ensureRubric($context, $assignment, $definition, $changed_in_canvas);
        return $rubric['type'] === 'error' ? $rubric['message'] : null;
    }

    /**
     * What someone changed about the assignment's rubric in Canvas, as a CANVAS_CHANGES key, or null if nothing
     * (or Canvas couldn't be asked: then nothing is done until the next sync).
     *
     * @param CanvasCourseContext $context
     * @param Assignment $assignment
     * @param object $existing the canvas_rubrics row
     * @param array $definition
     * @return string|null
     */
    public function changedInCanvas(CanvasCourseContext $context, Assignment $assignment, $existing, array $definition): ?string
    {
        $result = $context->api->getRubric($context->lmsCourseId(), $existing->lms_rubric_id, true);
        if ($result['type'] !== 'success') {
            return (int)($result['status'] ?? 0) === 404 ? $this->_goneBecause($context, $assignment, $existing) : null;
        }
        $rubric = $result['message'];
        if (($rubric['workflow_state'] ?? null) === 'deleted') {
            return $this->_goneBecause($context, $assignment, $existing);
        }
        $associations = $rubric['assignment_associations'] ?? $rubric['associations'] ?? null;
        if (is_array($associations)) {
            $on_assignment = null;
            foreach ($associations as $association) {
                if (($association['association_type'] ?? 'Assignment') === 'Assignment'
                    && (string)($association['association_id'] ?? '') === (string)$assignment->lms_assignment_id) {
                    $on_assignment = $association;
                }
            }
            if (!$on_assignment) {
                return $this->_goneBecause($context, $assignment, $existing);
            }
            if (filter_var($on_assignment['use_for_grading'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                return 'grading';
            }
        }
        $criteria = array_values($rubric['data'] ?? []);
        if (count($criteria) !== count($definition)) {
            return 'edited';
        }
        foreach (array_values($definition) as $index => $criterion) {
            if (trim((string)($criteria[$index]['description'] ?? '')) !== trim((string)$criterion['description'])
                || abs((float)($criteria[$index]['points'] ?? 0) - (float)$criterion['points']) > 0.001) {
                return 'edited';
            }
        }
        return null;
    }

    /**
     * @param Assignment $assignment
     * @param array|null $user_ids null = every student
     * @return array ['type' => ..., 'sent' => int, 'message' => ...]
     */
    public function passBack(Assignment $assignment, ?array $user_ids = null): array
    {
        try {
            $course = $assignment->course;
            if (!CanvasCourseContext::isSyncable($course) || !$assignment->lms_assignment_id) {
                return ['type' => 'skipped', 'sent' => 0, 'message' => 'Not synced with Canvas.'];
            }
            if (!$assignment->show_scores) {
                return ['type' => 'skipped', 'sent' => 0, 'message' => 'Scores are not released yet.'];
            }
            $definition = $this->definition($assignment);
            if (!$definition) {
                return ['type' => 'skipped', 'sent' => 0, 'message' => 'No rubrics are shown to students.'];
            }
            $context = new CanvasCourseContext($course);
            $rubric = $this->ensureRubric($context, $assignment, $definition);
            if ($rubric['type'] === 'error') {
                self::noteProblem($assignment, $rubric['message']);
                return ['type' => 'error', 'sent' => 0, 'message' => $rubric['message']];
            }
            $canvas_user_by_user_id = $context->canvasUserByUserId();
            if ($user_ids !== null) {
                $canvas_user_by_user_id = array_intersect_key($canvas_user_by_user_id, array_flip($user_ids));
            }
            $sent = 0;
            foreach ($canvas_user_by_user_id as $user_id => $canvas_user_id) {
                $assessment = $this->assessment($assignment, (int)$user_id, $definition, $rubric['criterion_id_by_key']);
                if (!$assessment) {
                    continue;
                }
                $assessment_hash = hash('sha256', json_encode($assessment));
                $previous = DB::table('canvas_rubric_passbacks')
                    ->where('assignment_id', $assignment->id)
                    ->where('user_id', $user_id)
                    ->first();
                if ($previous && $previous->status === 'success' && $previous->assessment_hash === $assessment_hash) {
                    continue;
                }
                $result = $context->api->updateSubmission($context->lmsCourseId(),
                    $assignment->lms_assignment_id,
                    (string)$canvas_user_id,
                    ['rubric_assessment' => $assessment]);
                DB::table('canvas_rubric_passbacks')->updateOrInsert(
                    ['assignment_id' => $assignment->id, 'user_id' => $user_id],
                    ['status' => $result['type'],
                        'assessment_hash' => $result['type'] === 'success' ? $assessment_hash : null,
                        'message' => $result['type'] === 'success' ? null : substr((string)$result['message'], 0, 2000),
                        'updated_at' => now(),
                        'created_at' => $previous->created_at ?? now()]);
                if ($result['type'] === 'success') {
                    $sent++;
                }
            }
            if ($sent) {
                CanvasAssignmentSync::logChange($assignment, 'rubric_results', 'to_canvas', null,
                    "$sent " . ($sent === 1 ? 'student' : 'students'), 'Rubric results sent to Canvas.');
            }
            return ['type' => 'success', 'sent' => $sent, 'message' => "Sent $sent rubric assessments to Canvas."];
        } catch (Throwable $e) {
            (new \App\Exceptions\Handler(app()))->report($e);
            return ['type' => 'error', 'sent' => 0, 'message' => $e->getMessage()];
        }
    }

    /**
     * Scores hidden again in ADAPT: each student's rubric results are taken off the Canvas assignment (every row
     * sent back blank, which Canvas takes as "not assessed"), so the rubric shows without results, as before
     * release.  They're sent again when scores are released (passBack: status 'cleared' isn't 'success').
     *
     * @param Assignment $assignment
     * @return int the number of students whose results were removed
     */
    public function clearResults(Assignment $assignment): int
    {
        $rubric = DB::table('canvas_rubrics')->where('assignment_id', $assignment->id)->first();
        $sent = DB::table('canvas_rubric_passbacks')
            ->where('assignment_id', $assignment->id)
            ->where('status', 'success')
            ->get();
        if (!$rubric || $sent->isEmpty()) {
            return 0;
        }
        $blank = [];
        foreach (json_decode($rubric->criteria_map, true) ?: [] as $criterion_id) {
            $blank[$criterion_id] = ['points' => '', 'comments' => ''];
        }
        if (!$blank) {
            return 0;
        }
        $context = new CanvasCourseContext($assignment->course);
        $canvas_user_by_user_id = $context->canvasUserByUserId();
        $cleared = 0;
        foreach ($sent as $passback) {
            $canvas_user_id = $canvas_user_by_user_id[$passback->user_id] ?? null;
            if (!$canvas_user_id) {
                continue;
            }
            $result = $context->api->updateSubmission($context->lmsCourseId(),
                $assignment->lms_assignment_id,
                (string)$canvas_user_id,
                ['rubric_assessment' => $blank]);
            if ($result['type'] === 'success') {
                DB::table('canvas_rubric_passbacks')->where('id', $passback->id)
                    ->update(['status' => 'cleared', 'assessment_hash' => null, 'message' => null, 'updated_at' => now()]);
                $cleared++;
            } else {
                DB::table('canvas_rubric_passbacks')->where('id', $passback->id)
                    ->update(['message' => substr("Couldn't remove the results: " . $result['message'], 0, 2000), 'updated_at' => now()]);
            }
        }
        if ($cleared) {
            CanvasAssignmentSync::logChange($assignment, 'rubric_results', 'to_canvas', null,
                "$cleared " . ($cleared === 1 ? 'student' : 'students'),
                "Scores hidden in ADAPT: rubric results removed from Canvas until they're released.");
        }
        return $cleared;
    }

    /**
     * ADAPT's rubric is no longer on the Canvas assignment: was it deleted, or edited/replaced?  Once students have
     * results, Canvas saves an edited rubric as a new one (and the old one goes), so the assignment's own rubric tells.
     *
     * @param CanvasCourseContext $context
     * @param Assignment $assignment
     * @param object $existing
     * @return string
     */
    private function _goneBecause(CanvasCourseContext $context, Assignment $assignment, $existing): string
    {
        try {
            $result = $context->api->getAssignmentWithOverrides($context->lmsCourseId(), $assignment->lms_assignment_id);
        } catch (\Throwable $e) {
            return 'deleted';
        }
        if ($result['type'] !== 'success') {
            return 'deleted';
        }
        $rubric_id = $result['message']['rubric_settings']['id'] ?? null;
        $has_rubric = $rubric_id || !empty($result['message']['rubric']);
        return $has_rubric && (string)$rubric_id !== (string)$existing->lms_rubric_id ? 'replaced' : 'deleted';
    }

    /**
     * One student's Canvas rubric assessment: [criterion id => ['points' => ..., 'comments' => ...]].
     * Criteria with nothing graded yet are left out.
     *
     * @param Assignment $assignment
     * @param int $user_id
     * @param array $definition
     * @param array $criterion_id_by_key
     * @return array
     */
    public function assessment(Assignment $assignment, int $user_id, array $definition, array $criterion_id_by_key): array
    {
        $assessment = [];
        $question_ids = array_values(array_unique(array_column($definition, 'question_id')));
        $breakdowns = DB::table('rubric_points_breakdowns')
            ->where('assignment_id', $assignment->id)
            ->where('user_id', $user_id)
            ->whereIn('question_id', $question_ids)
            ->get()
            ->keyBy('question_id');
        $overridden = DB::table('submission_score_overrides')
            ->where('assignment_id', $assignment->id)
            ->where('user_id', $user_id)
            ->whereIn('question_id', $question_ids)
            ->pluck('question_id')
            ->toArray();
        $assignment_questions = DB::table('assignment_question')
            ->join('questions', 'assignment_question.question_id', '=', 'questions.id')
            ->where('assignment_question.assignment_id', $assignment->id)
            ->whereIn('assignment_question.question_id', $question_ids)
            ->select('assignment_question.*', 'questions.rubric AS question_rubric')
            ->get()
            ->keyBy('question_id');
        foreach ($question_ids as $question_id) {
            $breakdown = $breakdowns[$question_id] ?? null;
            $assignment_question = $assignment_questions[$question_id] ?? null;
            if (!$breakdown || !$assignment_question || in_array($question_id, $overridden) || $breakdown->needs_review) {
                continue;
            }
            $rubric = DynamicRubric::decode(RubricHelper::assignmentQuestionRubric($assignment_question, $assignment_question->question_rubric));
            if (!$rubric) {
                continue;
            }
            $auto_graded_score = DB::table('submissions')
                ->where('assignment_id', $assignment->id)
                ->where('question_id', $question_id)
                ->where('user_id', $user_id)
                ->value('score');
            $cap = DynamicRubric::cap($assignment_question->points, $auto_graded_score);
            if (DynamicRubric::isDynamic($rubric)) {
                $criterion_id = $criterion_id_by_key["q$question_id"] ?? null;
                if (!$criterion_id) {
                    continue;
                }
                $applied_item_ids = array_map('strval', json_decode($breakdown->applied_item_ids ?? '[]', true) ?: []);
                $late_penalty_percent = DB::table('submission_files')
                    ->where('assignment_id', $assignment->id)
                    ->where('question_id', $question_id)
                    ->where('user_id', $user_id)
                    ->where('type', '<>', 'a')
                    ->value('applied_late_penalty');
                $score = DynamicRubric::score($rubric, $applied_item_ids, $breakdown->adjustment, $cap, $late_penalty_percent);
                $lines = [];
                foreach ($rubric['rubric_items'] as $item) {
                    if (isset($item['id']) && in_array((string)$item['id'], $applied_item_ids, true)) {
                        $lines[] = self::_itemPoints($rubric, $item) . ' ' . $item['title'];
                    }
                }
                if ((float)$breakdown->adjustment) {
                    $lines[] = self::_signedPoints((float)$breakdown->adjustment) . ' Adjustment';
                }
                if ((float)$late_penalty_percent) {
                    $lines[] = "Late penalty: {$late_penalty_percent}%";
                }
                $lines[] = "Rubric score: {$score['final']} / " . round($cap, 2);
                $assessment[$criterion_id] = ['points' => $score['final'], 'comments' => implode("\n", $lines)];
            } else {
                $criterion_id = $criterion_id_by_key["q$question_id"] ?? null;
                $items = json_decode($breakdown->points_breakdown, true)['rubric_items'] ?? [];
                $maxes = StaticRubricConverter::scaledMaxes($rubric, $cap);
                $lines = [];
                $feedback = [];
                $total = 0.0;
                $graded = false;
                foreach (array_values($items) as $item_index => $item) {
                    $title = $item['title'] ?? ($rubric['rubric_items'][$item_index]['title'] ?? 'Item ' . ($item_index + 1));
                    if (!isset($item['points']) || $item['points'] === '' || $item['points'] === null) {
                        continue;
                    }
                    $graded = true;
                    $points = round((float)$item['points'], 2);
                    $total += $points;
                    $lines[] = "$title: " . self::_number($points) . ' / ' . self::_number($maxes[$item_index] ?? 0);
                    foreach (['feedback', 'comment', 'comments'] as $feedback_key) {
                        if (!empty($item[$feedback_key]) && is_string($item[$feedback_key])) {
                            $feedback[] = "$title: {$item[$feedback_key]}";
                            break;
                        }
                    }
                }
                if (!$criterion_id || !$graded) {
                    continue;
                }
                $comments = implode("\n", $lines);
                if ($feedback) {
                    $comments .= "\nFeedback:\n" . implode("\n", $feedback);
                }
                $assessment[$criterion_id] = ['points' => round($total, 2), 'comments' => $comments];
            }
        }
        return $assessment;
    }

    /**
     * Whether checked items take points off full credit (DynamicRubric's "checked_items": "take_off") instead of
     * adding them.  Item points are stored as positive numbers either way.
     *
     * @param array $rubric
     * @return bool
     */
    private static function _takesOffPoints(array $rubric): bool
    {
        return ($rubric['checked_items'] ?? null) === 'take_off';
    }

    /**
     * An item's points as the student should read them: "+2" when checked items add points, "−2" when they take
     * points off.
     *
     * @param array $rubric
     * @param array $item
     * @return string
     */
    private static function _itemPoints(array $rubric, array $item): string
    {
        $points = (float)$item['points'];
        return self::_signedPoints(self::_takesOffPoints($rubric) ? -$points : $points);
    }

    /**
     * @param float|int|string $points
     * @return string 1.5, 3 (no trailing zeros)
     */
    private static function _number($points): string
    {
        return rtrim(rtrim(number_format((float)$points, 2, '.', ''), '0'), '.');
    }

    /**
     * @param float $points
     * @return string
     */
    private static function _signedPoints(float $points): string
    {
        $points = round($points, 2);
        return ($points >= 0 ? '+' : '−') . abs($points);
    }
}
