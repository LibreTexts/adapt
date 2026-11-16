<?php

namespace App\Services\Canvas;

use App\Course;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;

/**
 * Puts a sync state's keys and values (CanvasSyncState) into words for instructors: the first-sync preview, the
 * "Recent changes" list and the emails.
 */
class CanvasSyncDescriber
{
    /** @var Course */
    private $course;

    /** @var string */
    private $time_zone;

    /** @var array|null [canvas section id => name] */
    private $section_names = null;

    /** @var array|null [canvas user id => name] */
    private $student_names = null;

    /**
     * @param Course $course
     * @param string|null $time_zone the reader's; the course owner's if not given
     */
    public function __construct(Course $course, ?string $time_zone = null)
    {
        $this->course = $course;
        $owner_time_zone = DB::table('users')->where('id', $course->user_id)->value('time_zone');
        $this->time_zone = $time_zone ?: ($owner_time_zone ?: 'America/Los_Angeles');
    }

    /**
     * @param string $item a state key
     * @return string
     */
    public function label(string $item): string
    {
        if ($item === 'published') {
            return 'Published (shown to students)';
        }
        if ($item === 'base') {
            return 'Dates for everyone';
        }
        if ($item === 'points') {
            return 'Points';
        }
        if ($item === 'lock_at') {
            return 'Available until (in Canvas)';
        }
        if ($item === 'name') {
            return 'Name in Canvas';
        }
        if (strpos($item, 'section:') === 0) {
            $id = substr($item, strlen('section:'));
            return 'Dates for section ' . ($this->_sectionNames()[$id] ?? "(Canvas section $id)");
        }
        if (strpos($item, 'groups:') === 0) {
            return 'Discuss-it groups';
        }
        if ($item === 'rubric') {
            return 'Rubric';
        }
        if ($item === 'grades') {
            return 'Grades in Canvas';
        }
        if ($item === 'rubric_results') {
            return 'Rubric results';
        }
        if (strpos($item, 'student:') === 0) {
            $id = substr($item, strlen('student:'));
            return 'Dates for ' . ($this->_studentNames()[$id] ?? "student (Canvas user $id)");
        }
        return $item;
    }

    /**
     * @param string $item
     * @param mixed $value
     * @return string
     */
    public function value(string $item, $value): string
    {
        if ($item === 'name') {
            return (string)$value;
        }
        if (strpos($item, 'groups:') === 0 || in_array($item, ['rubric', 'rubric_results', 'grades'])) {
            return $value === null ? '' : (string)$value;
        }
        if ($item === 'published') {
            return $value ? 'Yes' : 'No';
        }
        if ($item === 'lock_at') {
            return $value ? (string)$this->_date($value) : 'None';
        }
        if ($item === 'points') {
            return $value === null ? 'none' : rtrim(rtrim(number_format((float)$value, 2, '.', ''), '0'), '.');
        }
        if ($value === null) {
            return $item === 'base' ? 'Not assigned to everyone (only to the sections or students listed)' : 'Not assigned';
        }
        $available = $this->_date($value['unlock_at'] ?? null);
        $due = $this->_date($value['due_at'] ?? null);
        return ($available ? "Available $available" : 'Available right away') . ', ' . ($due ? "due $due" : 'no due date');
    }

    /**
     * @param string|null $date 'Y-m-d H:i' in UTC
     * @return string|null
     */
    private function _date(?string $date): ?string
    {
        if (!$date) {
            return null;
        }
        try {
            return Carbon::createFromFormat('Y-m-d H:i', $date, 'UTC')->setTimezone($this->time_zone)->format('M j, Y g:i A');
        } catch (Exception $e) {
            return $date;
        }
    }

    /**
     * @return array
     */
    private function _sectionNames(): array
    {
        if ($this->section_names === null) {
            $this->section_names = DB::table('sections')
                ->where('course_id', $this->course->id)
                ->whereNotNull('lms_section_id')
                ->pluck('name', 'lms_section_id')
                ->mapWithKeys(function ($name, $id) {
                    return [(string)$id => $name];
                })
                ->toArray();
        }
        return $this->section_names;
    }

    /**
     * @return array
     */
    private function _studentNames(): array
    {
        if ($this->student_names === null) {
            $this->student_names = DB::table('canvas_users')
                ->join('users', 'canvas_users.user_id', '=', 'users.id')
                ->join('enrollments', 'enrollments.user_id', '=', 'users.id')
                ->where('enrollments.course_id', $this->course->id)
                ->select('canvas_users.canvas_user_id', 'users.first_name', 'users.last_name')
                ->get()
                ->mapWithKeys(function ($row) {
                    return [(string)$row->canvas_user_id => trim("$row->first_name $row->last_name")];
                })
                ->toArray();
        }
        return $this->student_names;
    }
}
