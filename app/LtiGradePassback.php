<?php

namespace App;

use App\Services\Canvas\CanvasPreregistration;

use App\Custom\LTIDatabase;
use App\Exceptions\Handler;
use App\Jobs\ProcessCanvasRubricPassback;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Overrides\IMSGlobal\LTI;

class LtiGradePassback extends Model
{
    protected $guarded = [];

    /** a score kept back from the LMS until scores are released in ADAPT (heldUntilReleased) */
    const HELD = 'held';

    function initPassBackByUserIdAndAssignmentId($score_to_passback, $ltiLaunch)
    {

        try {
            if (!$ltiLaunch) {
                throw new Exception ('LTILaunch was empty; cannot pass back grade.');
            }
            $launch_id = $ltiLaunch->launch_id;
            $user_id = $ltiLaunch->user_id;
            $assignment_id = $ltiLaunch->assignment_id;
            if (!User::find($user_id)->is_fake_student) {
                $this->updateOrCreate(['user_id' => $user_id, 'assignment_id' => $assignment_id],
                    [
                        'launch_id' => $launch_id,
                        'status' => 'pending',
                        'score' => $score_to_passback,
                        'message' => 'none'
                    ]
                );
                $ltiGradePassback = new LtiGradePassback();
                $perform_passback = false;
                if (!in_array(app()->environment(), ['testing', 'local'])) {
                    $perform_passback = true;
                }

                if (app()->environment('local')) {
                    $course = Assignment::find($assignment_id)->course;
                    $lti_registration = $course->getLtiRegistration();
                    $perform_passback = $lti_registration->auth_server === 'http://canvas.docker';
                }
                if ($perform_passback) {
                    $ltiGradePassback->passBackByUserIdAndAssignmentId($score_to_passback, $ltiLaunch);

                }
            }
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
        }

    }

    function passBackByUserIdAndAssignmentId($score_to_passback, $ltiLaunch)
    {
        //have this in the code as well just in case I sometimes queue and sometimes don't

        try {
            if (!$ltiLaunch) {
                throw new Exception ('LTILaunch was empty; cannot pass back grade.');
            }

            $launch_id = $ltiLaunch->launch_id;
            $user_id = $ltiLaunch->user_id;
            $assignment_id = $ltiLaunch->assignment_id;

            if (Assignment::find($assignment_id)->formative) {
                $this->updateOrCreate(['user_id' => $user_id, 'assignment_id' => $assignment_id],
                    [
                        'launch_id' => $launch_id,
                        'status' => 'success',
                        'score' => 0,
                        'message' => 'Nothing passed back since it was formative.'
                    ]
                );
            } else if (self::heldUntilReleased(Assignment::find($assignment_id))) {
                //Canvas sync: students see their grade in Canvas only once scores are released in ADAPT; the
                //sync sends every held score when they are (CanvasAssignmentSync::_holdOrReleaseGrades)
                $this->updateOrCreate(['user_id' => $user_id, 'assignment_id' => $assignment_id],
                    [
                        'launch_id' => $launch_id,
                        'status' => self::HELD,
                        'score' => $score_to_passback,
                        'message' => 'Held until scores are released in ADAPT.'
                    ]
                );
            } else if ($launch_id === CanvasPreregistration::LAUNCH_ID) {
                //added from the Canvas roster and hasn't opened it from Canvas yet: no launch to reply to
                $assignment = Assignment::find($assignment_id);
                $result = CanvasPreregistration::passBack($score_to_passback, self::scoreMaximum($assignment), (int)$user_id, $assignment);
                $this->updateOrCreate(['user_id' => $user_id, 'assignment_id' => $assignment_id],
                    [
                        'launch_id' => $launch_id,
                        'status' => $result['success'] ? 'success' : 'error',
                        'score' => $score_to_passback,
                        'message' => mb_substr($result['message'], 0, 1000)
                    ]
                );
                if ($result['success']) {
                    ProcessCanvasRubricPassback::dispatchIfSyncable((int)$assignment_id, [(int)$user_id]);
                }
            } else {
                $launch = LTI\LTI_Message_Launch::from_cache($launch_id, new LTIDatabase());
                $iss = $launch->get_launch_data()['iss'];

                if ($iss === !$launch->has_ags()) {
                    throw new Exception ("Don't have grades!");
                }
                $grades = $launch->get_ags();
                $is_canvas = strpos($iss, "canvas") !== false;
                $is_blackboard = strpos($iss, "blackboard") !== false;
                $is_moodle = strpos($iss, "moodle") !== false;
                $is_brightspace = LtiRegistration::isBrightSpace($iss);
                $assignment = Assignment::find($assignment_id);
                $score_maximum = self::scoreMaximum($assignment);

                //  file_put_contents('/var/www/dev.adapt/lti_log.text', "launch data" . print_r($launch->get_launch_data(), true) . "\r\n", FILE_APPEND);

                $score = LTI\LTI_Grade::new()
                    ->set_score_given($score_to_passback)
                    ->set_score_maximum($score_maximum)
                    ->set_timestamp(date(\DateTime::ISO8601))
                    ->set_activity_progress('Completed')
                    ->set_grading_progress('FullyGraded')
                    ->set_user_id($launch->get_launch_data()['sub']);

                //  file_put_contents('/var/www/dev.adapt/lti_log.text', "Resource ID: " . $launch->get_launch_data()['https://purl.imsglobal.org/spec/lti/claim/resource_link']['id'] . "\r\n", FILE_APPEND);
                $response = $grades->put_grade($score);

                $body = $response['body'];
                if ($is_moodle || $is_brightspace) {
                    $success = $response['body'] === null;
                } else {
                    $success = !isset($body['errors']);
                }
                $status = $success ? 'success' : 'error';
                $success_message = '';
                if ($success) {
                    if ($is_canvas) {
                        $success_message = $body['resultUrl'];
                    } else if ($is_blackboard) {
                        $success_message = $body['id'];
                    } else if ($is_moodle || $is_brightspace) {
                        $success_message = 'successful passback';
                    } else {
                        $success_message = "$iss not in database";
                    }
                }
                $this->updateOrCreate(['user_id' => $user_id, 'assignment_id' => $assignment_id],
                    [
                        'launch_id' => $launch_id,
                        'status' => $status,
                        'score' => $score_to_passback,
                        'message' => $success ? $success_message : serialize($body['errors'])
                    ]
                );
                if ($success && $is_canvas) {
                    //the rubric breakdown follows the score (only for courses with the Canvas sync on)
                    ProcessCanvasRubricPassback::dispatchIfSyncable((int)$assignment_id, [(int)$user_id]);
                }
            }
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            //keep the reason on the row (some errors, like the LTI library's, aren't logged); it's still retried
            //by lms:retryFailedGradePassbacks, which retries anything that isn't a success
            try {
                if ($ltiLaunch) {
                    $this->where('user_id', $ltiLaunch->user_id)
                        ->where('assignment_id', $ltiLaunch->assignment_id)
                        ->update(['status' => 'error', 'message' => mb_substr($e->getMessage(), 0, 1000)]);
                }
            } catch (Exception $e2) {
                $h->report($e2);
            }
        }

    }

