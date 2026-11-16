<?php

namespace Tests\Feature;

use App\Assignment;
use App\Course;
use App\Enrollment;
use App\LtiRegistration;
use App\Question;
use App\School;
use App\Section;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * A Canvas-linked ADAPT course with the two-way sync on, and a fake Canvas that keeps its own state, for the
 * Canvas sync tests (CanvasAssignmentSyncTest, CanvasRubricSyncTest, CanvasGroupSyncTest,
 * EmailCanvasLatePenaltyChecksTest).
 *
 * Canvas: course 100, assignment 555, section 70 ("Section A"), students 900 (student_1) and 901 (student_2),
 * found by email in the course roster.
 */
trait CanvasSyncSetup
{
    /** @var User */
    private $instructor;
    /** @var User */
    private $student_1;
    /** @var User */
    private $student_2;
    /** @var Course */
    private $course;
    /** @var Section */
    private $section;
    /** @var Assignment */
    private $assignment;
    /** @var Question */
    private $question_1;
    /** @var Question */
    private $question_2;
    /** @var array the Canvas assignment, as the fake Canvas has it */
    private $canvas_assignment;
    /** @var array every request the fake Canvas got: "METHOD /path" => data */
    private $canvas_requests = [];
    /** @var bool the fake Canvas refuses assignment updates (as when unpublishing with submissions) */
    private $canvas_refuses_updates = false;
    /** @var array extra fake responses: path => response body */
    private $canvas_responses = [];
    /** @var array|null [status, body]: the fake Canvas answers every request with this error */
    private $canvas_error = null;
    /** @var string|null where the fake Canvas's grant page redirects (CanvasScopeProbe); null: 404 */
    private $canvas_auth_location = null;
    /** @var FakeCanvasLtiServices Canvas's LTI services (Names and Roles, gradebook columns, scores) */
    private $canvas_lti;

    private function setUpCanvasCourse(array $assignment_attributes = []): void
    {
        $school = factory(School::class)->create();
        $lti_registration = factory(LtiRegistration::class)->create([
            'iss' => 'https://canvas.instructure.com',
            'auth_server' => 'https://school.instructure.com',
            'api_key' => 'api-key',
            'api_secret' => 'api-secret',
            'canvas_sync_ready' => 1]);
        DB::table('lti_schools')->insert(['lti_registration_id' => $lti_registration->id,
            'school_id' => $school->id,
            'created_at' => now(),
            'updated_at' => now()]);

        $this->instructor = factory(User::class)->create();
        DB::table('lms_access_tokens')->insert(['user_id' => $this->instructor->id,
            'school_id' => $school->id,
            'lms' => 'canvas',
            'access_token' => 'access-token',
            'refresh_token' => 'refresh-token',
            'sync_scopes' => 1,
            'created_at' => now(),
            'updated_at' => now()]);
        $this->course = factory(Course::class)->create(['user_id' => $this->instructor->id,
            'school_id' => $school->id,
            'lms_course_id' => '100',
            'lms_sync_enabled' => 1]);
        $this->section = factory(Section::class)->create(['course_id' => $this->course->id, 'name' => 'Section A']);
        $this->student_1 = factory(User::class)->create(['role' => 3, 'email' => 'student1@school.edu', 'lms_user_id' => 'sub-1']);
        $this->student_2 = factory(User::class)->create(['role' => 3, 'email' => 'student2@school.edu', 'lms_user_id' => 'sub-2']);
        foreach ([$this->student_1, $this->student_2] as $student) {
            factory(Enrollment::class)->create(['user_id' => $student->id,
                'section_id' => $this->section->id,
                'course_id' => $this->course->id]);
        }

        $this->assignment = factory(Assignment::class)->create(array_merge([
            'course_id' => $this->course->id,
            'lms_assignment_id' => '555',
            'shown' => 1], $assignment_attributes));
        $this->question_1 = factory(Question::class)->create(['page_id' => rand(1, 1000000000)]);
        $this->question_2 = factory(Question::class)->create(['page_id' => rand(1, 1000000000)]);
        foreach ([[$this->question_1, 4, 1], [$this->question_2, 6, 2]] as [$question, $points, $order]) {
            DB::table('assignment_question')->insert(['assignment_id' => $this->assignment->id,
                'question_id' => $question->id,
                'points' => $points,
                'order' => $order,
                'open_ended_submission_type' => '0']);
        }
        $timing_id = DB::table('assign_to_timings')->insertGetId(['assignment_id' => $this->assignment->id,
            'available_from' => '2026-11-20 16:00:00',
            'due' => '2026-11-27 07:59:00',
            'created_at' => '2026-11-01 00:00:00',
            'updated_at' => '2026-11-01 00:00:00']);
        DB::table('assign_to_groups')->insert(['assign_to_timing_id' => $timing_id,
            'group' => 'course',
            'group_id' => $this->course->id,
            'created_at' => now(),
            'updated_at' => now()]);
        foreach ([$this->student_1, $this->student_2] as $student) {
            DB::table('assign_to_users')->insert(['assign_to_timing_id' => $timing_id,
                'user_id' => $student->id,
                'created_at' => now(),
                'updated_at' => now()]);
        }
        //an older timestamp, so a change made in Canvas "now" counts as the more recent one
        DB::table('assignments')->where('id', $this->assignment->id)->update(['updated_at' => '2026-11-01 00:00:00']);
        $this->assignment->refresh();

        $this->canvas_assignment = ['id' => 555,
            'name' => $this->assignment->name . ' (ADAPT)',
            'published' => true,
            'only_visible_to_overrides' => false,
            'unlock_at' => '2026-11-20T16:00:00Z',
            'due_at' => '2026-11-27T07:59:59Z',
            'points_possible' => 10,
            'updated_at' => '2026-11-01T00:00:00Z',
            'overrides' => []];
        $this->fakeCanvas();
        $this->canvas_lti = new FakeCanvasLtiServices();
        app()->instance(\App\Services\Canvas\CanvasLtiServices::class, $this->canvas_lti);
    }

