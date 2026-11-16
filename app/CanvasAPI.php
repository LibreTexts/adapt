<?php

namespace App;

use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use stdClass;


class CanvasAPI extends Model
{

    /**
     * @var object
     */
    private $lti_registration;
    /**
     * @var int
     */
    private $user_id;

    /**
     * The arguments are optional because Laravel 11+ creates a bare instance of every model
     * (with no arguments) while booting it. Real callers always pass both.
     */
    public function __construct(?object $lti_registration = null, ?int $user_id = null, array $attributes = array())
    {
        $this->lti_registration = $lti_registration;
        $this->user_id = $user_id;
        parent::__construct($attributes);
    }

    /**
     * @return mixed
     * @throws Exception
     */
    /**
     * Shown (CourseController -> assignments.index.vue) as a friendly "reconnect to Canvas" prompt rather than an error.
     */
    const RECONNECT_MESSAGE = 'ADAPT needs you to reconnect to Canvas.';

    private function _updateAccessToken(bool $force = false)
    {
        $lmsAccessToken = new LmsAccessToken();
        $lms_access_token = $lmsAccessToken->where('user_id', $this->user_id)->where('school_id', $this->lti_registration->school_id)->first();
        if (!$lms_access_token) {
            //e.g. removed below after Canvas stopped accepting it
            throw new Exception(self::RECONNECT_MESSAGE);
        }
        //$force: Canvas just said the access token is invalid (expired early, or Canvas forgot it, e.g. after a restart)
        if ($force || (!app()->environment('local') && $lms_access_token->updated_at <= Carbon::now()->subMinutes(30)->toDateTimeString())) {
            // Pass the already school-scoped refresh_token in explicitly so getAccessToken()
            // doesn't independently re-query the DB (which was only filtering by user_id and
            // could grab a different school's row when a user has tokens for multiple schools).
            $result = $this->getAccessToken('', $lms_access_token->refresh_token);
            if ($result['type'] === 'success') {
                $lms_access_token->access_token = $result['access_token'];
                // Some Canvas instances rotate the refresh_token on every use. If we don't
                // persist the new one, the next refresh attempt fails with invalid_grant.
                if (isset($result['refresh_token'])) {
                    $lms_access_token->refresh_token = $result['refresh_token'];
                }
                $lms_access_token->save();
            } else {
                if (strpos($result['message'], 'invalid_grant') !== false) {
                    //Canvas no longer accepts this token (revoked, or ADAPT's developer key was changed or turned
                    //off): forget it, so the instructor is offered "Grant Access" again rather than this error
                    $lms_access_token->delete();
                    throw new Exception(self::RECONNECT_MESSAGE);
                }
                throw new Exception('Could not create the access token for the API call: ' . $result['message']);
            }
        }
        return $lms_access_token;
    }

    /**
     * @param int $course_id
     * @param array $assignment_info
     * @return array
     * @throws Exception
     */
    public function createAssignment(int $course_id, array $assignment_info): array
    {

        $lms_access_token = $this->_updateAccessToken();
        $external_tool_url = request()->getSchemeAndHttpHost() . "/api/lti/redirect-uri";
        ///When I did Kansas I didn't include a campus id...should probably fix this!!!
        if ($this->lti_registration->campus_id) {
            $external_tool_url .= "/{$this->lti_registration->campus_id}";
        }

        /*  $validate_external_tool_result = $this->_validateExternalTool($lms_access_token->access_token, $course_id, $external_tool_url);
          if ($validate_external_tool_result['type'] === 'error') {
              return $validate_external_tool_result;
          }*/
        $url = "/api/v1/courses/$course_id/assignments";
        $data = ['assignment[name]' => $this->addADAPT($assignment_info['name']),
            'assignment[submission_types][]' => 'external_tool',
            //a new assignment without questions is worth 0 so far (it used to be sent as 100)
            'assignment[points_possible]' => $assignment_info['total_points'] ?? 0,
            'assignment[grading_type]' => 'points',
            'assignment[allowed_attempts]' => -1,
            'assignment[external_tool_tag_attributes][url]' => $external_tool_url,
            'assignment[external_tool_tag_attributes][new_tab]' => true
        ];
        $instructions = '';
        if (isset($assignment_info['instructions'])) {
            $instructions = $assignment_info['instructions'];
        } else if (isset($assignment_info['description'])) {
            $instructions = $assignment_info['description'];
        }
        if ($instructions) {
            $data['assignment[description]'] = $instructions;
        }
        //the following won't exist for formative assignments
        if (isset($assignment_info['unlock_at'])) {
            $data['assignment[unlock_at]'] = $assignment_info['unlock_at'];
        }
        if (isset($assignment_info['unlock_at'])) {
            $data['assignment[due_at]'] = $assignment_info['due_at'];

        }
        return $this->_doCurl($lms_access_token->access_token, 'POST', $url, $data);
    }