    /**
     * Whether a score for this assignment waits instead of going to the LMS: Canvas courses with the two-way sync
     * on hold grades until scores are released in ADAPT, so students don't see them in Canvas before that.
     *
     * @param Assignment|null $assignment
     * @return bool
     */
    public static function heldUntilReleased(?Assignment $assignment): bool
    {
        return $assignment
            && !$assignment->show_scores
            && !Assignment::scoresAlwaysReleased($assignment->assessment_type)
            && \App\Services\Canvas\CanvasCourseContext::isSyncable($assignment->course);
    }

    /**
     * Removes a student's grade for the assignment from the LMS (scores hidden again in ADAPT after being released):
     * an LTI score with no score given, not graded yet.  The row keeps the score, held, for when they're released.
     *
     * @param object $ltiLaunch
     * @return bool whether the LMS took it
     */
    public function clearInLms($ltiLaunch): bool
    {
        $user_id = $ltiLaunch->user_id;
        $assignment_id = $ltiLaunch->assignment_id;
        try {
            $assignment = Assignment::find($assignment_id);
            if ($ltiLaunch->launch_id === CanvasPreregistration::LAUNCH_ID) {
                $result = CanvasPreregistration::clearScore(self::scoreMaximum($assignment), (int)$user_id, $assignment);
                $success = $result['success'];
                $message = $result['message'];
            } else {
                $launch = LTI\LTI_Message_Launch::from_cache($ltiLaunch->launch_id, new LTIDatabase());
                if (!$launch->has_ags()) {
                    throw new Exception("Don't have grades!");
                }
                $score = LTI\LTI_Grade::new()
                    ->set_score_maximum(self::scoreMaximum($assignment))
                    ->set_timestamp(date(\DateTime::ISO8601))
                    ->set_activity_progress('Initialized')
                    ->set_grading_progress('NotReady')
                    ->set_user_id($launch->get_launch_data()['sub']);
                $response = $launch->get_ags()->put_grade($score);
                $success = !isset($response['body']['errors']);
                $message = $success ? 'removed' : serialize($response['body']['errors']);
            }
            $this->where('user_id', $user_id)->where('assignment_id', $assignment_id)
                ->update(['status' => self::HELD,
                    'message' => $success ? 'Removed from Canvas while scores are hidden in ADAPT.' : mb_substr("Couldn't remove it from Canvas: $message", 0, 1000)]);
            return $success;
        } catch (Exception $e) {
            (new Handler(app()))->report($e);
            return false;
        }
    }

