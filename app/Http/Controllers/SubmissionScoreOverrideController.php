<?php

namespace App\Http\Controllers;

use App\GradeLog;
use App\Assignment;
use App\Exceptions\Handler;
use App\Http\Requests\SubmissionScoreOverrideRequest;
use App\Question;
use App\Score;
use App\SubmissionScoreOverride;
use App\User;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class SubmissionScoreOverrideController extends Controller
{
    /**
     * @param SubmissionScoreOverrideRequest $request
     * @param SubmissionScoreOverride $submissionScoreOverride
     * @param Score $score
     * @return array
     * @throws Exception
     */
    public function update(SubmissionScoreOverrideRequest $request,
                           SubmissionScoreOverride        $submissionScoreOverride,
                           Score                          $score): array
    {
        $response['type'] = 'error';
        $assignment_id = $request->assignment_id;
        $question_id = $request->question_id;
        $student_user_id = $request->student_user_id;
        $authorized = Gate::inspect('update', [$submissionScoreOverride, $assignment_id, $student_user_id]);

        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        try {
            DB::beginTransaction();
            $data = $request->validated();
            $submission = DB::table('submissions')
                ->where('assignment_id', $assignment_id)
                ->where('user_id', $student_user_id)
                ->where('question_id', $question_id)
                ->first();
            $submission_file = DB::table('submission_files')
                ->where('assignment_id', $assignment_id)
                ->where('user_id', $student_user_id)
                ->where('question_id', $question_id)
                ->first();
            $original_score = 0;
            $original_score+= $submission ? $submission->score : 0;
            $original_score += $submission_file ? $submission_file->score : 0;
            //Grade Tracking: the question's score before this, which is the override if there is one
            $existing_override_score = $submissionScoreOverride->where('assignment_id', $assignment_id)
                ->where('question_id', $question_id)
                ->where('user_id', $student_user_id)
                ->value('score');
            $score_before = $existing_override_score !== null ? $existing_override_score : $original_score;
            $removes_override = floatval($original_score) === floatval($data['score']);
            GradeLog::record((int)$assignment_id, (int)$question_id, (int)$student_user_id,
                $removes_override && $existing_override_score !== null ? GradeLog::QUESTION_OVERRIDE_REMOVED : GradeLog::QUESTION_OVERRIDE,
                $score_before, $data['score']);
            floatval($original_score) === floatval($data['score'])
                ? $submissionScoreOverride->where('assignment_id', $assignment_id)
                ->where('question_id', $question_id)
                ->where('user_id', $student_user_id)
                ->delete()
                : $submissionScoreOverride->updateOrCreate(
                    ['assignment_id' => $assignment_id,
                        'question_id' => $question_id,
                        'user_id' => $student_user_id],
                    ['score' => $data['score'],
                        'entered_by_user_id' => Auth::user()->id] //who entered it (user_id is the student)
                );

            $score->updateAssignmentScore($student_user_id, $assignment_id, true);
            $response['message'] = "The score for $request->first_last on question $request->question_title has been updated.";
            $response['type'] = 'success';
            DB::commit();
        } catch (Exception $e) {
            DB::rollback();
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error overriding this score.  Please try again or contact us for assistance.";
        }
        return $response;

    }

    /**
     * Removes a student's override for a question, so their own score (for example, their rubric score) counts again.
     *
     * @param Assignment $assignment
     * @param Question $question
     * @param User $studentUser
     * @param SubmissionScoreOverride $submissionScoreOverride
     * @param Score $score
     * @return array
     * @throws Exception
     */
    public function destroy(Assignment              $assignment,
                            Question                $question,
                            User                    $studentUser,
                            SubmissionScoreOverride $submissionScoreOverride,
                            Score                   $score): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('update', [$submissionScoreOverride, $assignment->id, $studentUser->id]);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        try {
            DB::beginTransaction();
            $existing_override_score = $submissionScoreOverride->where('assignment_id', $assignment->id)
                ->where('question_id', $question->id)
                ->where('user_id', $studentUser->id)
                ->value('score');
            if ($existing_override_score !== null) {
                //Grade Tracking: back to the student's own score for the question
                $own_score = (float)DB::table('submissions')
                        ->where('assignment_id', $assignment->id)
                        ->where('question_id', $question->id)
                        ->where('user_id', $studentUser->id)
                        ->value('score')
                    + (float)DB::table('submission_files')
                        ->where('assignment_id', $assignment->id)
                        ->where('question_id', $question->id)
                        ->where('user_id', $studentUser->id)
                        ->value('score');
                GradeLog::record($assignment, $question->id, $studentUser->id, GradeLog::QUESTION_OVERRIDE_REMOVED,
                    $existing_override_score, $own_score);
            }
            $submissionScoreOverride->where('assignment_id', $assignment->id)
                ->where('question_id', $question->id)
                ->where('user_id', $studentUser->id)
                ->delete();
            $score->updateAssignmentScore($studentUser->id, $assignment->id, true);
            DB::commit();
            $response['type'] = 'success';
            $response['message'] = "The override for $studentUser->first_name $studentUser->last_name has been removed.";
        } catch (Exception $e) {
            DB::rollback();
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error removing this override.  Please try again or contact us for assistance.";
        }
        return $response;
    }
}
