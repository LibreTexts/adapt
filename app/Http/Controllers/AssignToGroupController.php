<?php

namespace App\Http\Controllers;

use App\Assignment;
use App\Course;
use App\Exceptions\Handler;
use App\Http\Requests\ImportAssignTosRequest;
use App\Traits\DateFormatter;
use Carbon\CarbonImmutable;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AssignToGroupController extends Controller
{
    use DateFormatter;

    /**
     * The course's assignments which have assign tos that can be imported into another assignment
     *
     * @param Request $request
     * @param Course $course
     * @return array
     * @throws Exception
     */
    public function getAssignmentsToImportFrom(Request $request, Course $course): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('getDates', [new Assignment(), $course]);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        try {
            $response['assignments'] = DB::table('assignments')
                ->join('assign_to_timings', 'assignments.id', '=', 'assign_to_timings.assignment_id')
                ->where('assignments.course_id', $course->id)
                ->where('assignments.assessment_type', '<>', 'clicker')
                ->where('assignments.formative', 0)
                ->groupBy('assignments.id', 'assignments.name', 'assignments.order')
                ->orderBy('assignments.order')
                ->select('assignments.id', 'assignments.name', DB::raw('MIN(assign_to_timings.available_from) AS first_open_date'))
                ->get()
                ->map(function ($assignment) use ($request) {
                    $assignment->first_open_date = $this->convertUTCMysqlFormattedDateToLocalDateAndTime($assignment->first_open_date, $request->user()->time_zone);
                    return $assignment;
                });
            $response['type'] = 'success';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "We were not able to get the assignments to import from.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * An assignment's assign tos, optionally shifted, in the form used by the assignment properties.  Nothing is saved.
     *
     * @param ImportAssignTosRequest $request
     * @param Course $course
     * @return array
     * @throws Exception
     */
    public function getAssignTosToImport(ImportAssignTosRequest $request, Course $course): array
    {
        $response['type'] = 'error';
        $assignment = Assignment::find($request->assignment_id);
        $authorized = Gate::inspect('getDates', [$assignment, $course]);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        try {
            $assign_tos = $assignment->assignToGroupsByCourse($course)[$assignment->id] ?? [];
            ksort($assign_tos);
            if (!$assign_tos) {
                $response['message'] = "$assignment->name does not have any assign tos.";
                return $response;
            }
            //shift the local dates and times so that 9:00 AM stays 9:00 AM when daylight saving changes
            $date_keys = ['available_from', 'due', 'final_submission_deadline'];
            foreach ($assign_tos as $key => $assign_to) {
                foreach ($date_keys as $date_key) {
                    $assign_tos[$key][$date_key] = $assign_to[$date_key]
                        ? CarbonImmutable::parse($this->convertUTCMysqlFormattedDateToLocalDateAndTime($assign_to[$date_key], $request->user()->time_zone), 'UTC')
                        : null;
                }
            }
            switch ($request->shifting_method) {
                case('period of time'):
                    $shift = function (CarbonImmutable $date) use ($request) {
                        return $date->add($request->shift_by);
                    };
                    break;
                case('first open date'):
                    $new_first_open_date = CarbonImmutable::createFromFormat('Y-m-d g:i A', "$request->open_date $request->open_time", 'UTC')->startOfMinute();
                    $seconds = $new_first_open_date->getTimestamp() - min(array_map(function ($assign_to) {
                            return $assign_to['available_from']->getTimestamp();
                        }, $assign_tos));
                    $shift = function (CarbonImmutable $date) use ($seconds) {
                        return $date->addSeconds($seconds);
                    };
                    break;
                default:
                    $shift = function (CarbonImmutable $date) {
                        return $date;
                    };
            }

            $section_ids = DB::table('sections')->where('course_id', $course->id)->pluck('id')->toArray();
            $user_ids = DB::table('enrollments')->where('course_id', $course->id)->pluck('user_id')->toArray();
            $response['assign_tos'] = [];
            $response['groups_not_imported'] = [];
            foreach ($assign_tos as $assign_to) {
                $groups = [];
                foreach ($assign_to['formatted_groups'] as $group) {
                    //students may have left the course since the assignment was made
                    $in_course = isset($group['value']['course_id'])
                        || in_array($group['value']['section_id'] ?? null, $section_ids)
                        || in_array($group['value']['user_id'] ?? null, $user_ids);
                    if ($in_course) {
                        $groups[] = $group;
                    } else {
                        $response['groups_not_imported'][] = $group['text'];
                    }
                }
                if (!$groups) {
                    continue;
                }
                $assign_to_to_import = ['groups' => $groups, 'time_limit' => $assign_to['time_limit']];
                foreach ($date_keys as $date_key) {
                    $date = $assign_to[$date_key] ? $shift($assign_to[$date_key]) : null;
                    $assign_to_to_import["{$date_key}_date"] = $date ? $date->format('Y-m-d') : null;
                    $assign_to_to_import["{$date_key}_time"] = $date ? $date->format('g:i A') : null;
                }
                $response['assign_tos'][] = $assign_to_to_import;
            }
            if (!$response['assign_tos']) {
                $response['message'] = "Everybody that $assignment->name was assigned to has left the course.";
                return $response;
            }
            $response['type'] = 'success';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "We were not able to import the assign tos.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    public function assignToGroups(Request $request, Course $course)
    {
        $response['type'] = 'error';
        try {
            $sections_info = DB::table('sections')
                ->where('course_id', $course->id)
                ->select('name', 'id')
                ->orderBy('name')
                ->get();

            $user_info = DB::table('sections')
                ->join('enrollments', 'sections.id', '=', 'enrollments.section_id')
                ->join('users', 'enrollments.user_id', '=', 'users.id')
                ->where('sections.course_id', $course->id)
                ->where('fake_student',0)
                ->select(DB::raw("CONCAT(users.first_name, ' ', users.last_name, ' (', email,')') AS name"), 'users.id as id')
                ->orderBy('name')
                ->get();
            $sections = [];
            foreach ($sections_info as $section) {
                array_push($sections, ['value' => ['section_id' => $section->id], 'text' => $section->name]);
            }
            $users = [];
            foreach ($user_info as $user){
                array_push($users, ['value' => ['user_id' => $user->id], 'text' => $user->name]);
            }

            $response['course'] =  ['value' => ['course_id' => $course->id], 'text' => 'Everybody'];
            $response['sections'] = $sections;
            $response['users']= $users;
            $response['type'] = 'success';
        } catch (Exception $e) {
            DB::rollback();
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "We were not able to get the assign to groups for this course.  Please try again or contact us for assistance.";
        }
        return $response;


    }
}