    /**
     * @param Assignment $assignment
     * @return float|int the points a score is out of
     */
    public static function scoreMaximum(Assignment $assignment)
    {
        $score_maximum = 0 + DB::table('assignment_question')
                ->where('assignment_id', $assignment->id)
                ->sum('points');
        if ($assignment->number_of_randomized_assessments) {
            $score_maximum = $score_maximum * ($assignment->number_of_randomized_assessments / $assignment->questions->count());
        }
        return $score_maximum;
    }

    /**
     * The launch a stored passback was sent with: a real one, or a stand-in for students added from the Canvas
     * roster who haven't opened the assignment yet.
     *
     * @param object $lti_grade_passback a row of lti_grade_passbacks
     * @return object|null
     */
    /**
     * Grades held (or removed from Canvas) only because the course had the sync on, whose reason has gone: the sync
     * was turned off, the course unlinked, or the school no longer allows the sync.  The sync's own release
     * (CanvasAssignmentSync::_holdOrReleaseGrades) can't run then, so each automatic-passback grade is sent now, as
     * it would have been without the sync.  (Manual passback sends every score when the instructor sends grades.)
     * Run when the sync is turned off and hourly.
     *
     * @param int|null $course_id just this course
     * @param array $launches [lti_grade_passbacks id => launch] found beforehand (heldLaunches): students added from
     *        the Canvas roster who haven't opened the assignment only have a stand-in launch while the sync is on
     * @return int grades sent
     */
    public static function releaseStaleHolds(?int $course_id = null, array $launches = []): int
    {
        $sent = 0;
        $rows = DB::table('lti_grade_passbacks')
            ->join('assignments', 'lti_grade_passbacks.assignment_id', '=', 'assignments.id')
            ->where('lti_grade_passbacks.status', self::HELD)
            ->when($course_id, function ($query) use ($course_id) {
                $query->where('assignments.course_id', $course_id);
            })
            ->select('lti_grade_passbacks.*')
            ->get();
        $assignments = [];
        foreach ($rows as $row) {
            try {
                $assignment = $assignments[$row->assignment_id] ?? ($assignments[$row->assignment_id] = Assignment::find($row->assignment_id));
                if (!$assignment || $assignment->lms_grade_passback !== 'automatic' || self::heldUntilReleased($assignment)) {
                    continue;
                }
                $launch = $launches[$row->id] ?? self::launchFor($row);
                if (!$launch) {
                    continue;
                }
                $score = DB::table('scores')->where('assignment_id', $row->assignment_id)
                    ->where('user_id', $row->user_id)
                    ->value('score');
                (new self())->passBackByUserIdAndAssignmentId($score ?? $row->score, $launch);
                $sent++;
            } catch (Exception $e) {
                (new Handler(app()))->report($e);
            }
        }
        return $sent;
    }

    /**
     * A course's held grades' launches, looked up while the sync is still on (see releaseStaleHolds).
     *
     * @param int $course_id
     * @return array [lti_grade_passbacks id => launch]
     */
    public static function heldLaunches(int $course_id): array
    {
        $launches = [];
        foreach (DB::table('lti_grade_passbacks')
                     ->join('assignments', 'lti_grade_passbacks.assignment_id', '=', 'assignments.id')
                     ->where('lti_grade_passbacks.status', self::HELD)
                     ->where('assignments.course_id', $course_id)
                     ->select('lti_grade_passbacks.*')
                     ->get() as $row) {
            try {
                $launch = self::launchFor($row);
                if ($launch) {
                    $launches[$row->id] = $launch;
                }
            } catch (Exception $e) {
                (new Handler(app()))->report($e);
            }
        }
        return $launches;
    }

    public static function launchFor($lti_grade_passback)
    {
        $lti_launch = LtiLaunch::where('launch_id', $lti_grade_passback->launch_id)->first();
        if ($lti_launch || $lti_grade_passback->launch_id !== CanvasPreregistration::LAUNCH_ID) {
            return $lti_launch;
        }
        $assignment = Assignment::find($lti_grade_passback->assignment_id);
        return $assignment ? (CanvasPreregistration::standInLaunches($assignment, [])[$lti_grade_passback->user_id] ?? null) : null;
    }
}
