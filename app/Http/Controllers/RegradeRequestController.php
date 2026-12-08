<?php

namespace App\Http\Controllers;

use App\Helpers\StudentAnonymizer;

use App\Assignment;
use App\Course;
use App\Enrollment;
use App\Exceptions\Handler;
use App\Helpers\RegradeRequestMailer;
use App\Question;
use App\RegradeRequest;
use App\RegradeRequestMessage;
use App\Traits\DateFormatter;
use App\User;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class RegradeRequestController extends Controller
{
    use DateFormatter;

    /**
     * A date in the viewer's time zone, like 12/2/26 7:05 PM.
     */
    private function localDate(?string $datetime): ?string
    {
        if (!$datetime) {
            return null;
        }
        return $this->convertUTCMysqlFormattedDateToHumanReadableLocalDateAndTime($datetime, request()->user()->time_zone ?: 'UTC', 'n/j/y g:i A');
    }

    /**
     * The course's regrade requests, newest first, for the grader dashboard.
     * Graders don't see assignments they're blocked from, or student names on assignments that hide them.
     *
     * @param Request $request
     * @param Course $course
     * @param RegradeRequest $regradeRequest
     * @return array
     * @throws Exception
     */
    public function index(Request $request, Course $course, RegradeRequest $regradeRequest): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('viewAny', [$regradeRequest, $course]);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        try {
            $user = $request->user();
            $is_grader = !$course->ownsCourseOrIsCoInstructor($user->id);
            $query = DB::table('regrade_requests')
                ->join('assignments', 'regrade_requests.assignment_id', '=', 'assignments.id')
                ->join('assignment_question', function ($join) {
                    $join->on('assignment_question.assignment_id', '=', 'regrade_requests.assignment_id')
                        ->on('assignment_question.question_id', '=', 'regrade_requests.question_id');
                })
                ->join('users as students', 'regrade_requests.user_id', '=', 'students.id')
                ->leftJoin('users as recipients', 'regrade_requests.to_user_id', '=', 'recipients.id')
                ->leftJoin('users as resolvers', 'regrade_requests.resolved_by_user_id', '=', 'resolvers.id')
                ->where('assignments.course_id', $course->id)
                ->select('regrade_requests.*',
                    'assignments.name as assignment_name',
                    'assignments.graders_can_see_student_names',
                    'assignment_question.order as question_number',
                    DB::raw("CONCAT(students.first_name, ' ', students.last_name) as student_name"),
                    DB::raw("CONCAT(recipients.first_name, ' ', recipients.last_name) as sent_to"),
                    DB::raw("CONCAT(resolvers.first_name, ' ', resolvers.last_name) as resolved_by"))
                ->orderBy('regrade_requests.created_at', 'desc');
            if ($is_grader) {
                $accessible_assignment_ids = array_keys(array_filter($course->accessbileAssignmentsByGrader($user->id)));
                $query->whereIn('regrade_requests.assignment_id', $accessible_assignment_ids);
            }
            $rows = $query->get();
            //graders who can't see names get the same stand-in names the Open Grader shows them
            $stand_in_names = [];
            if ($is_grader) {
                foreach ($rows->where('graders_can_see_student_names', 0)->groupBy('assignment_id') as $assignment_id => $assignment_rows) {
                    $stand_in_names[$assignment_id] = StudentAnonymizer::names($assignment_id, $assignment_rows->pluck('user_id')->toArray());
                }
            }
            //how long each conversation is and who wrote last, so the dashboard can show replies waiting
            $latest = [];
            if ($rows->count()) {
                $counts = DB::table('regrade_request_messages')
                    ->whereIn('regrade_request_id', $rows->pluck('id'))
                    ->groupBy('regrade_request_id')
                    ->select('regrade_request_id', DB::raw('COUNT(*) AS message_count'), DB::raw('MAX(id) AS last_id'))
                    ->get()
                    ->keyBy('regrade_request_id');
                $last_messages = DB::table('regrade_request_messages')
                    ->whereIn('id', $counts->pluck('last_id'))
                    ->get()
                    ->keyBy('regrade_request_id');
                foreach ($counts as $regrade_request_id => $count) {
                    $latest[$regrade_request_id] = ['message_count' => (int)$count->message_count,
                        'last_message' => $last_messages[$regrade_request_id] ?? null];
                }
            }
            $regrade_requests = [];
            foreach ($rows as $regrade_request) {
                $last_message = $latest[$regrade_request->id]['last_message'] ?? null;
                $hide_name = $is_grader && !$regrade_request->graders_can_see_student_names;
                $regrade_requests[] = [
                    'id' => $regrade_request->id,
                    'assignment_id' => $regrade_request->assignment_id,
                    'assignment_name' => $regrade_request->assignment_name,
                    'question_id' => $regrade_request->question_id,
                    'question_number' => $regrade_request->question_number,
                    'student_user_id' => $regrade_request->user_id,
                    'student_name' => $hide_name
                        ? $stand_in_names[$regrade_request->assignment_id][(int)$regrade_request->user_id]['name']
                        : $regrade_request->student_name,
                    'student_name_is_stand_in' => $hide_name,
                    'subject' => $regrade_request->subject,
                    'message' => $regrade_request->message,
                    'sent_to' => $regrade_request->sent_to,
                    'status' => $regrade_request->status,
                    'response' => $regrade_request->response,
                    'resolved_by' => $regrade_request->resolved_by,
                    'resolved_at' => $regrade_request->resolved_at,
                    'resolved_at_formatted' => $this->localDate($regrade_request->resolved_at),
                    'created_at' => $regrade_request->created_at,
                    'created_at_formatted' => $this->localDate($regrade_request->created_at),
                    'message_count' => $latest[$regrade_request->id]['message_count'] ?? 1,
                    'last_from' => $last_message ? $last_message->author_role : RegradeRequestMessage::STUDENT,
                    'last_message' => $last_message ? $last_message->message : $regrade_request->message,
                    'last_message_has_attachment' => $last_message && $last_message->attachment_s3_key,
                    'last_message_at_formatted' => $this->localDate($last_message ? $last_message->created_at : $regrade_request->created_at),
                    'open_grader_url' => "/assignments/$regrade_request->assignment_id/grading/$regrade_request->question_id/$regrade_request->user_id"
                ];
            }
            $response['regrade_requests'] = $regrade_requests;
            $response['type'] = 'success';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error getting the requests.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * Marks a request resolved, with an optional reply, and emails the student (without saying who resolved it).
     *
     * @param Request $request
     * @param RegradeRequest $regradeRequest
     * @return array
     * @throws Exception
     */
    public function resolve(Request $request, RegradeRequest $regradeRequest): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('resolve', $regradeRequest);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        $request->validate(['response' => 'nullable|string|max:5000']);
        if ($regradeRequest->status === RegradeRequest::RESOLVED) {
            $response['message'] = 'This request has already been resolved.';
            return $response;
        }
        try {
            DB::beginTransaction();
            $reply = trim((string)$request->response);
            if ($reply !== '') {
                RegradeRequestMessage::create([
                    'regrade_request_id' => $regradeRequest->id,
                    'user_id' => $request->user()->id,
                    'author_role' => RegradeRequestMessage::GRADER,
                    'message' => $reply]);
                $regradeRequest->response = $reply;
            }
            $regradeRequest->status = RegradeRequest::RESOLVED;
            $regradeRequest->resolved_by_user_id = $request->user()->id;
            $regradeRequest->resolved_at = now();
            $regradeRequest->save();
            RegradeRequestMailer::toStudent($regradeRequest, $reply, true, false, $request->getSchemeAndHttpHost());
            DB::commit();
            $response['type'] = 'success';
            $response['message'] = 'The request has been resolved and the student has been emailed.';
        } catch (Exception $e) {
            DB::rollback();
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error resolving the request.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * Opens a resolved request again, for one resolved by mistake. The reply is kept.
     *
     * @param RegradeRequest $regradeRequest
     * @return array
     * @throws Exception
     */
    public function reopen(RegradeRequest $regradeRequest): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('resolve', $regradeRequest);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        if ($regradeRequest->status === RegradeRequest::OPEN) {
            $response['message'] = 'This request is already open.';
            return $response;
        }
        if (RegradeRequest::openRequestExists($regradeRequest->assignment_id, $regradeRequest->question_id, $regradeRequest->user_id)) {
            $response['message'] = 'The student already has another open request for this question.';
            return $response;
        }
        try {
            $regradeRequest->status = RegradeRequest::OPEN;
            $regradeRequest->resolved_by_user_id = null;
            $regradeRequest->resolved_at = null;
            $regradeRequest->save();
            $response['type'] = 'success';
            $response['message'] = 'The request has been reopened.';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error reopening the request.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * A student's own requests in the course, newest first. Who resolved them isn't shown.
     *
     * @param Request $request
     * @param Course $course
     * @param RegradeRequest $regradeRequest
     * @return array
     * @throws Exception
     */
    public function mine(Request $request, Course $course, RegradeRequest $regradeRequest): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('viewOwn', [$regradeRequest, $course]);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        try {
            $response['regrade_requests'] = $this->studentRequests($request->user()->id, $course->id);
            $response['type'] = 'success';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error getting your requests.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * A student's own messages to their grader about one question, newest first: shown on the question page, which is
     * all a student in an LMS course ever sees.
     *
     * @param Request $request
     * @param Assignment $assignment
     * @param Question $question
     * @param RegradeRequest $regradeRequest
     * @return array
     * @throws Exception
     */
    public function mineForQuestion(Request $request, Assignment $assignment, Question $question, RegradeRequest $regradeRequest): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('viewOwn', [$regradeRequest, $assignment->course]);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        try {
            $response['regrade_requests'] = $this->studentRequests($request->user()->id, $assignment->course_id, $assignment->id, $question->id);
            $response['type'] = 'success';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error getting your messages.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * One student's requests about one question, newest first, for the box in the open grader.
     *
     * @param Assignment $assignment
     * @param Question $question
     * @param User $student
     * @param RegradeRequest $regradeRequest
     * @return array
     * @throws Exception
     */
    public function forStudent(Assignment $assignment, Question $question, User $student, RegradeRequest $regradeRequest): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('viewForStudent', [$regradeRequest, $assignment]);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        try {
            $requests = DB::table('regrade_requests')
                ->leftJoin('users as resolvers', 'regrade_requests.resolved_by_user_id', '=', 'resolvers.id')
                ->where('regrade_requests.assignment_id', $assignment->id)
                ->where('regrade_requests.question_id', $question->id)
                ->where('regrade_requests.user_id', $student->id)
                ->select('regrade_requests.id',
                    'regrade_requests.message',
                    'regrade_requests.status',
                    'regrade_requests.response',
                    'regrade_requests.created_at',
                    'regrade_requests.resolved_at',
                    DB::raw("CONCAT(resolvers.first_name, ' ', resolvers.last_name) AS resolved_by"))
                ->orderBy('regrade_requests.created_at', 'desc')
                ->orderBy('regrade_requests.id', 'desc')
                ->get();
            $student_name = StudentAnonymizer::hiddenFrom(request()->user(), $assignment)
                ? StudentAnonymizer::fullName($assignment->id, $student->id)
                : $student->first_name . ' ' . $student->last_name;
            $threads = $this->threads($requests->pluck('id')->all(),
                array_fill_keys($requests->pluck('id')->all(), $student_name));
            foreach ($requests as $one_request) {
                $one_request->created_at_formatted = $this->localDate($one_request->created_at);
                $one_request->resolved_at_formatted = $this->localDate($one_request->resolved_at);
                $one_request->messages = $threads[$one_request->id];
            }
            $response['regrade_requests'] = $requests;
            $response['type'] = 'success';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error getting the student's messages.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * The open grader's list of this assignment's open requests: one row per request, in question order, so a grader
     * can go straight to that student on that question. Only students the viewer grades are listed (a grader sees
     * the sections they grade, as in the open grader), and a grader who can't see names gets the same stand-in names
     * the open grader shows them.
     *
     * @param Request $request
     * @param Assignment $assignment
     * @param RegradeRequest $regradeRequest
     * @param Enrollment $enrollment
     * @return array
     * @throws Exception
     */
    public function openForAssignment(Request $request, Assignment $assignment, RegradeRequest $regradeRequest, Enrollment $enrollment): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('viewForStudent', [$regradeRequest, $assignment]);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        try {
            $user = $request->user();
            $role = (int)$user->role;
            $course = $assignment->course;
            //the same students the open grader lists for "all sections" (GradingController@index)
            $gradable_users = $enrollment->getEnrolledUsersByRoleCourseSection($role, $course, 0);
            if ($role === 4) {
                $access_level_override = $assignment->graders()
                    ->where('assignment_grader_access.user_id', $user->id)
                    ->first();
                if ($access_level_override && $access_level_override->pivot->access_level) {
                    $gradable_users = $course->enrolledUsers;
                }
            }
            $gradable_user_ids = $gradable_users->pluck('id')->map(function ($id) {
                return (int)$id;
            })->all();

            $rows = DB::table('regrade_requests')
                ->join('assignment_question', function ($join) {
                    $join->on('assignment_question.assignment_id', '=', 'regrade_requests.assignment_id')
                        ->on('assignment_question.question_id', '=', 'regrade_requests.question_id');
                })
                ->join('users as students', 'regrade_requests.user_id', '=', 'students.id')
                ->where('regrade_requests.assignment_id', $assignment->id)
                ->where('regrade_requests.status', RegradeRequest::OPEN)
                ->whereIn('regrade_requests.user_id', $gradable_user_ids)
                ->select('regrade_requests.id',
                    'regrade_requests.question_id',
                    'regrade_requests.user_id',
                    'regrade_requests.message',
                    'regrade_requests.created_at',
                    'assignment_question.order as question_number',
                    'students.first_name',
                    'students.last_name')
                ->orderBy('assignment_question.order')
                ->orderBy('regrade_requests.created_at')
                ->get();

            $hide_names = $role === 4 && !$assignment->graders_can_see_student_names;
            $stand_in_names = $hide_names && $rows->isNotEmpty()
                ? StudentAnonymizer::names($assignment->id, $rows->pluck('user_id')->all())
                : [];
            $response['open_requests'] = $rows->map(function ($row) use ($hide_names, $stand_in_names) {
                $name = $hide_names
                    ? $stand_in_names[(int)$row->user_id]['first_name'] . ' ' . $stand_in_names[(int)$row->user_id]['last_name']
                    : "$row->first_name $row->last_name";
                return ['id' => (int)$row->id,
                    'question_id' => (int)$row->question_id,
                    'question_number' => (int)$row->question_number,
                    'student_user_id' => (int)$row->user_id,
                    'student_name' => $name,
                    'message' => $row->message,
                    'created_at_formatted' => $this->localDate($row->created_at)];
            })->values();
            $response['type'] = 'success';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error getting the open requests.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * How many open requests each question of an assignment has, in question order, for the open grader.
     *
     * @param Assignment $assignment
     * @param RegradeRequest $regradeRequest
     * @return array
     * @throws Exception
     */
    public function openCountsByQuestion(Assignment $assignment, RegradeRequest $regradeRequest): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('viewForStudent', [$regradeRequest, $assignment]);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        try {
            $response['open_counts'] = DB::table('regrade_requests')
                ->join('assignment_question', function ($join) {
                    $join->on('assignment_question.assignment_id', '=', 'regrade_requests.assignment_id')
                        ->on('assignment_question.question_id', '=', 'regrade_requests.question_id');
                })
                ->where('regrade_requests.assignment_id', $assignment->id)
                ->where('regrade_requests.status', RegradeRequest::OPEN)
                ->groupBy('regrade_requests.question_id', 'assignment_question.order')
                ->orderBy('assignment_question.order')
                ->select('regrade_requests.question_id',
                    'assignment_question.order as question_number',
                    DB::raw('COUNT(*) AS open_count'))
                ->get()
                ->map(function ($row) {
                    return ['question_id' => (int)$row->question_id,
                        'question_number' => (int)$row->question_number,
                        'open_count' => (int)$row->open_count];
                });
            $response['type'] = 'success';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error getting the open requests.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * Adds a message to a conversation, with an optional file.
     *
     * From the student: opens the conversation again if it was resolved, and emails the grader.
     * From someone who can grade the assignment: emails the student, without the grader's name. With resolve, it also
     * resolves the request; otherwise it stays as it is.
     *
     * @param Request $request
     * @param RegradeRequest $regradeRequest
     * @return array
     * @throws Exception
     */
    public function reply(Request $request, RegradeRequest $regradeRequest): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('reply', $regradeRequest);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        $request->validate([
            'message' => 'nullable|string|max:5000',
            'attachment' => 'nullable|array',
            'attachment.s3_key' => 'required_with:attachment|string|max:255',
            'attachment.filename' => 'required_with:attachment|string|max:255',
            'resolve' => 'nullable|boolean']);
        $user = $request->user();
        $text = trim((string)$request->message);
        $attachment = $request->attachment ?: null;
        if ($text === '' && !$attachment) {
            $response['message'] = 'Please write a message or attach a file.';
            return $response;
        }
        if ($attachment && ($error = RegradeRequestMessage::attachmentError($attachment, $regradeRequest->assignment_id))) {
            $response['message'] = $error;
            return $response;
        }
        $from_student = (int)$user->id === (int)$regradeRequest->user_id;
        if ($from_student
            && $regradeRequest->status === RegradeRequest::RESOLVED
            && RegradeRequest::openRequestExists($regradeRequest->assignment_id, $regradeRequest->question_id, $regradeRequest->user_id)) {
            //only possible with requests from before conversations: the student replies in the open one
            $response['message'] = 'You have a newer conversation about this question.  Please reply there.';
            return $response;
        }
        try {
            DB::beginTransaction();
            $attachment_filename = $attachment ? RegradeRequestMessage::cleanFilename($attachment['filename']) : null;
            //a student who wrote last and hasn't heard back is adding to their message, not replying
            $adding = $from_student && RegradeRequestMessage::where('regrade_request_id', $regradeRequest->id)
                    ->orderBy('created_at', 'desc')->orderBy('id', 'desc')
                    ->value('author_role') !== RegradeRequestMessage::GRADER;
            RegradeRequestMessage::create([
                'regrade_request_id' => $regradeRequest->id,
                'user_id' => $user->id,
                'author_role' => $from_student ? RegradeRequestMessage::STUDENT : RegradeRequestMessage::GRADER,
                'message' => $text === '' ? null : $text,
                'attachment_s3_key' => $attachment ? $attachment['s3_key'] : null,
                'attachment_filename' => $attachment_filename]);
            if ($from_student) {
                $reopened = $regradeRequest->status === RegradeRequest::RESOLVED;
                $regradeRequest->reopenForReply();
                $regradeRequest->save();
                RegradeRequestMailer::toGrader($regradeRequest,
                    $user,
                    'Re: ' . $regradeRequest->subject,
                    $text,
                    $request->getSchemeAndHttpHost(),
                    $attachment_filename);
                $what = $adding ? 'message' : 'reply';
                $response['message'] = $reopened
                    ? "Your $what has been sent to your grader, and your request is open again."
                    : "Your $what has been sent to your grader.";
            } else {
                if ($text !== '') {
                    $regradeRequest->response = $text;
                }
                $resolving = $request->resolve && $regradeRequest->status === RegradeRequest::OPEN;
                if ($resolving) {
                    $regradeRequest->status = RegradeRequest::RESOLVED;
                    $regradeRequest->resolved_by_user_id = $user->id;
                    $regradeRequest->resolved_at = now();
                }
                $regradeRequest->save();
                RegradeRequestMailer::toStudent($regradeRequest, $text, $resolving, (bool)$attachment, $request->getSchemeAndHttpHost());
                $response['message'] = $resolving
                    ? 'Your reply has been sent and the request has been resolved.'
                    : 'Your reply has been sent to the student.';
            }
            DB::commit();
            $response['type'] = 'success';
        } catch (Exception $e) {
            DB::rollback();
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error sending your reply.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * A short-lived link to a file in a conversation, for the student or anyone who can grade the assignment.
     *
     * @param RegradeRequestMessage $regradeRequestMessage
     * @return array
     * @throws Exception
     */
    public function attachment(RegradeRequestMessage $regradeRequestMessage): array
    {
        $response['type'] = 'error';
        $authorized = Gate::inspect('viewAttachment', $regradeRequestMessage->regradeRequest);
        if (!$authorized->allowed()) {
            $response['message'] = $authorized->message();
            return $response;
        }
        if (!$regradeRequestMessage->attachment_s3_key) {
            $response['message'] = 'This message has no file.';
            return $response;
        }
        try {
            $response['url'] = Storage::disk('s3')->temporaryUrl(
                $regradeRequestMessage->attachment_s3_key,
                now()->addMinutes(30),
                ['ResponseContentDisposition' => RegradeRequestMessage::contentDisposition($regradeRequestMessage->attachment_filename)]);
            $response['type'] = 'success';
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            $response['message'] = "There was an error opening the file.  Please try again or contact us for assistance.";
        }
        return $response;
    }

    /**
     * The messages of each conversation, oldest first, keyed by request id.
     *
     * Students see "You" and "Your grader". People who grade see the student's name (or the open grader's stand-in name
     * when they can't see names) and the grader's name.
     *
     * @param array $regrade_request_ids
     * @param array $student_names request id => what to call the student, for people who grade; empty for the student
     * @return array
     */
    private function threads(array $regrade_request_ids, array $student_names = []): array
    {
        $for_student = !$student_names;
        $threads = array_fill_keys($regrade_request_ids, []);
        if (!$regrade_request_ids) {
            return $threads;
        }
        $messages = DB::table('regrade_request_messages')
            ->leftJoin('users', 'regrade_request_messages.user_id', '=', 'users.id')
            ->whereIn('regrade_request_id', $regrade_request_ids)
            ->select('regrade_request_messages.*',
                DB::raw("CONCAT(users.first_name, ' ', users.last_name) AS author_name"))
            ->orderBy('regrade_request_messages.created_at')
            ->orderBy('regrade_request_messages.id')
            ->get();
        foreach ($messages as $message) {
            $from_student = $message->author_role === RegradeRequestMessage::STUDENT;
            if ($for_student) {
                $author = $from_student ? 'You' : 'Your grader';
            } else {
                $author = $from_student
                    ? ($student_names[$message->regrade_request_id] ?? 'Student')
                    : ($message->author_name ?: 'Grader');
            }
            $threads[$message->regrade_request_id][] = [
                'id' => $message->id,
                'author_role' => $message->author_role,
                'author' => $author,
                'message' => $message->message,
                'attachment_filename' => $message->attachment_s3_key ? $message->attachment_filename : null,
                'created_at' => $message->created_at,
                'created_at_formatted' => $this->localDate($message->created_at)];
        }
        return $threads;
    }

    /**
     * A student's requests in a course (or for one question), newest first, without who resolved them.
     */
    private function studentRequests(int $user_id, int $course_id, ?int $assignment_id = null, ?int $question_id = null)
    {
        $requests = DB::table('regrade_requests')
            ->join('assignments', 'regrade_requests.assignment_id', '=', 'assignments.id')
            ->join('assignment_question', function ($join) {
                $join->on('assignment_question.assignment_id', '=', 'regrade_requests.assignment_id')
                    ->on('assignment_question.question_id', '=', 'regrade_requests.question_id');
            })
            ->where('assignments.course_id', $course_id)
            ->where('regrade_requests.user_id', $user_id)
            ->when($assignment_id, function ($query) use ($assignment_id) {
                $query->where('regrade_requests.assignment_id', $assignment_id);
            })
            ->when($question_id, function ($query) use ($question_id) {
                $query->where('regrade_requests.question_id', $question_id);
            })
            ->select('regrade_requests.id',
                'regrade_requests.assignment_id',
                'regrade_requests.question_id',
                'regrade_requests.message',
                'regrade_requests.status',
                'regrade_requests.response',
                'regrade_requests.resolved_at',
                'regrade_requests.created_at',
                'assignments.name as assignment_name',
                'assignment_question.order as question_number')
            ->orderBy('regrade_requests.created_at', 'desc')
            ->orderBy('regrade_requests.id', 'desc')
            ->get();
        $threads = $this->threads($requests->pluck('id')->all());
        foreach ($requests as $one_request) {
            $one_request->messages = $threads[$one_request->id];
            $one_request->question_url = "/assignments/$one_request->assignment_id/questions/view/$one_request->question_id";
            $one_request->created_at_formatted = $this->localDate($one_request->created_at);
            $one_request->resolved_at_formatted = $this->localDate($one_request->resolved_at);
        }
        return $requests;
    }
}
