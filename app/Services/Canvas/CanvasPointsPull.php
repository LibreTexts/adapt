<?php

namespace App\Services\Canvas;

use App\Assignment;
use Illuminate\Support\Facades\DB;

/**
 * Points changed in Canvas, copied to ADAPT, when that can be done without guessing or quietly changing grades:
 *   - "question weight" assignments, while not open (ADAPT's own form has the same rule): ADAPT's total becomes Canvas's points, and every question's points and every
 *     score are scaled by the same factor, exactly as when the instructor changes the total in ADAPT
 *     (Assignment::scaleColumnsWithNewTotalPoints), so each student's percentage stays the same.
 *   - "number of points" assignments (and randomized ones): only before any student has submitted.  Every question's
 *     points are scaled by the same factor; the largest question takes the rounding, so they add up to exactly
 *     Canvas's points.
 *   - Alpha assignments with Beta copies: only "number of points" ones, before any student has submitted in the
 *     Alpha or any Beta copy (ADAPT's own rules); the Beta copies get the same points, and synced Beta courses send
 *     them to their Canvas courses.  Beta assignments never: their points come from the Alpha.
 *   - external assignments: only whole numbers (ADAPT stores whole points for these), and only before students
 *     have scores.
 * Otherwise ADAPT keeps its points and they're sent back to Canvas, with a note saying why.
 */
class CanvasPointsPull
{
    /**
     * Why Canvas's points can't be copied to ADAPT, or null if they can.
     *
     * @param Assignment $assignment
     * @param float|null $canvas_points
     * @return string|null
     */
    public static function refusalReason(Assignment $assignment, ?float $canvas_points): ?string
    {
        if ($canvas_points === null || $canvas_points <= 0) {
            return "Canvas's points must be more than 0, so ADAPT kept its points.";
        }
        if ($assignment->formative) {
            return 'This is a formative assignment, which has no points in ADAPT.';
        }
        //ADAPT's own rules (AssignmentSyncQuestionPolicy): a Beta assignment's points are the Alpha's; an Alpha
        //assignment's points are the Beta courses' too, so they're changed in ADAPT, where those rules are checked
        if ($assignment->isBetaAssignment()) {
            return "This is a Beta assignment: its points come from its Alpha assignment, so they can't be changed in this course (in ADAPT or Canvas). ADAPT kept its points.";
        }
        if ($assignment->course->alpha && count($assignment->addBetaAssignmentIds()) > 1) {
            //an Alpha assignment with Beta copies: ADAPT's own rules for editing it (AssignmentController::update,
            //AssignmentSyncQuestionPolicy::update), then the usual ones below; accepting changes the copies too
            if ($assignment->source === 'x' || $assignment->points_per_question === 'question weight') {
                return "This is an Alpha assignment with Beta copies in other courses, and ADAPT doesn't allow its total points to change then (in ADAPT or Canvas). ADAPT kept its points.";
            }
            if ($assignment->hasNonFakeStudentFileOrQuestionSubmissions($assignment->addBetaAssignmentIds())) {
                return "This is an Alpha assignment, and students have already submitted in it or in one of its Beta copies in other courses. ADAPT doesn't allow points to change after that (in ADAPT or Canvas), since it would change their scores. ADAPT kept its points.";
            }
        }
        if ($assignment->source === 'x') {
            if (abs($canvas_points - round($canvas_points)) > 0.00001) {
                return 'External assignments in ADAPT need whole-number points, so ADAPT kept its points.';
            }
            return self::_hasStudentScores($assignment)
                ? "Students already have scores for this assignment, and changing its points would change those scores. ADAPT kept its points."
                : null;
        }
        if ($assignment->points_per_question === 'question weight') {
            if ((float)$assignment->total_points <= 0) {
                return "This assignment doesn't have a total in ADAPT yet, so ADAPT kept its points.";
            }
            //same rule as ADAPT's own Properties form (IsNotOpenOrNoSubmissions)
            return self::isOpenNow($assignment)
                ? "This assignment is open, so its total points can't be changed until it closes (or until its \"available on\" date is moved later in ADAPT). ADAPT kept its points."
                : null;
        }
        if ($assignment->hasNonFakeStudentFileOrQuestionSubmissions()) {
            //ADAPT's own rule too (AssignmentSyncQuestionPolicy::update): no point changes once students have submitted
            return "Students have already submitted, and with \"Number of points\" ADAPT doesn't allow points to change after that (in ADAPT or Canvas), since it would change their scores. ADAPT kept its points.";
        }
        if (self::_currentQuestionTotal($assignment) <= 0) {
            return "This assignment doesn't have any questions with points in ADAPT yet, so ADAPT kept its points.";
        }
        $number = (int)$assignment->number_of_randomized_assessments;
        if ($number && abs(round($canvas_points / $number, 2) * $number - $canvas_points) > 0.00001) {
            return "Each student gets $number randomly chosen questions, and $canvas_points points can't be split evenly between them, so ADAPT kept its points.";
        }
        return null;
    }

