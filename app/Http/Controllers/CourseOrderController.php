<?php

namespace App\Http\Controllers;

use App\Course;
use App\CourseOrder;
use App\Exceptions\Handler;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CourseOrderController extends Controller
{
    /**
     * @param Request $request
     * @param CourseOrder $courseOrder
     * @return array
     * @throws Exception
     */
    public
    function order(Request $request, CourseOrder $courseOrder): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('order', [$courseOrder, $request->ordered_courses]);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }


        try {
            DB::beginTransaction();
            $courseOrder->orderCourses($request->user(), $request->ordered_courses);
            DB::commit();
            $response['message'] = 'Your courses have been re-ordered.';
            $response['type'] = 'success';

        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error re-ordering your courses.  Please try again or contact us for assistance.";
        }
        return $response;


    }

    /**
     * Moves a course to the user's Active, Sandbox or Archived courses. Only the user's own My Courses page changes.
     *
     * @param Request $request
     * @param Course $course
     * @param CourseOrder $courseOrder
     * @return array
     * @throws Exception
     */
    public
    function updateStatus(Request $request, Course $course, CourseOrder $courseOrder): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('updateStatus', [$courseOrder, $course]);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        $status = $request->status;
        if (!in_array($status, CourseOrder::STATUSES, true)) {
            $response['message'] = "The course can only be moved to Active, Sandbox or Archived.";
            return $response;
        }

        try {
            DB::table('course_orders')
                ->where('course_id', $course->id)
                ->where('user_id', $request->user()->id)
                ->update(['status' => $status, 'updated_at' => now()]);
            $labels = ['active' => 'Active', 'sandbox' => 'Sandbox', 'archived' => 'Archived'];
            $response['type'] = 'success';
            $response['message'] = "$course->name has been moved to your {$labels[$status]} courses.";
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error moving the course.  Please try again or contact us for assistance.";
        }
        return $response;
    }

}
