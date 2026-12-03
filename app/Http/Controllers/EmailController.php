<?php

namespace App\Http\Controllers;


use App\Exceptions\Handler;
use App\Assignment;
use App\Helpers\StudentAnonymizer;
use App\Mail\ContactGrader;
use \Exception;


use App\Http\Requests\Send;
use App\RegradeRequest;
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
        if (RegradeRequest::openRequestExists($assignment_id, $question_id, $request->user()->id)) {
            $response['message'] = "You already have an open request for this question.  You'll get an email when your grader responds to it.";
            return $response;
        }
        try {
            DB::beginTransaction();
            //recorded for the regrade request dashboard; the email still goes out as before
            RegradeRequest::create([
                'assignment_id' => $assignment_id,
                'question_id' => $question_id,
                'user_id' => $request->user()->id,
                'to_user_id' => $to_user_id ?: null,
                'subject' => $data['subject'],
                'message' => $data['text'],
                'status' => RegradeRequest::OPEN]);
            $recipient = User::find($to_user_id);
            $to_email = $recipient->email;
            $from_name = $request->user()->first_name . ' ' . $request->user()->last_name;
            //a grader who can't see names gets the student's stand-in name and no address to reply to;
            //they answer with Resolve, which emails the student without the grader's name
            $assignment = Assignment::find($assignment_id);
            $anonymous = StudentAnonymizer::hiddenFrom($recipient, $assignment);
            if ($anonymous) {
                $from_name = StudentAnonymizer::fullName($assignment_id, $request->user()->id);
            }
            $from_email = $request->user()->email;
            $student_user_id = Auth::user()->id;
            if ( $request->user()->fake_student){
                $from_email = 'fake@fake.com';
            }
            $link = $request->getSchemeAndHttpHost() . "/assignments/$assignment_id/grading/$question_id/$student_user_id";
            Mail::to($to_email)
                ->send(new ContactGrader($data['subject'], $data['text'], $from_email, $from_name, $link, $anonymous));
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
