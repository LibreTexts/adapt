<?php

namespace App\Http\Controllers;


use App\Exceptions\Handler;
use App\Assignment;
use App\Helpers\StudentAnonymizer;
use App\Mail\ContactGrader;
use \Exception;


use App\Http\Requests\Send;
use App\RegradeRequest;
use App\RegradeRequestMessage;
use App\Helpers\RegradeRequestMailer;
use App\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use App\Email;


class EmailController extends Controller
{
    /**
     * @param Send $request
     * @param Email $email
     * @return array
     * @throws Exception
     */
    public function send(Send $request, Email $email): array
    {
        $response['type'] = 'error';
        $response['message'] = 'We do not support that email type.';
        switch ($request->type) {
            case('contact_us'):
                $response = $this->contactUs($request, $email);
                break;
            case('contact_grader'):
                $response = $this->contactGrader($request, $email);
                break;

        }
        return $response;
    }

    /**
     * @param Send $request
     * @param Email $email
     * @return array
     * @throws Exception
     */
    public function contactGrader(Send $request, Email $email): array
    {
        $extra_params = $request->extraParams;
        $assignment_id = $extra_params['assignment_id'];
        $question_id = $extra_params['question_id'];
        $to_user_id = $request->to_user_id;
        $authorized = Gate::inspect('contactGrader', [$email, $to_user_id, $assignment_id, $question_id]);

        $response['type'] = 'error';
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        $data = $request->validated();
        $text = trim((string)($data['text'] ?? ''));
        $attachment = $request->attachment ?: null;
        if ($attachment && ($error = RegradeRequestMessage::attachmentError($attachment, (int)$assignment_id))) {
            $response['message'] = $error;
            return $response;
        }
        $attachment_filename = $attachment ? RegradeRequestMessage::cleanFilename($attachment['filename']) : null;
        try {
            DB::beginTransaction();
            //a student has one conversation per question: writing again adds to it, and opens it again if it was
            //resolved. It's recorded for the regrade request dashboard; the email still goes out as before.
            $student = $request->user();
            $regradeRequest = RegradeRequest::conversationFor($assignment_id, $question_id, $student->id);
            if ($regradeRequest) {
                $regradeRequest->reopenForReply();
                $regradeRequest->to_user_id = $to_user_id ?: $regradeRequest->to_user_id;
                $regradeRequest->save();
            } else {
                $regradeRequest = RegradeRequest::create([
                    'assignment_id' => $assignment_id,
                    'question_id' => $question_id,
                    'user_id' => $student->id,
                    'to_user_id' => $to_user_id ?: null,
                    'subject' => $data['subject'],
                    'message' => $text,
                    'status' => RegradeRequest::OPEN]);
            }
            RegradeRequestMessage::create([
                'regrade_request_id' => $regradeRequest->id,
                'user_id' => $student->id,
                'author_role' => RegradeRequestMessage::STUDENT,
                'message' => $text === '' ? null : $text,
                'attachment_s3_key' => $attachment ? $attachment['s3_key'] : null,
                'attachment_filename' => $attachment_filename]);
            //a grader who can't see names gets the student's stand-in name and no address to reply to;
            //they answer in ADAPT, which emails the student without the grader's name
            RegradeRequestMailer::toGrader($regradeRequest, $student, $data['subject'], $text, $request->getSchemeAndHttpHost(), $attachment_filename);
            DB::commit();
            $response['type'] = 'success';
            $response['message'] = 'Thank you for your message!  Please expect a response within 1 business day.';
        } catch (Exception $e) {
            DB::rollback();
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error sending the email.  Please try again.";
        }
        return $response;

    }

    /**
     * @param Send $request
     * @return array
     * @throws Exception
     */
    public function contactUs(Send $request): array
    {
        $response['type'] = 'error';
        $to_user_id = $request->to_user_id;
        if ((int)$to_user_id !== 0) {
            $response['message'] = 'You are not allowed to send that person an email.';
            return $response;
        }
        $data = $request->validated();

        try {
            $to_email = in_array($data['subject'], ['General Inquiry', 'Request Instructor Access Code'])
                ? 'jhalpern@libretexts.org'
                : 'adapt@libretexts.org';
            if ($data['subject'] === 'Request Instructor Access Code') {
                $data['text'] = "{$data['name']} from {$data['school']} with email {$data['email']} would like an instructor access code. --- {$data['text']}";
            }
            Mail::to($to_email)
                ->send(new \App\Mail\Email($data['subject'], $data['text'], $data['email'], $data['name']));

            $response['type'] = 'success';
            $response['message'] = 'Thank you for your message!  Please expect a response within 1 business day.';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error sending the email.  Please try again.";
        }
        return $response;
    }
}
