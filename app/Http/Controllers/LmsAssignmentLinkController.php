<?php

namespace App\Http\Controllers;

use App\Assignment;
use App\Exceptions\Handler;
use App\LmsAPI;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * For a course linked through the LMS (Canvas) API: what one assignment is linked to, or what it could be linked to.
 * The assignments page's link icon shows this; unlinking and linking use AssignmentController's unlinkFromLMS and
 * linkToLMS.
 */
class LmsAssignmentLinkController extends Controller
{
    /**
     * @param Assignment $assignment
     * @return array ['type', 'linked' => bool, 'lms_assignment' => ['id', 'name', 'url']|null, 'missing' => bool,
     *               'options' => [['id', 'name', 'url'], ...] (not linked: the course's LMS assignments linked to no
     *               other ADAPT assignment), 'suggested_id' => the one it was linked to before, else the one named
     *               "Name (ADAPT)", else null]
     */
    public function show(Assignment $assignment): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('linkToLMS', $assignment);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        $course = $assignment->course;
        if (!$course->lms_course_id) {
            $response['message'] = 'This course is not linked to an LMS course.';
            return $response;
        }
        try {
            $result = (new LmsAPI())->getAssignments($course->getLtiRegistration(), $course->user_id, $course->lms_course_id);
            if ($result['type'] !== 'success') {
                $response['message'] = "ADAPT couldn't get the assignments from your LMS course: "
                    . \App\Services\Canvas\CanvasCourseContext::readableCanvasError((string)$result['message']);
                return $response;
            }
            $lms_assignments = [];
            foreach ($result['message'] as $lms_assignment) {
                $lms_assignment = (array)$lms_assignment;
                $lms_assignments[(string)$lms_assignment['id']] = ['id' => (string)$lms_assignment['id'],
                    'name' => (string)($lms_assignment['name'] ?? ''),
                    'url' => $lms_assignment['html_url'] ?? null];
            }
            $response['type'] = 'success';
            $response['lms_course_name'] = $course->lms_course_name ?? null;
            if ($assignment->lms_assignment_id) {
                $response['linked'] = true;
                $response['lms_assignment'] = $lms_assignments[(string)$assignment->lms_assignment_id] ?? null;
                //deleted in the LMS
                $response['missing'] = !isset($lms_assignments[(string)$assignment->lms_assignment_id]);
                return $response;
            }
            $linked_elsewhere = DB::table('assignments')
                ->where('course_id', $course->id)
                ->where('id', '<>', $assignment->id)
                ->whereNotNull('lms_assignment_id')
                ->pluck('lms_assignment_id')
                ->map('strval')
                ->toArray();
            $options = array_values(array_filter($lms_assignments, function ($lms_assignment) use ($linked_elsewhere) {
                return !in_array($lms_assignment['id'], $linked_elsewhere, true);
            }));
            usort($options, function ($a, $b) {
                return strcasecmp($a['name'], $b['name']);
            });
            $suggested_id = null;
            $response['suggested_reason'] = null;
            if ($assignment->previous_lms_assignment_id && collect($options)->firstWhere('id', (string)$assignment->previous_lms_assignment_id)) {
                $suggested_id = (string)$assignment->previous_lms_assignment_id;
                $response['suggested_reason'] = 'previous';
            } else {
                $by_name = collect($options)->first(function ($option) use ($assignment) {
                    return str_replace(' (ADAPT)', '', $option['name']) === $assignment->name;
                });
                $suggested_id = $by_name['id'] ?? null;
                $response['suggested_reason'] = $suggested_id ? 'name' : null;
            }
            $response['linked'] = false;
            $response['lms_assignment'] = null;
            $response['missing'] = false;
            $response['options'] = $options;
            $response['suggested_id'] = $suggested_id;
        } catch (Exception $e) {
            (new Handler(app()))->report($e);
            $response['type'] = 'error';
            $response['message'] = "ADAPT couldn't get the assignments from your LMS course. Please try again.";
        }
        return $response;
    }
}
