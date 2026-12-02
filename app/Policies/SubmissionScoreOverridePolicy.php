<?php

namespace App\Policies;

use App\Assignment;
use App\Helpers\RubricEditPermission;
use App\SubmissionScoreOverride;
use App\SubmissionText;
use App\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

class SubmissionScoreOverridePolicy
{
    use HandlesAuthorization;

    /**
     * @param User $user
     * @param SubmissionScoreOverride $submissionScoreOverride
     * @param int $assignment_id
     * @param int $student_user_id
     * @return Response
     */
    public function update(User                    $user,
                           SubmissionScoreOverride $submissionScoreOverride,
                           int                     $assignment_id,
                           int                     $student_user_id): Response
    {

        $has_access = true;
        $message = '';
        $assignment = Assignment::find($assignment_id);
        //the same people who can grade the assignment: the instructor, co-instructors, and graders who have access to it
        if (!$assignment || !RubricEditPermission::canGradeAssignment($user, $assignment)) {
            $has_access = false;
            $message = "You are not allowed to change scores for this assignment.";
        } else if (!$assignment->course->enrollments->contains('user_id', $student_user_id)) {
            $has_access = false;
            $message = "That student is not enrolled in your course.";
        }
        return $has_access
            ? Response::allow()
            : Response::deny($message);

    }
}
