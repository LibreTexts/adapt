<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Grade Tracking: one row for each score a person changes. Record it in the same transaction as the change, so
 * the log can't say a score changed when it didn't.
 */
class GradeLog extends Model
{
    //how a score was changed
    const OPEN_GRADER_AUTO_GRADED = 'open_grader_auto_graded';
    const OPEN_GRADER_OPEN_ENDED = 'open_grader_open_ended';
    const QUESTION_OVERRIDE = 'question_override';
    const QUESTION_OVERRIDE_REMOVED = 'question_override_removed';
    const REGRADER_AUTO_GRADED = 'regrader_auto_graded';
    const REGRADER_OPEN_ENDED = 'regrader_open_ended';
    const TOTAL_OVERRIDE = 'total_override';
    const TOTAL_UPLOAD = 'total_upload';
    const RUBRIC_CHANGE = 'rubric_change';

    const METHOD_LABELS = [
        self::OPEN_GRADER_AUTO_GRADED => 'Open Grader (auto-graded)',
        self::OPEN_GRADER_OPEN_ENDED => 'Open Grader (open-ended)',
        self::QUESTION_OVERRIDE => 'Gradebook question override',
        self::QUESTION_OVERRIDE_REMOVED => 'Gradebook override removed',
        self::REGRADER_AUTO_GRADED => 'Regrader (auto-graded)',
        self::REGRADER_OPEN_ENDED => 'Regrader (open-ended)',
        self::TOTAL_OVERRIDE => 'Assignment total override',
        self::TOTAL_UPLOAD => 'Assignment total upload',
        self::RUBRIC_CHANGE => 'Rubric change',
    ];

    protected $guarded = [];

    /**
     * Logs a score change, if the score actually changed. A null score means there wasn't one.
     *
     * @param Assignment|int $assignment
     * @param int|null $question_id null for the assignment's total score
     * @param int $student_user_id
     * @param string $method one of the constants
     * @param mixed $old_score
     * @param mixed $new_score
     * @param int|null $changed_by_user_id defaults to whoever is signed in
     */
    public static function record($assignment,
                                  ?int $question_id,
                                  int $student_user_id,
                                  string $method,
                                  $old_score,
                                  $new_score,
                                  ?int $changed_by_user_id = null): void
    {
        $old_score = self::normalize($old_score);
        $new_score = self::normalize($new_score);
        if ($old_score === $new_score) {
            return;
        }
        if (!$assignment instanceof Assignment) {
            $assignment = Assignment::find($assignment);
        }
        if (!$assignment) {
            return;
        }
        $now = now();
        DB::table('grade_logs')->insert([
            'course_id' => $assignment->course_id,
            'assignment_id' => $assignment->id,
            'question_id' => $question_id,
            'student_user_id' => $student_user_id,
            'changed_by_user_id' => $changed_by_user_id ?? (Auth::id() ?: null),
            'method' => $method,
            'old_score' => $old_score,
            'new_score' => $new_score,
            'created_at' => $now,
            'updated_at' => $now]);
    }

    /**
     * Scores to two decimals as strings ('8.50'), so 8.5 and '8.50' count as the same; blanks as null.
     */
    private static function normalize($score): ?string
    {
        if ($score === null || $score === '' || !is_numeric($score)) {
            return null;
        }
        return number_format(round((float)$score, 2), 2, '.', '');
    }
}