    /**
     * @param string $access_token
     * @param $course_id
     * @param string $external_tool_url
     * @return array
     * @throws Exception
     */
    private function _validateExternalTool(string $access_token, $course_id, string $external_tool_url): array
    {


        $url = "/api/v1/courses/$course_id/external_tools/sessionless_launch";
        $data = ['url' => $external_tool_url];
        $url = $url . '?' . http_build_query($data);
        return $this->_doCurl($access_token, 'GET', $url, $data);

    }

    /**
     * @param int $course_id
     * @return array
     * @throws Exception
     */
    public function getAssignments(int $course_id): array
    {
        $lms_access_token = $this->_updateAccessToken();
        $url = "/api/v1/courses/$course_id/assignments?per_page=100";
        return $this->_doCurl($lms_access_token->access_token, 'GET', $url);
    }

    /**
     * @param int $course_id --- from Canvas
     * @param $assignment_id -- from Canvas
     * @param $assignment_info
     * @return array
     * @throws Exception
     */
    public function updateAssignment(int $course_id, $assignment_id, $assignment_info): array
    {
        //should change $assignment_id to being an int
        //$lms_access_token = $this->_updateAccessToken();
        $lms_message = new stdClass();
        $lms_message->id = $assignment_id;
        $lms_result['message'] = $lms_message;
        $lms_result['type'] = 'success';

        return $lms_result;


        $url = "/api/v1/courses/$course_id/assignments/$assignment_id";
        $data = [];
        if (isset($assignment_info['name'])) {
            $data['assignment[name]'] = $this->addADAPT($assignment_info['name']);
        }
        if (isset($assignment_info['instructions'])) {
            $data['assignment[description]'] = $assignment_info['instructions'];
        }
        if (isset($assignment_info['total_points'])) {
            $data['assignment[points_possible]'] = $assignment_info['total_points'];
        }

        if (isset($assignment_info['lms_assignment_group_id'])) {
            $data['assignment[assignment_group_id]'] = $assignment_info['lms_assignment_group_id'];
        }
        if (isset($assignment_info['position'])) {
            $data['assignment[position]'] = $assignment_info['position'];
        }
        if (isset($assignment_info['unlock_at'])) {
            $data['assignment[unlock_at]'] = $assignment_info['unlock_at'];
        }
        if (isset($assignment_info['due_at'])) {
            $data['assignment[due_at]'] = $assignment_info['due_at'];
        }
        if (isset($assignment_info['shown'])) {
            $data['assignment[published]'] = $assignment_info['shown'];
        }
        $data['assignment[hide_in_gradebook]'] = false;
        return $this->_doCurl($lms_access_token->access_token, 'PUT', $url, $data);
    }

    /**
     * @param int $course_id
     * @param int $assignment_id
     * @return array
     * @throws Exception
     */
    public function deleteAssignment(int $course_id, int $assignment_id): array
    {

        $lms_access_token = $this->_updateAccessToken();
        $url = "/api/v1/courses/$course_id/assignments/$assignment_id";

        return $this->_doCurl($lms_access_token->access_token, 'DELETE', $url);
    }

    /**
     * @param int $course_id
     * @return array
     * @throws Exception
     */
    public function getCourse(int $course_id): array
    {
        $lms_access_token = $this->_updateAccessToken();
        $url = "/api/v1/courses/$course_id";
        return $this->_doCurl($lms_access_token->access_token, 'GET', $url);
    }


