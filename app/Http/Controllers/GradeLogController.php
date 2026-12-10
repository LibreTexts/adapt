<?php

namespace App\Http\Controllers;

use App\Assignment;
use App\Course;
use App\Exceptions\Handler;
use App\GradeLog;
use App\Helpers\Helper;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Grade Tracking: the log of score changes for a course (Course Properties) or one assignment (Assignment
 * Information). Only the course's instructor and co-instructors can see it.
 */
class GradeLogController extends Controller
{
    const SORTS = [
        'date' => ['grade_logs.created_at', 'grade_logs.id'],
        'assignment' => ['assignments.name', 'grade_logs.created_at'],
        'question' => ['assignment_question.order', 'grade_logs.created_at'],
        'student' => ['students.last_name', 'students.first_name'],
        'changed_by' => ['changers.last_name', 'changers.first_name'],
        'method' => ['grade_logs.method', 'grade_logs.created_at'],
        'old_score' => ['grade_logs.old_score', 'grade_logs.created_at'],
        'new_score' => ['grade_logs.new_score', 'grade_logs.created_at'],
    ];

    public function course(Request $request, Course $course)
    {
        if (!$course->ownsCourseOrIsCoInstructor((int)$request->user()->id)) {
            return ['type' => 'error', 'message' => 'You are not allowed to see the grade log for this course.'];
        }
        return $this->respond($request, $course, null);
    }

    public function assignment(Request $request, Assignment $assignment)
    {
        if (!$assignment->course->ownsCourseOrIsCoInstructor((int)$request->user()->id)) {
            return ['type' => 'error', 'message' => 'You are not allowed to see the grade log for this assignment.'];
        }
        return $this->respond($request, $assignment->course, $assignment);
    }

    /**
     * A page of the log (or all of it as a CSV with ?download=1), with the choices for each filter.
     */
    private function respond(Request $request, Course $course, ?Assignment $assignment)
    {
        try {
            $time_zone = $request->user()->time_zone ?: 'America/Los_Angeles';
            $query = $this->filtered($request, $course, $assignment, $time_zone);
            [$sort_column, $then_by] = self::SORTS[$request->query('sort_by')] ?? self::SORTS['date'];
            $direction = $request->query('sort_desc', '1') === '0' ? 'asc' : 'desc';
            $query->orderBy($sort_column, $direction)->orderBy($then_by, $direction)->orderBy('grade_logs.id', $direction);

            if ($request->query('download')) {
                return $this->download($query->get(), $time_zone, $assignment ? $assignment->name : $course->name);
            }
            $per_page = in_array((int)$request->query('per_page'), [25, 50, 100]) ? (int)$request->query('per_page') : 50;
            $page = max(1, (int)$request->query('page', 1));
            $total = (clone $query)->count();
            $rows = $query->forPage($page, $per_page)->get();

            return ['type' => 'success',
                'rows' => $rows->map(function ($row) use ($time_zone) {
                    return $this->formatRow($row, $time_zone);
                })->values(),
                'total' => $total,
                'page' => $page,
                'per_page' => $per_page,
                'filters' => $this->filterOptions($course, $assignment)];
        } catch (Exception $e) {
            $h = new Handler(app());
            $h->report($e);
            return ['type' => 'error', 'message' => 'There was an error getting the grade log.  Please try again or contact us for assistance.'];
        }
    }

    private function base(Course $course, ?Assignment $assignment)
    {
        $query = DB::table('grade_logs')
            ->join('assignments', 'grade_logs.assignment_id', '=', 'assignments.id')
            ->join('users AS students', 'grade_logs.student_user_id', '=', 'students.id')
            ->leftJoin('users AS changers', 'grade_logs.changed_by_user_id', '=', 'changers.id')
            ->leftJoin('assignment_question', function ($join) {
                $join->on('assignment_question.assignment_id', '=', 'grade_logs.assignment_id')
                    ->on('assignment_question.question_id', '=', 'grade_logs.question_id');
            })
            ->leftJoin('questions', 'grade_logs.question_id', '=', 'questions.id');
        return $assignment
            ? $query->where('grade_logs.assignment_id', $assignment->id)
            : $query->where('grade_logs.course_id', $course->id);
    }

    private function filtered(Request $request, Course $course, ?Assignment $assignment, string $time_zone)
    {
        $query = $this->base($course, $assignment)->select('grade_logs.*',
            'assignments.name AS assignment_name',
            'assignment_question.order AS question_number',
            'questions.title AS question_title',
            'students.first_name AS student_first_name',
            'students.last_name AS student_last_name',
            'students.email AS student_email',
            'changers.first_name AS changer_first_name',
            'changers.last_name AS changer_last_name');
        if (!$assignment && $request->query('assignment_id')) {
            $query->where('grade_logs.assignment_id', (int)$request->query('assignment_id'));
        }
        if ($request->query('question_id') === 'total') {
            $query->whereNull('grade_logs.question_id');
        } else if ($request->query('question_id')) {
            $query->where('grade_logs.question_id', (int)$request->query('question_id'));
        }
        foreach (['student_user_id', 'changed_by_user_id'] as $column) {
            if ($request->query($column)) {
                $query->where("grade_logs.$column", (int)$request->query($column));
            }
        }
        if ($request->query('method') && isset(GradeLog::METHOD_LABELS[$request->query('method')])) {
            $query->where('grade_logs.method', $request->query('method'));
        }
        //dates are the viewer's days, stored in UTC
        foreach (['from' => 'startOfDay', 'to' => 'endOfDay'] as $key => $edge) {
            $date = $request->query($key);
            if ($date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $utc = Carbon::createFromFormat('Y-m-d', $date, $time_zone)->$edge()->setTimezone('UTC');
                $query->where('grade_logs.created_at', $key === 'from' ? '>=' : '<=', $utc);
            }
        }
        return $query;
    }

