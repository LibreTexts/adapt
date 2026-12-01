<?php

namespace App\Helpers;

use App\Assignment;
use Illuminate\Support\Facades\DB;

/**
 * Secondary Approval ("Can Submit Work") is set on the assignment and applies to the kinds of
 * questions chosen there (submitted_work_question_types). A per-question override
 * (assignment_question.can_submit_work_override) can switch any question on or off, but only
 * while the assignment itself allows submitted work.
 */
class SubmittedWorkScope
{
    const AUTO_GRADED = 'auto_graded';
    const OPEN_ENDED = 'open_ended';
    const AUTO_GRADED_AND_OPEN_ENDED = 'auto_graded_and_open_ended';
    const QUESTION_TYPES = [self::AUTO_GRADED, self::OPEN_ENDED, self::AUTO_GRADED_AND_OPEN_ENDED];

    /**
     * @param string|null $technology the question's technology ('text' means no auto-graded part)
     * @param mixed $open_ended_submission_type from assignment_question
     * @return string one of QUESTION_TYPES
     */
    public static function questionType(?string $technology, $open_ended_submission_type): string
    {
        $has_auto_graded = $technology !== null && $technology !== 'text';
        $has_open_ended = !in_array($open_ended_submission_type, [null, '', '0', 0, 'none'], true);
        if ($has_auto_graded && $has_open_ended) {
            return self::AUTO_GRADED_AND_OPEN_ENDED;
        }
        return $has_auto_graded ? self::AUTO_GRADED : self::OPEN_ENDED;
    }

    /**
     * @param Assignment|object $assignment
     * @return array the question types Submit Work applies to (all of them when not set)
     */
    public static function assignmentQuestionTypes($assignment): array
    {
        $types = $assignment->submitted_work_question_types ?? null;
        if (is_string($types)) {
            $types = json_decode($types, true);
        }
        return is_array($types) ? array_values(array_intersect(self::QUESTION_TYPES, $types)) : self::QUESTION_TYPES;
    }

    /**
     * @param Assignment|object $assignment
     * @param string|null $technology
     * @param mixed $open_ended_submission_type
     * @param int|null $override assignment_question.can_submit_work_override
     * @return bool
     */
    public static function questionCanSubmitWork($assignment, ?string $technology, $open_ended_submission_type, $override): bool
    {
        if (!$assignment->can_submit_work) {
            return false;
        }
        if ($override !== null) {
            return (bool)$override;
        }
        return in_array(self::questionType($technology, $open_ended_submission_type), self::assignmentQuestionTypes($assignment));
    }

    /**
     * Looks up the question and its assignment_question row.
     *
     * @param Assignment $assignment
     * @param int $question_id
     * @return bool
     */
    public static function forQuestion(Assignment $assignment, int $question_id): bool
    {
        if (!$assignment->can_submit_work) {
            return false;
        }
        $assignment_question = DB::table('assignment_question')
            ->join('questions', 'assignment_question.question_id', '=', 'questions.id')
            ->where('assignment_question.assignment_id', $assignment->id)
            ->where('assignment_question.question_id', $question_id)
            ->select('questions.technology',
                'assignment_question.open_ended_submission_type',
                'assignment_question.can_submit_work_override')
            ->first();
        if (!$assignment_question) {
            return false;
        }
        return self::questionCanSubmitWork($assignment,
            $assignment_question->technology,
            $assignment_question->open_ended_submission_type,
            $assignment_question->can_submit_work_override);
    }
}
