<?php

namespace App\Http\Controllers;

use App\Exceptions\Handler;
use App\Services\Canvas\CanvasScopeProbe;
use App\Services\Canvas\CanvasSyncPermission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * The link in the email to a school's Canvas admin (CanvasSyncPermissionsNeeded): after enabling ADAPT's sync
 * permissions on the API key, the admin confirms here, and the school is marked ready, so its instructors see the
 * sync switch.  The link is signed, so it can't be made up for another school.
 *
 * The page shows what ADAPT last found about the school's API key and has a "Check my setup" button that asks
 * Canvas again (CanvasScopeProbe: no sign-in, nothing granted), so admins can see for themselves whether they're
 * done; a clear yes marks the school ready.  Opening the link changes nothing: email security scanners open links
 * on their own.  The link shows the school's name, its Canvas address and which of ADAPT's permissions are
 * missing, nothing secret; a forwarded link lets someone else see that and press the buttons, which is harmless.  If an admin confirms without actually making the change, the first instructor
 * there to use the sync gets a refusal from Canvas, which marks the school not ready again and re-emails the admin.
 */
class CanvasSyncAdminController extends Controller
{
    /**
     * @param Request $request
     * @param int $ltiRegistration
     * @return \Illuminate\Contracts\View\View
     */
    public function confirm(Request $request, int $ltiRegistration)
    {
        $signed_request = $this->_unmangled($request);
        if (!URL::hasValidSignature($signed_request)) {
            abort(403, 'This link is invalid or has expired. Please ask ADAPT support for a new one.');
        }
        $lti_registration = DB::table('lti_registrations')->where('id', $ltiRegistration)->first();
        if (!$lti_registration) {
            abort(404);
        }
        $school = DB::table('lti_schools')
            ->join('schools', 'lti_schools.school_id', '=', 'schools.id')
            ->where('lti_schools.lti_registration_id', $ltiRegistration)
            ->value('schools.name');
        $confirmed = false;
        $checked = null;
        if ($request->isMethod('post') && $request->input('action') === 'check') {
            //asks Canvas which of ADAPT's permissions the key allows (no sign-in, nothing granted: CanvasScopeProbe),
            //at most every 30 seconds per school, since the link doesn't need a sign-in
            if (Cache::add("canvas-sync-admin-check-$ltiRegistration", 1, 30)) {
                try {
                    $checked = CanvasScopeProbe::check($ltiRegistration)['result'];
                } catch (Throwable $e) {
                    (new Handler(app()))->report($e);
                    $checked = CanvasScopeProbe::UNKNOWN;
                }
            } else {
                $checked = 'too_soon';
            }
            $lti_registration = DB::table('lti_registrations')->where('id', $ltiRegistration)->first();
        } elseif ($request->isMethod('post')) {
            //the manual confirmation, offered when Canvas can't give a clear answer
            DB::table('lti_registrations')
                ->where('id', $ltiRegistration)
                ->update(['canvas_sync_ready' => 1, 'canvas_sync_refused_at' => null, 'canvas_sync_missing_scopes' => null]);
            //they may have allowed the optional section endpoints too: ask for them again at the next grant
            DB::table('lti_registrations')
                ->where('id', $ltiRegistration)
                ->where('canvas_sections_scopes', 0)
                ->update(['canvas_sections_scopes' => null]);
            $confirmed = true;
        }
        $missing = json_decode($lti_registration->canvas_sync_missing_scopes ?? 'null', true) ?: [];
        $sections = $lti_registration->canvas_sections_scopes === null ? null : (bool)$lti_registration->canvas_sections_scopes;
        return view('canvas_sync_admin_confirm', [
            'school' => $school,
            'canvas_url' => $lti_registration->auth_server,
            'ready' => (bool)$lti_registration->canvas_sync_ready,
            'missing' => $missing,
            'scope_names' => CanvasSyncPermission::scopeNames(),
            'sections_allowed' => $sections,
            'checked_at' => $lti_registration->canvas_scopes_checked_at,
            'checked' => $checked,
            'confirmed' => $confirmed,
            'action' => $signed_request->fullUrl(),
        ]);
    }

    /**
     * Some mail clients and HTML filters encode the link's "&" twice, so it arrives as "?expires=...&amp;signature=..."
     * and the signature parameter is named "amp;signature".  This puts the query back as it was signed.
     *
     * @param Request $request
     * @return Request
     */
    private function _unmangled(Request $request): Request
    {
        //Laravel checks the signature against the raw query string, so that's what's repaired
        $query_string = (string)$request->server->get('QUERY_STRING');
        $repaired = preg_replace('/&(amp;)+/i', '&', $query_string);
        if ($repaired === $query_string) {
            return $request;
        }
        return Request::create($request->url() . '?' . $repaired, $request->method(), $request->post());
    }
}