    /**
     * @return array
     * @throws Exception
     */
    public function getCourses(): array
    {
        $lms_access_token = $this->_updateAccessToken();
        $url = "/api/v1/courses?enrollment_type=teacher&per_page=100";
        return $this->_doCurl($lms_access_token->access_token, 'GET', $url);
    }

    /**
     * @param int $course_id
     * @return array
     * @throws Exception
     */
    public function getEnrollments(int $course_id)
    {
        $lms_access_token = $this->_updateAccessToken();
        $url = "/api/v1/courses/$course_id/enrollments";
        return $this->_doCurl($lms_access_token->access_token, 'GET', $url);

    }


    /**
     * @param string $authorization_code
     * @param string $refresh_token
     * @return array
     */
    public function getAccessToken(string $authorization_code = '', string $refresh_token = ''): array
    {

        $api_key = $this->lti_registration->api_key;//from the developer board
        $api_secret = $this->lti_registration->api_secret;
        $result['type'] = 'error';

        $token_url = "{$this->lti_registration->auth_server}/login/oauth2/token";
        $callback_uri = request()->getSchemeAndHttpHost() . "/instructors/courses/lms/access-granted";

        if ($authorization_code) {
            $content = ['grant_type' => 'authorization_code', 'code' => $authorization_code];
        } else {
            // Refresh token is now passed in by the caller (already scoped to the correct
            // user + school) instead of being independently queried here by user_id alone,
            // which could previously grab the wrong school's refresh_token for users with
            // tokens across multiple Canvas instances.
            $content = ['grant_type' => 'refresh_token', 'refresh_token' => $refresh_token];
        }
        $content['redirect_uri'] = $callback_uri;

        $http = Http::withBasicAuth($api_key, $api_secret)
            ->withHeaders(['User-Agent' => 'ADAPT https://adapt.libretexts.org/ (adapt@libretexts.org)'])
            ->asForm();

        // Only skip SSL verification in local dev (e.g. self-signed certs on a
        // local/Docker Canvas instance). Staging and production always verify.
        if (app()->environment('local')) {
            $http = $http->withOptions(['verify' => false]);
        }

        try {
            $response = $http->post($token_url, $content);
        } catch (\Exception $e) {
            $result['message'] = 'We were not able to connect with Canvas: ' . $e->getMessage() . '.  Please contact us for assistance.';
            return $result;
        }

        $body = $response->json();

        if (is_null($body)) {
            $result['message'] = 'We were not able to obtain your access token.  Please contact us for assistance.';
        } elseif (isset($body['error'])) {
            $result['message'] = 'We were not able to connect with Canvas: ' . $body['error'] . '.  Please contact us for assistance.';
        } else {
            $result['type'] = 'success';
            $result['access_token'] = $body['access_token'];
            //this will happen the first time.  Then it's reused
            if (isset($body['refresh_token'])) {
                $result['refresh_token'] = $body['refresh_token'];
            }
        }
        return $result;
    }

    /**
     * @param string $access_token
     * @param string $type
     * @param string $url
     * @param array $data
     * @return array
     * @throws Exception
     */
    private function _doCurl(string $access_token, string $type, string $url, array $data = [], bool $retried = false): array
    {
        $response['type'] = 'error';

        $http = Http::withHeaders([
            'Accept' => 'application/json',
            'User-Agent' => 'ADAPT https://adapt.libretexts.org/ (adapt@libretexts.org)',
            'Authorization' => "Bearer $access_token",
        ]);

        $full_url = $this->_buildUrl($url);

        try {
            switch ($type) {
                case('GET'):
                    $api_response = $http->get($full_url);
                    break;
                case('POST'):
                    $api_response = $http->asForm()->post($full_url, $data);
                    break;
                case('PUT'):
                    $api_response = $http->asForm()->put($full_url, $data);
                    break;
                case('DELETE'):
                    $api_response = $http->delete($full_url, $data);
                    break;
                default:
                    throw new Exception("Not a valid type for the Canvas API cURL");
            }
        } catch (Exception $e) {
            $response['message'] = 'Connection issue: ' . $e->getMessage();
            return $response;
        }

        $original_result = $api_response->body();
        //Canvas no longer accepts the access token: get a new one with the refresh token, and try once more
        if (!$retried && $this->user_id && self::_isInvalidAccessToken($api_response->status(), $original_result)) {
            $lms_access_token = $this->_updateAccessToken(true);
            return $this->_doCurl($lms_access_token->access_token, $type, $url, $data, true);
        }
        $result = json_decode($original_result); // decode as object, same shape as the old curl version

        if ($result === null) {
            $response['message'] = $this->_nonJsonMessage($api_response->status(), $original_result);
        } else if (is_object($result) && property_exists($result, 'errors')) {
            $curl_error = json_encode($result->errors);
            $response['message'] = "Canvas cURL error: $curl_error";
        } else {
            $response['type'] = 'success';
            $response['message'] = $result;
        }

        return $response;
    }

