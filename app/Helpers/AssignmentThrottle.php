<?php

namespace App\Helpers;

use App\Assignment;
use App\User;
use Illuminate\Support\Facades\DB;

/**
 * Threaded assignments: students work through the questions in order.
 *
 * Throttled Progress: a student can't see a question until the ones before it are done.
 * Throttled Submissions: they can see every question but can't submit one until the ones before it are done.
 *
 * "Done" depends on the mode:
 *   Mode A (throttle_requires_correct = 0): the question has been submitted (auto-graded or open-ended). Questions
 *   with nothing to submit (no auto-graded part, and an open-ended type of "no submission") don't hold anyone up.
 *   Mode B (throttle_requires_correct = 1): auto-graded questions must be fully correct, or have no attempts left
 *   (or the student gave up or was shown the solution). Questions with no auto-graded part don't hold anyone up.
 *
 * Order is the assignment's order, limited to a student's own questions when questions are randomly sampled.
 * Only students (including Student View and instructors logged in as a student) are throttled.
 */
class AssignmentThrottle
{
    const PROGRESS = 'progress';
    const SUBMISSIONS = 'submissions';

    const ASSESSMENT_TYPES = ['real time', 'delayed', 'learning tree'];
    //students have to see whether they're right for a correct answer to be required
    const CORRECT_ASSESSMENT_TYPES = ['real time', 'learning tree'];

    //question types graded by people, not automatically
    const NOT_AUTO_GRADED_QTI_TYPES = ['discuss_it', 'forge'];
    //open-ended types that ask students for nothing
    const NO_SUBMISSION_OPEN_ENDED_TYPES = [null, '', '0', 0, 'no submission, manual grading'];

    public static function appliesTo(Assignment $assignment, ?User $user): bool
    {
        return $user
            && (int)$user->role === 3
            && in_array($assignment->throttle, [self::PROGRESS, self::SUBMISSIONS])
            && in_array($assignment->assessment_type, self::ASSESSMENT_TYPES)
            && !$assignment->formative
            && !$assignment->course->formative;
    }

    public static function requiresCorrect(Assignment $assignment): bool
    {
        return (bool)$assignment->throttle_requires_correct
            && in_array($assignment->assessment_type, self::CORRECT_ASSESSMENT_TYPES);
    }

    /**
     * Each of the student's questions, in order, keyed by question id (and by the id of its accessible version, for
     * students who get one): its number, whether it's done, and whether it's locked and by which question.
     *
     * @return array question_id => ['number' => int, 'done' => bool, 'locked' => bool, 'blocked_by' => ?int]
     */
    public static function states(Assignment $assignment, User $user): array
    {
        $questions = DB::table('assignment_question')
            ->join('questions', 'assignment_question.question_id', '=', 'questions.id')
            ->where('assignment_question.assignment_id', $assignment->id)
            ->orderBy('assignment_question.order')
            ->select('assignment_question.question_id',
                'assignment_question.points',
                'assignment_question.open_ended_submission_type',
                'questions.technology',
                'questions.qti_json_type',
                'questions.a11y_auto_graded_question_id')
            ->get();
        if ($assignment->number_of_randomized_assessments) {
            $chosen = DB::table('randomized_assignment_questions')
                ->where('assignment_id', $assignment->id)
                ->where('user_id', $user->id)
                ->pluck('question_id')
                ->all();
            if ($chosen) {
                $questions = $questions->filter(function ($question) use ($chosen) {
                    return in_array($question->question_id, $chosen);
                })->values();
            }
        }

        $submissions = DB::table('submissions')
            ->where('assignment_id', $assignment->id)
            ->where('user_id', $user->id)
            ->get()
            ->keyBy('question_id');
        $file_question_ids = DB::table('submission_files')
            ->where('assignment_id', $assignment->id)
            ->where('user_id', $user->id)
            ->where('type', '<>', 'a')
            ->pluck('question_id')
            ->flip();
        $gave_up_question_ids = DB::table('can_give_ups')
            ->where('assignment_id', $assignment->id)
            ->where('user_id', $user->id)
            ->where('status', 'gave up')
            ->pluck('question_id')
            ->flip();

        $requires_correct = self::requiresCorrect($assignment);
        $states = [];
        $blocked_by = null;
        foreach ($questions->values() as $index => $question) {
            $number = $index + 1;
            $ids = array_filter([$question->question_id, $question->a11y_auto_graded_question_id]);
            $submission = null;
            $has_file = false;
            $gave_up = false;
            foreach ($ids as $id) {
                $submission = $submission ?: ($submissions[$id] ?? null);
                $has_file = $has_file || isset($file_question_ids[$id]);
                $gave_up = $gave_up || isset($gave_up_question_ids[$id]);
            }
            if ($requires_correct) {
                $gates = self::isAutoGraded($question);
                $done = !$gates || $gave_up || ($submission && (
                            (float)$submission->score >= (float)$question->points - 0.0001
                            || $submission->answered_correctly_at_least_once
                            || $submission->show_solution
                            || self::outOfAttempts($assignment, (int)$submission->submission_count)));
            } else {
                //a question students can't submit can't be finished, so it mustn't lock the rest
                $gates = self::takesSubmission($question);
                $done = !$gates || $submission || $has_file;
            }
            $state = ['number' => $number,
                'done' => (bool)$done,
                'locked' => $blocked_by !== null,
                'blocked_by' => $blocked_by];
            foreach ($ids as $id) {
                $states[$id] = $state;
            }
            if ($blocked_by === null && $gates && !$done) {
                $blocked_by = $number;
            }
        }
        return $states;
    }

