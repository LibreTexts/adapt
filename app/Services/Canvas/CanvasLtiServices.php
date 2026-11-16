<?php

namespace App\Services\Canvas;

use App\Course;
use App\Custom\LTIDatabase;
use Exception;
use Overrides\IMSGlobal\LTI\LTI_Names_Roles_Provisioning_Service;
use Overrides\IMSGlobal\LTI\LTI_Service_Connector;

/**
 * The LTI services ADAPT calls with its own credentials (no student launch needed): Names and Roles (the course's
 * members with their LTI user ids) and Assignment and Grade Services (gradebook columns and scores).  Bound in the
 * container so tests can swap it.
 */
class CanvasLtiServices
{
    const SCORE_SCOPE = 'https://purl.imsglobal.org/spec/lti-ags/scope/score';
    const LINE_ITEM_SCOPE = 'https://purl.imsglobal.org/spec/lti-ags/scope/lineitem.readonly';
    const MEMBERSHIP_SCOPE = 'https://purl.imsglobal.org/spec/lti-nrps/scope/contextmembership.readonly';

    private function _connector(Course $course): LTI_Service_Connector
    {
        $lti_registration = $course->getLtiRegistration();
        if (!$lti_registration) {
            throw new Exception("Course $course->id has no LTI registration.");
        }
        return new LTI_Service_Connector((new LTIDatabase())->find_registration_by_client_id($lti_registration->client_id));
    }

    private function _base(Course $course): string
    {
        return rtrim($course->getLtiRegistration()->iss, '/') . "/api/lti/courses/$course->lms_course_id";
    }

    /**
     * @param Course $course
     * @return array members: ['user_id' (LTI user id), 'name', 'given_name', 'family_name', 'email', 'roles', 'status']
     * @throws Exception
     */
    public function members(Course $course): array
    {
        $url = \DB::table('lti_names_and_roles_urls')->where('course_id', $course->id)->value('url')
            ?: $this->_base($course) . '/names_and_roles';
        return (new LTI_Names_Roles_Provisioning_Service($this->_connector($course), ['context_memberships_url' => $url]))
            ->get_members();
    }

    /**
     * @param Course $course
     * @return array line items: ['id' (url), 'label', 'scoreMaximum', 'resourceLinkId']
     * @throws Exception
     */
    public function lineItems(Course $course): array
    {
        $response = $this->_connector($course)->make_service_request([self::LINE_ITEM_SCOPE], 'GET',
            $this->_base($course) . '/line_items?per_page=100', null, null,
            'application/vnd.ims.lis.v2.lineitemcontainer+json');
        $body = $response['body'] ?? [];
        if (!is_array($body) || isset($body['errors'])) {
            throw new Exception('Canvas did not list the gradebook columns: ' . json_encode($body));
        }
        return $body;
    }

    /**
     * @param Course $course
     * @param string $line_item_url
     * @param array $score the score's fields (userId, scoreGiven, scoreMaximum, ...)
     * @return array Canvas's answer
     * @throws Exception
     */
    public function postScore(Course $course, string $line_item_url, array $score): array
    {
        $response = $this->_connector($course)->make_service_request([self::SCORE_SCOPE], 'POST',
            rtrim($line_item_url, '/') . '/scores', json_encode($score), 'application/vnd.ims.lis.v1.score+json');
        return is_array($response['body'] ?? null) ? $response['body'] : [];
    }
}