    /**
     * @param int $status
     * @param string $body
     * @return bool Canvas refused the access token itself (as opposed to a missing permission)
     */
    private static function _isInvalidAccessToken(int $status, string $body): bool
    {
        //"Revoked access token": Canvas revokes every token a developer key issued when an admin changes the key's
        //scopes; the refresh is then refused too, and the instructor is asked to reconnect
        return $status === 401 && preg_match('/(invalid|revoked|expired) access token/i', $body) === 1;
    }

    /**
     * Canvas answered with something other than JSON: usually an error page from its web server (Canvas down or
     * restarting).  Never the page's HTML: instructors see this.
     *
     * @param int $status
     * @param string $body
     * @return string
     */
    private function _nonJsonMessage(int $status, string $body): string
    {
        $looks_like_html = stripos($body, '<html') !== false || stripos($body, '<!doctype') !== false;
        if ($status >= 500 || $looks_like_html) {
            $title = preg_match('/<title>(.*?)<\/title>/is', $body, $match) ? trim(html_entity_decode(strip_tags($match[1]))) : '';
            return "Canvas isn't responding properly right now (it sent back an error page" . ($status ? ", status $status" : '')
                . ($title ? ": \"$title\"" : '') . '). This is on Canvas\'s side; please try again in a few minutes.';
        }
        return mb_substr(trim(strip_tags($body)), 0, 300);
    }

    /**
     * @param $url
     * @return string
     */
    private function _buildUrl($url): string
    {
        return $this->lti_registration->auth_server . $url;
    }

    /*
    |--------------------------------------------------------------------------
    | Two-way sync (App\Services\Canvas)
    |--------------------------------------------------------------------------
    | These send JSON rather than form data: Canvas reads "a[b][0]=1" from a form as a hash, not an array, which
    | breaks student_ids on overrides.  The exception is rubrics (creating, updating, and rubric assessments on a
    | submission): Canvas answers those with a 500 when they're sent as JSON, so they're sent as a form ($as_form).
    | They also treat any HTTP error status as an error, and follow Canvas's Link header on GETs that return lists.
    */

    /**
     * @param string $method
     * @param string $url relative to the Canvas host, e.g. /api/v1/courses/1/assignments
     * @param array $data
     * @param bool $all_pages for GETs of lists
     * @return array ['type' => 'success'|'error', 'message' => decoded body or error text, 'status' => int]
     * @throws Exception
     */
    private function _request(string $method, string $url, array $data = [], bool $all_pages = false, bool $retried = false, bool $as_form = false): array
    {
        if ($as_form) {
            $data = self::_formValues($data);
        }
        $lms_access_token = $this->_updateAccessToken();
        $http = Http::withHeaders([
            'Accept' => 'application/json',
            'User-Agent' => 'ADAPT https://adapt.libretexts.org/ (adapt@libretexts.org)',
            'Authorization' => "Bearer $lms_access_token->access_token",
        ])->timeout(30);
        if (app()->environment('local')) {
            $http = $http->withOptions(['verify' => false]);
        }
        $next_url = $this->_buildUrl($url);
        $results = [];
        $pages = 0;
        do {
            try {
                switch ($method) {
                    case('GET'):
                        $api_response = $http->get($next_url);
                        break;
                    case('POST'):
                        $api_response = ($as_form ? $http->asForm() : $http->asJson())->post($next_url, $data);
                        break;
                    case('PUT'):
                        $api_response = ($as_form ? $http->asForm() : $http->asJson())->put($next_url, $data);
                        break;
                    case('DELETE'):
                        $api_response = $http->delete($next_url);
                        break;
                    default:
                        throw new Exception("$method is not a valid type for the Canvas API.");
                }
            } catch (Exception $e) {
                return ['type' => 'error', 'message' => 'Connection issue: ' . $e->getMessage(), 'status' => 0];
            }
            $body = $api_response->json();
            //Canvas no longer accepts the access token: get a new one with the refresh token, and try once more
            if (!$retried && $pages === 0 && self::_isInvalidAccessToken($api_response->status(), $api_response->body())) {
                $this->_updateAccessToken(true);
                return $this->_request($method, $url, $data, $all_pages, true, $as_form);
            }
            if ($api_response->failed()) {
                $message = is_array($body)
                    ? json_encode($body['errors'] ?? $body['message'] ?? $body)
                    : $this->_nonJsonMessage($api_response->status(), $api_response->body());
                return ['type' => 'error', 'message' => "Canvas API error ({$api_response->status()}): $message", 'status' => $api_response->status()];
            }
            if (!$all_pages) {
                return ['type' => 'success', 'message' => $body, 'status' => $api_response->status()];
            }
            $results = array_merge($results, is_array($body) ? $body : []);
            $next_url = $this->_nextPageUrl($api_response->header('Link'));
            $pages++;
        } while ($next_url && $pages < 50);
        return ['type' => 'success', 'message' => $results, 'status' => 200];
    }