    private function fakeCanvas(): void
    {
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $method = $request->method();
            $data = $method === 'GET' ? [] : $request->data();
            $this->canvas_requests[] = ['request' => "$method $path", 'data' => $data];
            if ($this->canvas_error) {
                return Http::response($this->canvas_error[1], $this->canvas_error[0]);
            }

            if ($method === 'GET' && $path === '/login/oauth2/auth' && $this->canvas_auth_location !== null) {
                return Http::response('', 302, ['Location' => $this->canvas_auth_location]);
            }
            if (isset($this->canvas_responses["$method $path"])) {
                return Http::response($this->canvas_responses["$method $path"]);
            }
            if ($method === 'GET' && $path === '/api/v1/courses/100/sections') {
                return Http::response([['id' => 70, 'name' => 'Section A']]);
            }
            if ($method === 'GET' && $path === '/api/v1/courses/100/users') {
                return Http::response([['id' => 900, 'email' => 'Student1@school.edu'],
                    ['id' => 901, 'login_id' => 'student2@school.edu'],
                    ['id' => 999, 'email' => 'not-in-adapt@school.edu']]);
            }
            if ($method === 'GET' && $path === '/api/v1/courses/100/assignments/555') {
                return Http::response($this->canvas_assignment);
            }
            if ($method === 'GET' && $path === '/api/v1/courses/100/assignments') {
                return Http::response([$this->canvas_assignment]);
            }
            if ($method === 'PUT' && $path === '/api/v1/courses/100/assignments/555') {
                if ($this->canvas_refuses_updates) {
                    return Http::response(['errors' => [['message' => "Can't unpublish if there are student submissions"]]], 400);
                }
                //like Canvas: the due date can't be after "Available until"
                $lock_at = array_key_exists('lock_at', $data['assignment']) ? $data['assignment']['lock_at'] : ($this->canvas_assignment['lock_at'] ?? null);
                $due_at = array_key_exists('due_at', $data['assignment']) ? $data['assignment']['due_at'] : ($this->canvas_assignment['due_at'] ?? null);
                if ($lock_at && $due_at && strtotime($due_at) > strtotime($lock_at)) {
                    return Http::response(['errors' => ['due_at' => [['message' => 'must be between availability dates']]]], 400);
                }
                foreach ($data['assignment'] as $field => $value) {
                    $this->canvas_assignment[$field] = $value;
                }
                return Http::response($this->canvas_assignment);
            }
            if ($method === 'POST' && $path === '/api/v1/courses/100/assignments/555/overrides') {
                $override = $data['assignment_override'] + ['id' => 100 + count($this->canvas_assignment['overrides'])];
                $this->canvas_assignment['overrides'][] = $override;
                return Http::response($override);
            }
            if (preg_match('#^/api/v1/courses/100/assignments/555/overrides/(\d+)$#', $path, $matches)) {
                foreach ($this->canvas_assignment['overrides'] as $index => $override) {
                    if ((string)$override['id'] === $matches[1]) {
                        if ($method === 'DELETE') {
                            unset($this->canvas_assignment['overrides'][$index]);
                            $this->canvas_assignment['overrides'] = array_values($this->canvas_assignment['overrides']);
                        } else {
                            $this->canvas_assignment['overrides'][$index] = array_merge($override, $data['assignment_override']);
                        }
                    }
                }
                return Http::response(['id' => (int)$matches[1]]);
            }
            return Http::response(['message' => "Not faked: $method $path"], 404);
        });
    }

    /**
     * @return array the requests that changed something in Canvas
     */
    private function canvasWrites(): array
    {
        return array_values(array_filter($this->canvas_requests, function ($request) {
            return strpos($request['request'], 'GET ') !== 0;
        }));
    }

    /**
     * @param string $group 'course' | 'section' | 'user'
     * @return object|null
     */
    private function adaptTiming(string $group)
    {
        return DB::table('assign_to_timings')
            ->join('assign_to_groups', 'assign_to_timings.id', '=', 'assign_to_groups.assign_to_timing_id')
            ->where('assign_to_timings.assignment_id', $this->assignment->id)
            ->where('assign_to_groups.group', $group)
            ->select('assign_to_timings.*', 'assign_to_groups.group_id')
            ->first();
    }
}
