<?php

namespace App\Http\Controllers;

use App\CanvasAPI;
use App\Course;
use App\Exceptions\Handler;
use App\Services\Canvas\CanvasCourseContext;
use App\Services\Canvas\CanvasSectionWrite;
use App\Services\Canvas\CanvasSyncPermission;
use App\LmsAccessToken;
use App\LmsAPI;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class LmsApiController extends Controller
{
    /**
     * @param Course $course
     * @param LmsAPI $lmsAPI
     * @return array
     * @throws Exception
     */
    public function getOauthUrl(Course $course, LmsAPI $lmsAPI): array
    {

        $response['type'] = 'error';
        $authorized = Gate::inspect('getOauthUrl', [$lmsAPI, $course]);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }

        try {
            $lti_registration = $course->getLtiRegistration();
            if (strpos($lti_registration->iss, 'canvas') === false) {
                $response['type'] = 'info';
                $response['message'] = "$lti_registration->iss does not have API support.";
                return $response;
            }
            //the two-way sync's endpoints too, once the school is known to allow them (App\Services\Canvas\CanvasSyncPermission)
            $response['oauth_url'] = CanvasSyncPermission::oauthUrl($course, $lti_registration, CanvasCourseContext::isReady($lti_registration));
            $file_name = str_replace('https://', '', $lti_registration->auth_server);
            Storage::disk('s3')->put("oauth_urls/$file_name.txt", $response['oauth_url']);
            $response['type'] = 'success';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error getting the OAuth URL.  Please try again or contact us for assistance.";
        }
        return $response;

    }

    /**
     * @param Request $request
     * @param Course $course
     * @param string $authorization_code
     * @return array
     */
    public function getAccessToken(Request $request, Course $course, string $authorization_code): array
    {
        $result['type'] = 'error';
        $lti_registration = $course->getLtiRegistration();
        if (strpos($lti_registration->iss, "canvas") !== false) {
            $canvasAPI = new CanvasAPI($lti_registration, $course->user_id);
            $lms_result = $canvasAPI->getAccessToken($authorization_code);
            if ($lms_result['type'] === 'success') {
                //?sync=1: the instructor turned the Canvas sync on, so this grant asked for the sync's endpoints too
                $sync = (bool)$request->query('sync') && (int)$course->user_id === (int)$request->user()->id;
                LmsAccessToken::updateOrCreate(['user_id' => $request->user()->id,
                    'lms' => 'canvas',
                    'school_id' => $course->school_id],
                    ['access_token' => $lms_result['access_token'],
                        'refresh_token' => $lms_result['refresh_token'],
                        'sync_scopes' => $sync || CanvasCourseContext::isReady($lti_registration)]);
                //?sections=1: it asked for the optional endpoints for creating and renaming Canvas sections too
                if ((bool)$request->query('sections')) {
                    CanvasSectionWrite::granted($course, (int)$request->user()->id);
                } else {
                    DB::table('lms_access_tokens')
                        ->where('user_id', $request->user()->id)
                        ->where('school_id', $course->school_id)
                        ->update(['sections_scopes' => 0]);
                }
                if ($sync) {
                    CanvasSyncPermission::granted($course);
                    if ($course->fresh()->lms_sync_enabled) {
                        $result['message'] = 'You are reconnected to Canvas, and the Canvas sync is on.';
                    } else {
                        //back on the course page, the instructor chooses how the first sync goes
                        $result['message'] = '';
                        $result['canvas_sync_choose'] = true;
                    }
                }
                $result['type'] = 'success';
            } else {
                $result['message'] = $lms_result['message'];
            }
        } else {
            $result['message'] = "We don't yet support $lti_registration->iss for getting access tokens.";
        }
        return $result;
    }

}