    /**
     * What the student's page needs: the throttle and each question's lock, with the reason to show. Null when the
     * assignment isn't throttled for this user.
     *
     * @return array|null ['throttle' => ['type', 'requires_correct'], 'states' => [question_id => [...]]]
     */
    public static function forStudentPage(Assignment $assignment, ?User $user): ?array
    {
        if (!self::appliesTo($assignment, $user)) {
            return null;
        }
        $hides_locked = $assignment->throttle === self::PROGRESS;
        $states = [];
        foreach (self::states($assignment, $user) as $question_id => $state) {
            $states[$question_id] = ['locked' => $state['locked'],
                'hidden' => $state['locked'] && $hides_locked,
                'done' => $state['done'],
                'blocked_by' => $state['blocked_by'],
                'message' => $state['locked']
                    ? self::lockedMessage($assignment, $state['blocked_by'], $hides_locked ? 'view' : 'submit')
                    : null];
        }
        return ['throttle' => ['type' => $assignment->throttle, 'requires_correct' => self::requiresCorrect($assignment)],
            'states' => $states];
    }

    /**
     * Why the student can't submit this question yet, or null if they can.
     */
    public static function submissionBlockedMessage(Assignment $assignment, User $user, int $question_id): ?string
    {
        if (!self::appliesTo($assignment, $user)) {
            return null;
        }
        $state = self::states($assignment, $user)[$question_id] ?? null;
        if (!$state || !$state['locked']) {
            return null;
        }
        return self::lockedMessage($assignment, $state['blocked_by'], 'submit');
    }

    /**
     * Whether the student can see this question yet (Throttled Progress only hides questions).
     */
    public static function canView(Assignment $assignment, User $user, int $question_id): bool
    {
        if (!self::appliesTo($assignment, $user) || $assignment->throttle !== self::PROGRESS) {
            return true;
        }
        $state = self::states($assignment, $user)[$question_id] ?? null;
        return !$state || !$state['locked'];
    }

    public static function lockedMessage(Assignment $assignment, int $blocked_by, string $action): string
    {
        $before = $action === 'submit' ? 'before you can submit this one' : 'to open this one';
        return self::requiresCorrect($assignment)
            ? "Please get Question $blocked_by right (or use all of its attempts) $before.  Questions in this assignment are done in order."
            : "Please submit Question $blocked_by $before.  Questions in this assignment are done in order.";
    }

    private static function isAutoGraded($question): bool
    {
        return $question->technology !== 'text'
            && !in_array($question->qti_json_type, self::NOT_AUTO_GRADED_QTI_TYPES);
    }

    private static function takesSubmission($question): bool
    {
        return self::isAutoGraded($question)
            || !in_array($question->open_ended_submission_type, self::NO_SUBMISSION_OPEN_ENDED_TYPES, true);
    }

    private static function outOfAttempts(Assignment $assignment, int $submission_count): bool
    {
        return $assignment->number_of_allowed_attempts !== null
            && $assignment->number_of_allowed_attempts !== 'unlimited'
            && $submission_count >= (int)$assignment->number_of_allowed_attempts;
    }
}