    /**
     * Form values as Canvas reads them: true/false as "true"/"false" (a form would otherwise send 1 and an empty value).
     *
     * @param array $data
     * @return array
     */
    private static function _formValues(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::_formValues($value);
            } else if (is_bool($value)) {
                $data[$key] = $value ? 'true' : 'false';
            }
        }
        return $data;
    }

    /**
     * @param string|null $link_header
     * @return string|null
     */
    private function _nextPageUrl(?string $link_header): ?string
    {
        if (!$link_header) {
            return null;
        }
        foreach (explode(',', $link_header) as $link) {
            if (preg_match('/<([^>]+)>\s*;\s*rel="next"/', $link, $matches)) {
                return $matches[1];
            }
        }
        return null;
    }

    /**
     * Every assignment in the course with its overrides.  Dates are the "Everyone"/"Everyone else" dates, not
     * the dates that apply to whoever owns the token.
     *
     * @param $course_id
     * @return array
     * @throws Exception
     */
    public function getAssignmentsWithOverrides($course_id): array
    {
        return $this->_request('GET', "/api/v1/courses/$course_id/assignments?include[]=overrides&override_assignment_dates=false&per_page=100", [], true);
    }

    /**
     * @param $course_id
     * @param $assignment_id
     * @return array
     * @throws Exception
     */
    public function getAssignmentWithOverrides($course_id, $assignment_id): array
    {
        return $this->_request('GET', "/api/v1/courses/$course_id/assignments/$assignment_id?include[]=overrides&override_assignment_dates=false");
    }

    /**
     * @param $course_id
     * @param $assignment_id
     * @param array $assignment_fields e.g. ['published' => true, 'due_at' => '2026-11-20T07:59:00Z']
     * @return array
     * @throws Exception
     */
    public function updateAssignmentFields($course_id, $assignment_id, array $assignment_fields): array
    {
        return $this->_request('PUT', "/api/v1/courses/$course_id/assignments/$assignment_id", ['assignment' => $assignment_fields]);
    }

    /**
     * @param $course_id
     * @param $assignment_id
     * @param array $override e.g. ['student_ids' => [1, 2], 'title' => '2 students', 'due_at' => ...]
     * @return array
     * @throws Exception
     */
    public function createOverride($course_id, $assignment_id, array $override): array
    {
        return $this->_request('POST', "/api/v1/courses/$course_id/assignments/$assignment_id/overrides", ['assignment_override' => $override]);
    }

    /**
     * @param $course_id
     * @param $assignment_id
     * @param $override_id
     * @param array $override
     * @return array
     * @throws Exception
     */
    public function updateOverride($course_id, $assignment_id, $override_id, array $override): array
    {
        return $this->_request('PUT', "/api/v1/courses/$course_id/assignments/$assignment_id/overrides/$override_id", ['assignment_override' => $override]);
    }

    /**
     * @param $course_id
     * @param $assignment_id
     * @param $override_id
     * @return array
     * @throws Exception
     */
    public function deleteOverride($course_id, $assignment_id, $override_id): array
    {
        return $this->_request('DELETE', "/api/v1/courses/$course_id/assignments/$assignment_id/overrides/$override_id");
    }

    /**
     * @param $course_id
     * @return array
     * @throws Exception
     */
    public function getSections($course_id): array
    {
        return $this->_request('GET', "/api/v1/courses/$course_id/sections?per_page=100", [], true);
    }

    /**
     * Needs the optional sections permission (App\Services\Canvas\CanvasSectionWrite).
     *
     * @param $course_id
     * @param string $name
     * @return array
     * @throws Exception
     */
    public function createSection($course_id, string $name): array
    {
        return $this->_request('POST', "/api/v1/courses/$course_id/sections", ['course_section' => ['name' => $name]]);
    }

    /**
     * Needs the optional sections permission (App\Services\Canvas\CanvasSectionWrite).
     *
     * @param $section_id
     * @param string $name
     * @return array
     * @throws Exception
     */
    public function renameSection($section_id, string $name): array
    {
        return $this->_request('PUT', "/api/v1/sections/$section_id", ['course_section' => ['name' => $name]]);
    }

    /**
     * Students in the course.  Emails come back only if the token's owner may see them.
     *
     * @param $course_id
     * @return array
     * @throws Exception
     */
    public function getCourseStudents($course_id): array
    {
        return $this->_request('GET', "/api/v1/courses/$course_id/users?enrollment_type[]=student&include[]=email&per_page=100", [], true);
    }

    /**
     * The course's students with their enrollments in it (section and state), every state but removed/deleted: a
     * student missing from this list has been removed from the course.
     *
     * @param $course_id
     * @return array
     * @throws Exception
     */
    public function getCourseStudentEnrollments($course_id): array
    {
        return $this->_request('GET', "/api/v1/courses/$course_id/users?enrollment_type[]=student&include[]=enrollments&include[]=email"
            . '&enrollment_state[]=active&enrollment_state[]=invited&enrollment_state[]=completed&enrollment_state[]=inactive&per_page=100', [], true);
    }

    /**
     * One user in the course, with their enrollments in it (for placing a student in their section at launch).
     *
     * @param $course_id
     * @param string $user_id
     * @return array
     * @throws Exception
     */
    public function getCourseUserWithEnrollments($course_id, string $user_id): array
    {
        return $this->_request('GET', "/api/v1/courses/$course_id/users/" . rawurlencode($user_id) . '?include[]=enrollments');
    }

    /**
     * @param $course_id
     * @param string $user_id a Canvas id or a special id such as lti_1_3_id:<sub>
     * @return array
     * @throws Exception
     */
    public function getCourseUser($course_id, string $user_id): array
    {
        return $this->_request('GET', "/api/v1/courses/$course_id/users/" . rawurlencode($user_id));
    }

    /**
     * @param $course_id
     * @return array
     * @throws Exception
     */
    public function getGroupCategories($course_id): array
    {
        return $this->_request('GET', "/api/v1/courses/$course_id/group_categories?per_page=100", [], true);
    }

    /**
     * @param $group_category_id
     * @return array
     * @throws Exception
     */
    public function getGroupsInCategory($group_category_id): array
    {
        return $this->_request('GET', "/api/v1/group_categories/$group_category_id/groups?per_page=100", [], true);
    }

    /**
     * @param $group_id
     * @return array
     * @throws Exception
     */
    public function getGroupUsers($group_id): array
    {
        return $this->_request('GET', "/api/v1/groups/$group_id/users?per_page=100", [], true);
    }

    /**
     * @param $course_id
     * @param array $data ['rubric' => [...], 'rubric_association' => [...]]
     * @return array
     * @throws Exception
     */
    public function createRubric($course_id, array $data): array
    {
        return $this->_request('POST', "/api/v1/courses/$course_id/rubrics", $data, false, false, true);
    }

    /**
     * @param $course_id
     * @param $rubric_id
     * @param array $data
     * @return array
     * @throws Exception
     */
    public function updateRubric($course_id, $rubric_id, array $data): array
    {
        return $this->_request('PUT', "/api/v1/courses/$course_id/rubrics/$rubric_id", $data, false, false, true);
    }

    /**
     * @param $course_id
     * @param $rubric_id
     * @return array
     * @throws Exception
     */
    public function getRubric($course_id, $rubric_id, bool $with_associations = false): array
    {
        return $this->_request('GET', "/api/v1/courses/$course_id/rubrics/$rubric_id"
            . ($with_associations ? '?include[]=assignment_associations&style=full' : ''));
    }

    /**
     * @param $course_id
     * @param $assignment_id
     * @param string $user_id Canvas user id
     * @param array $data e.g. ['rubric_assessment' => ['_123' => ['points' => 2, 'comments' => '...']]]
     * @return array
     * @throws Exception
     */
    public function updateSubmission($course_id, $assignment_id, string $user_id, array $data): array
    {
        //(a rubric assessment is one of the calls Canvas only takes as a form)
        return $this->_request('PUT', "/api/v1/courses/$course_id/assignments/$assignment_id/submissions/" . rawurlencode($user_id), $data,
            false, false, isset($data['rubric_assessment']));
    }

    /**
     * @param $name
     * @return string
     */
    /**
     * @param string $name an ADAPT assignment name
     * @return string the name ADAPT gives it in Canvas
     */
    public static function nameInCanvas(string $name): string
    {
        return str_replace(' (ADAPT)', '', $name) . ' (ADAPT)';
    }

    public function addADAPT($name): string
    {
        return str_replace(' (ADAPT)', '', $name) . ' (ADAPT)';

    }

    /**
     * @param $course
     * @param $property
     * @return array
     * @throws Exception
     */
    public function updateCanvasAssignments($course, $property): array
    {
        $assignments = $course->assignments;
        $response['type'] = 'error';
        switch ($property) {
            case('points'):
                if (in_array(app()->environment(), ['dev', 'production'])) {
                    $ltiLaunch = new LtiLaunch();
                    $ltiGradePassback = new LtiGradePassback();
                    $assignment_ids = (new Assignment)->getAssignmentIds($assignments);
                    $total_points_by_assignment_id = (new Assignment)->getTotalPointsByAssignmentId($assignments, $assignment_ids);
                    foreach ($assignments as $assignment) {
                        $total_points = !$assignment->formative ? $total_points_by_assignment_id[$assignment->id] : 0;
                        $this->updateAssignment($course->lms_course_id,
                            $assignment->lms_assignment_id,
                            ['total_points' => $total_points]);
                        $lti_grade_passbacks = DB::table('lti_grade_passbacks')
                            ->where('assignment_id', $assignment->id)
                            ->where('created_at', '>=', Carbon::createFromDate(2023, 12, 15))
                            ->get();
                        foreach ($lti_grade_passbacks as $lti_grade_passback) {
                            $lti_grade_passback = DB::table('lti_grade_passbacks')->where('id', $lti_grade_passback->id)->first();
                            $lti_launch = LtiGradePassback::launchFor($lti_grade_passback);
                            if ($lti_launch) {
                                $ltiGradePassback->passBackByUserIdAndAssignmentId($lti_grade_passback->score, $lti_launch);
                            }
                        }
                    }
                } else {
                    sleep(5);
                }
                DB::table('canvas_updates')->updateOrInsert(['course_id' => $course->id], ['updated_points' => 1, 'updated_at' => now()]);
                $response['type'] = 'success';
                $response['message'] = "The Canvas assignment points have been updated for $course->name.";
                break;
            case('everybodys'):
                if (in_array(app()->environment(), ['dev', 'production'])) {
                    foreach ($assignments as $assignment) {
                        $this->updateAssignment($course->lms_course_id,
                            $assignment->lms_assignment_id,
                            $assignment->getIsoUnlockAtDueAt([]));
                    }
                } else {
                    sleep(5);
                }
                DB::table('canvas_updates')->updateOrInsert(['course_id' => $course->id], ['updated_everybodys' => 1, 'updated_at' => now()]);
                $response['type'] = 'success';
                $response['message'] = "The Canvas dates have been updated for $course->name.";
                break;
            default:
                $response['message'] = "Error: $property is not a valid property.";
                break;
        }
        return $response;
    }
}
