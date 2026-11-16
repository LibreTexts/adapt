<?php

namespace App;

use App\Exceptions\Handler;
use App\Jobs\ProcessCanvasAssignmentSync;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class LmsAPI extends Model
{


    /**
     * @param object $lti_registration
     * @param int $user_id
     * @param $course_id
     * @param $assignment_id
     * @param array $data
     * @return array
     * @throws Exception
     */
    public function updateAssignment(object $lti_registration, int $user_id, $course_id, $assignment_id, array $data): array
    {
        //Courses with the two-way sync on: rather than sending this partial update, sync the whole assignment
        //(shown, dates, points) once the caller's transaction commits.  See App\Services\Canvas.
        if ($assignment_id) {
            $adapt_assignment = DB::table('assignments')
                ->join('courses', 'assignments.course_id', '=', 'courses.id')
                ->where('courses.lms_course_id', (string)$course_id)
                ->where('courses.lms_sync_enabled', 1)
                ->where('assignments.lms_assignment_id', (string)$assignment_id)
                ->when(isset($lti_registration->school_id), function ($query) use ($lti_registration) {
                    $query->where('courses.school_id', $lti_registration->school_id);
                })
                ->select('assignments.id', 'assignments.course_id')
                ->first();
            if ($adapt_assignment) {
                ProcessCanvasAssignmentSync::dispatchIfSyncable($adapt_assignment->course_id, [$adapt_assignment->id]);
                $lms_message = new \stdClass();
                $lms_message->id = $assignment_id;
                return ['type' => 'success', 'message' => $lms_message];
            }
        }
        switch ($lti_registration->iss) {
            case('https://canvas.instructure.com'):
            case('https://canvas.libretexts.org'):
            case('https://staging-canvas.libretexts.org'):
                $canvasAPI = new CanvasAPI($lti_registration, $user_id);
                $response = $canvasAPI->updateAssignment($course_id, $assignment_id, $data);
                break;
            default:
                throw new Exception(" $lti_registration->iss is not set up to update assignments through the LMS API.");

        }
        return $response;
    }

    /**
     * @param object $lti_registration
     * @param int $user_id
     * @param $course_id
     * @param $assignment_id
     * @return array
     * @throws Exception
     */
    public function deleteAssignment(object $lti_registration, int $user_id, $course_id, $assignment_id): array
    {
        switch ($lti_registration->iss) {
            case('https://canvas.instructure.com'):
            case('https://canvas.libretexts.org'):
            case('https://staging-canvas.libretexts.org'):
                $canvasAPI = new CanvasAPI($lti_registration, $user_id);
                $response = $canvasAPI->deleteAssignment($course_id, $assignment_id);
                break;
            default:
                throw new Exception("$lti_registration->iss is not set up to delete assignments through the LMS API.");

        }
        return $response;
    }


    /**
     * Courses with the two-way sync on: a new Canvas assignment is created unpublished and without per-section or
     * per-student dates, so sync the course right away rather than waiting for the scheduled sync.  The callers
     * save the new Canvas id on the ADAPT assignment after this returns, so the sync waits for their transaction to
     * commit (and a few seconds, for callers not in a transaction).
     *
     * @param object $lti_registration
     * @param $lms_course_id
     * @return void
     */
    private function _syncNewCanvasAssignment(object $lti_registration, $lms_course_id): void
    {
        try {
            $course_id = DB::table('courses')
                ->where('lms_course_id', (string)$lms_course_id)
                ->where('lms_sync_enabled', 1)
                ->when(isset($lti_registration->school_id), function ($query) use ($lti_registration) {
                    $query->where('school_id', $lti_registration->school_id);
                })
                ->value('id');
            if ($course_id) {
                ProcessCanvasAssignmentSync::dispatchIfSyncable((int)$course_id, null, 5, 60);
            }
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
        }
    }

    /**
     * @param object $lti_registration
     * @param int $user_id
     * @param int $course_id
     * @param array $data
     * @return array
     * @throws Exception
     */
    public function createAssignment(object $lti_registration, int $user_id, int $course_id, array $data): array
    {
        switch ($lti_registration->iss) {
            case('https://canvas.instructure.com'):
            case('https://canvas.libretexts.org'):
            case('https://staging-canvas.libretexts.org'):
                $canvasAPI = new CanvasAPI($lti_registration, $user_id);
                $response = $canvasAPI->createAssignment($course_id, $data);
                if ($response['type'] === 'success') {
                    //a copy of ADAPT's: its first sync makes Canvas match ADAPT, whenever the sync is turned on
                    try {
                        if (isset($response['message']->id)) {
                            DB::table('canvas_created_by_adapt')->insertOrIgnore([
                                'lms_course_id' => (string)$course_id,
                                'lms_assignment_id' => (string)$response['message']->id,
                                'created_at' => now(),
                                'updated_at' => now()]);
                        }
                    } catch (Exception $e) {
                        (new Handler(app()))->report($e);
                    }
                    $this->_syncNewCanvasAssignment($lti_registration, $course_id);
                }
                break;
            default:
                throw new Exception("$lti_registration->iss is not set up to create assignments through the LMS API.");

        }
        return $response;
    }

    /**
     * @param object $lti_registration
     * @param int $user_id
     * @param $course_id
     * @return array
     * @throws Exception
     */
    public function getAssignments(object $lti_registration, int $user_id, $course_id): array
    {
        try {
            switch ($lti_registration->iss) {
                case('https://canvas.instructure.com'):
                case('https://canvas.libretexts.org'):
                case('https://staging-canvas.libretexts.org'):
                    $canvasAPI = new CanvasAPI($lti_registration, $user_id);
                    $response = $canvasAPI->getAssignments($course_id);
                    break;
                default:
                    throw new Exception("$lti_registration->iss is not set up to get assignments through the LMS API.");

            }
        } catch (Exception $e) {
            $response['type'] = 'error';
            $response['message'] = $e->getMessage();
            $h = new Handler(app());
            $h->report($e);
        }
        return $response;

    }

    /**
     * @param string $iss
     * @param $course_id
     * @return string
     * @throws Exception
     */
    public function getCourseUrl(string $iss, $course_id): string
    {
        switch ($iss) {
            case('https://canvas.instructure.com'):
            case('https://canvas.libretexts.org'):
            case('https://staging-canvas.libretexts.org'):
                $url = "$iss/courses/$course_id";
                break;
            default:
                throw new Exception("$iss is not set up to get a course URL through the LMS API.");

        }
        return $url;

    }

    /**
     * @throws Exception
     */
    public function getCourse(object $lti_registration, int $user_id, $course_id): array
    {
        try {
            switch ($lti_registration->iss) {
                case('https://canvas.instructure.com'):
                case('https://canvas.libretexts.org'):
                case('https://staging-canvas.libretexts.org'):
                    $canvasAPI = new CanvasAPI($lti_registration, $user_id);
                    $response = $canvasAPI->getCourse($course_id);
                    break;
                default:
                    throw new Exception("$lti_registration->iss is not set up to get a course through the LMS API.");

            }
            if ($response['type'] === 'success') {
                $response['course'] = $response['message'];
            }
        } catch (Exception $e) {
            $response['type'] = 'error';
            $response['message'] = $e->getMessage();
            $h = new Handler(app());
            $h->report($e);
        }
        return $response;
    }


    /**
     * @throws Exception
     */
    public function getCourses(object $lti_registration, int $user_id): array
    {
        try {
            switch ($lti_registration->iss) {
                case('https://canvas.instructure.com'):
                case('https://canvas.libretexts.org'):
                case('https://staging-canvas.libretexts.org'):
                    $canvasAPI = new CanvasAPI($lti_registration, $user_id);
                    $response = $canvasAPI->getCourses();
                    if ($response['type'] === 'success') {
                        $courses = $response['message'];
                        $message = [];
                        foreach ($courses as $course) {
                            if (property_exists($course, 'access_restricted_by_date') && $course->access_restricted_by_date) {
                                continue;
                            } else {
                                $message[] = $course;
                            }
                        }
                        $response['message'] = $message;
                    }
                    break;
                default:
                    throw new Exception("$lti_registration->iss is not set up to create courses through the LMS API.");

            }
            if ($response['type'] === 'success') {
                $response['courses'] = $response['message'];
            }
        } catch (Exception $e) {
            $response['type'] = 'error';
            $response['message'] = $e->getMessage();
            $h = new Handler(app());
            $h->report($e);
        }
        return $response;
    }

}
