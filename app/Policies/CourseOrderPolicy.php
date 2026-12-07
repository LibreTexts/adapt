<?php

namespace App\Policies;

use App\CoInstructor;
use App\Course;
use App\CourseOrder;
use App\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\DB;

class CourseOrderPolicy
{
    use HandlesAuthorization;


    /**
     * @param User $user
     * @param CourseOrder $courseOrder
     * @param $ordered_courses
     * @return Response
     */
    public function order(User $user, CourseOrder $courseOrder, $ordered_courses): Response
    {
        $owner_courses = Course::where('user_id', $user->id)
            ->select('id')
            ->pluck('id')
            ->toArray();
        $co_instructor_courses = CoInstructor::where('user_id', $user->id)
            ->where('status', 'accepted')
            ->select('course_id')
            ->pluck('course_id')
            ->toArray();
        $has_access = true;
        $courses = array_merge($owner_courses, $co_instructor_courses);
        foreach ($ordered_courses as $ordered_course) {
            if (!in_array($ordered_course, $courses)) {
                $has_access = false;
            }
        }
        return $has_access
            ? Response::allow()
            : Response::deny('You are not allowed to re-order a course that is not yours.');
    }

    /**
     * Only someone who has the course on their own My Courses page (its instructor or an accepted
     * co-instructor) can move it there.
     *
     * @param User $user
     * @param CourseOrder $courseOrder
     * @param Course $course
     * @return Response
     */
    public function updateStatus(User $user, CourseOrder $courseOrder, Course $course): Response
    {
        $is_instructor = (int)$course->user_id === (int)$user->id
            || CoInstructor::where('user_id', $user->id)
                ->where('course_id', $course->id)
                ->where('status', 'accepted')
                ->exists();
        $has_course_order = DB::table('course_orders')
            ->where('course_id', $course->id)
            ->where('user_id', $user->id)
            ->exists();
        return $is_instructor && $has_course_order
            ? Response::allow()
            : Response::deny('You are not allowed to move a course that is not yours.');
    }
}
