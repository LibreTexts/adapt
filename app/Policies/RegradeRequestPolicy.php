<?php

namespace App\Policies;

use App\Assignment;
use App\Course;
use App\Helpers\RubricEditPermission;
use App\RegradeRequest;
use App\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

class RegradeRequestPolicy
{
    use HandlesAuthorization;

    /**
     * The course's instructor, co-instructors, and graders see the course's requests.
     *
     * @param User $user
     * @param RegradeRequest $regradeRequest
     * @param Course $course
     * @return Response
     */
    public function viewAny(User $user, RegradeRequest $regradeRequest, Course $course): Response
    {
        return $course->ownsCourseOrIsCoInstructor($user->id)
        || ((int)$user->role === 4 && RubricEditPermission::isGraderOfCourse($course, $user->id))
            ? Response::allow()
            : Response::deny('You are not allowed to view the requests for this course.');
    }

    /**
     * Anyone who can grade the assignment can resolve or reopen its requests.
     *
     * @param User $user
     * @param RegradeRequest $regradeRequest
     * @return Response
     */
    public function resolve(User $user, RegradeRequest $regradeRequest): Response
    {
        $assignment = Assignment::find($regradeRequest->assignment_id);
        return $assignment && RubricEditPermission::canGradeAssignment($user, $assignment)
            ? Response::allow()
            : Response::deny('You are not allowed to resolve this request.');
    }

    /**
     * Students see their own requests in courses they're enrolled in.
     *
     * @param User $user
     * @param RegradeRequest $regradeRequest
     * @param Course $course
     * @return Response
     */
    public function viewOwn(User $user, RegradeRequest $regradeRequest, Course $course): Response
    {
        return $course->enrollments->contains('user_id', $user->id)
            ? Response::allow()
            : Response::deny('You are not enrolled in this course.');
    }

    /**
     * A student's requests about one question, shown in the open grader: for anyone who can grade the assignment.
     *
     * @param User $user
     * @param RegradeRequest $regradeRequest
     * @param Assignment $assignment
     * @return Response
     */
    public function viewForStudent(User $user, RegradeRequest $regradeRequest, Assignment $assignment): Response
    {
        return RubricEditPermission::canGradeAssignment($user, $assignment)
            ? Response::allow()
            : Response::deny('You are not allowed to view the requests for this assignment.');
    }

    /**
     * The student whose conversation it is (while still in the course) and anyone who can grade the assignment can
     * add to it and open its files.
     *
     * @param User $user
     * @param RegradeRequest $regradeRequest
     * @return Response
     */
    public function reply(User $user, RegradeRequest $regradeRequest): Response
    {
        return $this->isParticipant($user, $regradeRequest)
            ? Response::allow()
            : Response::deny('You are not allowed to reply to this message.');
    }

    public function viewAttachment(User $user, RegradeRequest $regradeRequest): Response
    {
        return $this->isParticipant($user, $regradeRequest)
            ? Response::allow()
            : Response::deny('You are not allowed to open this file.');
    }

    private function isParticipant(User $user, RegradeRequest $regradeRequest): bool
    {
        $assignment = Assignment::find($regradeRequest->assignment_id);
        if (!$assignment) {
            return false;
        }
        if ((int)$user->id === (int)$regradeRequest->user_id) {
            return $assignment->course->enrollments->contains('user_id', $user->id);
        }
        return RubricEditPermission::canGradeAssignment($user, $assignment);
    }
}