    /**
     * True if any of the assignment's "assign to"s is available now and not yet due (times are stored in UTC).
     *
     * @param Assignment $assignment
     * @return bool
     */
    public static function isOpenNow(Assignment $assignment): bool
    {
        $now = now('UTC')->toDateTimeString();
        return DB::table('assign_to_timings')
            ->where('assignment_id', $assignment->id)
            ->where('available_from', '<', $now)
            ->where('due', '>', $now)
            ->exists();
    }

    /**
     * Copies Canvas's points to ADAPT.  Call refusalReason() first.
     *
     * @param Assignment $assignment
     * @param float $canvas_points
     * @return void
     */
    public static function apply(Assignment $assignment, float $canvas_points): void
    {
        $canvas_points = round($canvas_points, 2);
        if ($assignment->source === 'x') {
            DB::table('assignments')->where('id', $assignment->id)->update(['external_source_points' => (int)round($canvas_points), 'updated_at' => now()]);
            return;
        }
        if ($assignment->points_per_question === 'question weight') {
            //the same as changing the total in ADAPT's assignment form: questions and scores are scaled together
            $assignment->scaleColumnsWithNewTotalPoints($canvas_points);
            DB::table('assignments')->where('id', $assignment->id)->update(['total_points' => $canvas_points, 'updated_at' => now()]);
            return;
        }
        $old_total = self::_currentQuestionTotal($assignment);
        $factor = $canvas_points / $old_total;
        if ($assignment->number_of_randomized_assessments) {
            //randomized: the total is the points per question times the number of questions each student gets
            DB::table('assignments')->where('id', $assignment->id)->update([
                'default_points_per_question' => round($assignment->default_points_per_question * $factor, 2),
                'updated_at' => now()]);
        }
        $question_points = DB::table('assignment_question')
            ->where('assignment_id', $assignment->id)
            ->orderBy('points', 'desc')
            ->orderBy('id')
            ->get(['id', 'points']);
        $new_points = [];
        foreach ($question_points as $question) {
            $new_points[$question->id] = round((float)$question->points * $factor, 4);
        }
        if (!$assignment->number_of_randomized_assessments && $new_points) {
            //the largest question takes the rounding, so the questions add up to exactly Canvas's points
            $largest_id = $question_points->first()->id;
            $new_points[$largest_id] = round($new_points[$largest_id] + $canvas_points - array_sum($new_points), 4);
        }
        foreach ($new_points as $id => $points) {
            DB::table('assignment_question')->where('id', $id)->update(['points' => $points]);
        }
        //an Alpha assignment's Beta copies get the same points, as when the Alpha instructor edits them in ADAPT
        $assignment_ids = $assignment->course->alpha ? $assignment->addBetaAssignmentIds() : [$assignment->id];
        $beta_ids = array_values(array_diff($assignment_ids, [$assignment->id]));
        if ($beta_ids) {
            $question_by_row = DB::table('assignment_question')->whereIn('id', array_keys($new_points))->pluck('question_id', 'id');
            foreach ($new_points as $id => $points) {
                DB::table('assignment_question')
                    ->whereIn('assignment_id', $beta_ids)
                    ->where('question_id', $question_by_row[$id])
                    ->update(['points' => $points]);
            }
            if ($assignment->number_of_randomized_assessments) {
                DB::table('assignments')->whereIn('id', $beta_ids)->update([
                    'default_points_per_question' => round($assignment->default_points_per_question * $factor, 2),
                    'updated_at' => now()]);
            }
        }
        //only test (fake) students can have scores here; keep them in line with the new points
        foreach (['submissions', 'submission_files', 'scores'] as $table) {
            DB::table($table)
                ->whereIn('assignment_id', $assignment_ids)
                ->whereNotNull('score')
                ->update(['score' => DB::raw('score * ' . (float)$factor)]);
        }
        //each synced Beta course (its Recent changes shows the points going to its Canvas course) sends the new points to its own Canvas course
        foreach (DB::table('assignments')->whereIn('id', $beta_ids)->pluck('course_id')->unique() as $beta_course_id) {
            \App\Jobs\ProcessCanvasAssignmentSync::dispatchIfSyncable((int)$beta_course_id,
                DB::table('assignments')->whereIn('id', $beta_ids)->where('course_id', $beta_course_id)->pluck('id')->toArray());
        }
    }

    /**
     * The question points before any randomized multiplier.
     *
     * @param Assignment $assignment
     * @return float
     */
    private static function _currentQuestionTotal(Assignment $assignment): float
    {
        if ($assignment->number_of_randomized_assessments) {
            return (float)$assignment->default_points_per_question * $assignment->number_of_randomized_assessments;
        }
        return (float)DB::table('assignment_question')->where('assignment_id', $assignment->id)->sum('points');
    }

    /**
     * @param Assignment $assignment
     * @return bool
     */
    private static function _hasStudentScores(Assignment $assignment): bool
    {
        return DB::table('scores')
            ->join('users', 'scores.user_id', '=', 'users.id')
            ->where('scores.assignment_id', $assignment->id)
            ->where('users.fake_student', 0)
            ->where('users.role', 3)
            ->exists();
    }
}
