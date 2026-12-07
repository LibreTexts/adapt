<?php

namespace App\Http\Controllers;

use App\Exceptions\Handler;
use App\Question;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Scribbling: students draw their answer, which is saved as a PNG file submission.
 */
class ScribbleController extends Controller
{
    const MAX_BACKGROUND_BYTES = 10000000;

    /**
     * The image a Scribbling question's students draw on, as a data URL. It is sent from ADAPT itself rather than as a
     * link to S3 so that the drawing, image included, can be saved as a PNG in the browser.
     *
     * @param Request $request
     * @param Question $question
     * @return array
     * @throws Exception
     */
    public function background(Request $request, Question $question): array
    {
        $response['type'] = 'error';
        if (!$question->isScribble()) {
            $response['message'] = 'This is not a Scribbling question.';
            return $response;
        }
        if (!$this->_canSeeQuestion($request->user(), $question)) {
            $response['message'] = 'You are not allowed to see the image for this question.';
            return $response;
        }
        try {
            $qti_array = json_decode($question->qti_json, true);
            $s3_key = $qti_array['backgroundImageS3Key'] ?? null;
            if (($qti_array['canvas'] ?? null) !== 'image' || !$s3_key) {
                $response['type'] = 'success';
                $response['data_url'] = null;
                return $response;
            }
            if (!Storage::disk('s3')->exists($s3_key)) {
                $response['message'] = 'The image for this question could not be found.  Please let your instructor know.';
                return $response;
            }
            $contents = Storage::disk('s3')->get($s3_key);
            if (strlen($contents) > self::MAX_BACKGROUND_BYTES) {
                $response['message'] = 'The image for this question is too large to draw on.';
                return $response;
            }
            $mime_type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
            if (!in_array($mime_type, ['image/png', 'image/jpeg', 'image/gif'])) {
                $response['message'] = 'The image for this question is not a PNG, JPEG or GIF.';
                return $response;
            }
            $response['type'] = 'success';
            $response['data_url'] = "data:$mime_type;base64," . base64_encode($contents);
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = 'There was an error getting the image to draw on.  Please try again or contact us for assistance.';
        }
        return $response;
    }

    /**
     * Instructors and question editors can see any Scribbling question's image (as they can the question itself);
     * students only those in an assignment of a course they are enrolled in.
     */
    private function _canSeeQuestion($user, Question $question): bool
    {
        if (in_array((int)$user->role, [2, 5])) {
            return true;
        }
        if ((int)$user->role === 4) {
            // graders: the question is in an assignment of a course where they grade a section
            return DB::table('assignment_question')
                ->join('assignments', 'assignment_question.assignment_id', '=', 'assignments.id')
                ->join('sections', 'sections.course_id', '=', 'assignments.course_id')
                ->join('graders', 'graders.section_id', '=', 'sections.id')
                ->where('assignment_question.question_id', $question->id)
                ->where('graders.user_id', $user->id)
                ->exists();
        }
        if ((int)$user->role !== 3) {
            return false;
        }
        return DB::table('assignment_question')
            ->join('assignments', 'assignment_question.assignment_id', '=', 'assignments.id')
            ->join('enrollments', 'enrollments.course_id', '=', 'assignments.course_id')
            ->where('assignment_question.question_id', $question->id)
            ->where('enrollments.user_id', $user->id)
            ->exists();
    }
}