    private function formatRow($row, string $time_zone): array
    {
        return ['id' => $row->id,
            'date' => Carbon::parse($row->created_at, 'UTC')->setTimezone($time_zone)->format('n/j/y g:i A'),
            'assignment_id' => $row->assignment_id,
            'assignment' => $row->assignment_name,
            'question' => $this->questionLabel($row),
            'question_title' => $row->question_title,
            'student' => trim("$row->student_first_name $row->student_last_name"),
            'student_email' => $row->student_email,
            'changed_by' => $row->changed_by_user_id ? trim("$row->changer_first_name $row->changer_last_name") : 'Unknown',
            'method' => GradeLog::METHOD_LABELS[$row->method] ?? $row->method,
            'old_score' => $this->scoreLabel($row->old_score),
            'new_score' => $this->scoreLabel($row->new_score)];
    }

    private function questionLabel($row): string
    {
        if ($row->question_id === null) {
            return 'Assignment total';
        }
        return $row->question_number ? "Question #$row->question_number" : 'Removed question';
    }

    private function scoreLabel($score): string
    {
        return $score === null ? '—' : Helper::removeZerosAfterDecimal($score);
    }

    /**
     * Only people, assignments and questions that appear in this log, so every choice finds something.
     */
    private function filterOptions(Course $course, ?Assignment $assignment): array
    {
        $person = function ($id_column, $table) use ($course, $assignment) {
            return $this->base($course, $assignment)
                ->whereNotNull("grade_logs.$id_column")
                ->select("grade_logs.$id_column AS id", "$table.first_name", "$table.last_name")
                ->distinct()
                ->orderBy("$table.last_name")
                ->orderBy("$table.first_name")
                ->get()
                ->map(function ($user) {
                    return ['value' => $user->id, 'text' => trim("$user->first_name $user->last_name")];
                })->values();
        };
        $options = ['students' => $person('student_user_id', 'students'),
            'changed_by' => $person('changed_by_user_id', 'changers'),
            'methods' => $this->base($course, $assignment)
                ->select('grade_logs.method')
                ->distinct()
                ->pluck('method')
                ->filter(function ($method) {
                    return isset(GradeLog::METHOD_LABELS[$method]);
                })
                ->map(function ($method) {
                    return ['value' => $method, 'text' => GradeLog::METHOD_LABELS[$method]];
                })->sortBy('text')->values()];
        if ($assignment) {
            $questions = $this->base($course, $assignment)
                ->select('grade_logs.question_id', 'assignment_question.order')
                ->distinct()
                ->orderBy('assignment_question.order')
                ->get();
            $options['questions'] = $questions->map(function ($question) {
                return $question->question_id === null
                    ? ['value' => 'total', 'text' => 'Assignment total']
                    : ['value' => $question->question_id, 'text' => $question->order ? "Question #$question->order" : 'Removed question'];
            })->values();
        } else {
            $options['assignments'] = $this->base($course, null)
                ->select('assignments.id', 'assignments.name')
                ->distinct()
                ->orderBy('assignments.name')
                ->get()
                ->map(function ($assignment) {
                    return ['value' => $assignment->id, 'text' => $assignment->name];
                })->values();
        }
        return $options;
    }

    private function download($rows, string $time_zone, string $name)
    {
        $download_rows = [['Date', 'Assignment', 'Question', 'Student First Name', 'Student Last Name', 'Student Email',
            'Changed By', 'Method', 'Original Score', 'New Score']];
        foreach ($rows as $row) {
            $formatted = $this->formatRow($row, $time_zone);
            $download_rows[] = [$formatted['date'], $formatted['assignment'], $formatted['question'],
                $row->student_first_name, $row->student_last_name, $row->student_email,
                $formatted['changed_by'], $formatted['method'],
                $row->old_score === null ? '' : Helper::removeZerosAfterDecimal($row->old_score),
                $row->new_score === null ? '' : Helper::removeZerosAfterDecimal($row->new_score)];
        }
        $file_name = Helper::csvFileName("$name - Grade Tracking");
        return response()->streamDownload(function () use ($download_rows) {
            echo "\xEF\xBB\xBF"; //so Excel reads accents, as with the gradebook downloads
            $output = fopen('php://output', 'w');
            foreach ($download_rows as $download_row) {
                fputcsv($output, $download_row);
            }
            fclose($output);
        }, $file_name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
