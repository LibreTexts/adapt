<?php

namespace App\Mail;

use App\Services\Canvas\CanvasCourseContext;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;

/**
 * Sent to a school's Canvas admin (copying the instructor) when Canvas refuses the two-way sync's endpoints because
 * ADAPT's API developer key doesn't allow them (App\Services\Canvas\CanvasSyncPermission::refused).
 */
class CanvasSyncPermissionsNeeded extends Mailable
{
    use Queueable, SerializesModels;

    /** @var string */
    public $schoolName;
    /** @var string */
    public $instructorName;
    /** @var string */
    public $instructorEmail;
    /** @var string */
    public $canvasUrl;
    /** @var int */
    public $ltiRegistrationId;

    /**
     * How long the admin's confirmation link works.
     */
    const CONFIRM_LINK_DAYS = 90;

    /**
     * @param int $ltiRegistrationId
     * @param string $schoolName
     * @param string $instructorName '' when sent to admins in bulk (email:canvasSyncAdmins)
     * @param string $instructorEmail
     * @param string $canvasUrl
     */
    public function __construct(int $ltiRegistrationId, string $schoolName, string $instructorName, string $instructorEmail, string $canvasUrl)
    {
        $this->ltiRegistrationId = $ltiRegistrationId;
        $this->schoolName = $schoolName;
        $this->instructorName = $instructorName;
        $this->instructorEmail = $instructorEmail;
        $this->canvasUrl = $canvasUrl;
    }

    /**
     * @return CanvasSyncPermissionsNeeded
     */
    public function build()
    {
        return $this->view('emails.canvas_sync_permissions_needed')
            ->subject('ADAPT: please enable the Canvas sync permissions on ADAPT\'s API key')
            ->with(array_merge(
            // sunny.blade.php expects the Beautymail layout variables (see LmsStatusChanged)
                config('beautymail.view', []),
                [
                    'school_name' => $this->schoolName,
                    'instructor_name' => $this->instructorName,
                    'instructor_email' => $this->instructorEmail,
                    'canvas_url' => rtrim($this->canvasUrl, '/'),
                    //the developer key's client ID, as Canvas shows it in the Details column of Developer Keys
                    'api_key_id' => (string)\Illuminate\Support\Facades\DB::table('lti_registrations')
                        ->where('id', $this->ltiRegistrationId)
                        ->value('api_key'),
                    //the admin confirms here once they've made the change (CanvasSyncAdminController)
                    'confirm_url' => URL::temporarySignedRoute('canvas-sync.admin-confirm',
                        now()->addDays(self::CONFIRM_LINK_DAYS),
                        ['ltiRegistration' => $this->ltiRegistrationId]),
                    'scopes' => CanvasCourseContext::SYNC_SCOPES,
                    'scopes_by_category' => \App\Services\Canvas\CanvasSyncPermission::scopesByCategory(),
                    //optional: creating and renaming Canvas sections (App\Services\Canvas\CanvasSectionWrite)
                    'optional_scopes' => \App\Services\Canvas\CanvasSectionWrite::SCOPE_DETAILS,
                ]
            ));
    }
}
