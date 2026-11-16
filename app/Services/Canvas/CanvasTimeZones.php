<?php

namespace App\Services\Canvas;

use App\Course;
use App\Exceptions\Handler;
use DateTime;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use IntlTimeZone;
use Throwable;

/**
 * ADAPT and Canvas both keep dates as moments (UTC), and the sync copies moments, so a due date is the same in both.
 * Each shows them in its own time zone, though: ADAPT in the instructor's ADAPT time zone, Canvas in the course's
 * (or the viewer's Canvas) time zone.  When those differ, the same due date shows different clock times, which looks
 * like the sync got it wrong; this says so up front.
 */
class CanvasTimeZones
{
    /** The Canvas course's time zone is asked for at most this often */
    const CACHE_SECONDS = 43200;

    /**
     * @param Course $course
     * @param string|null $adapt_time_zone the instructor's ADAPT time zone (users.time_zone)
     * @return string|null a sentence for the instructor when the Canvas course's time zone shows different clock
     *                     times from theirs in ADAPT; null when they're the same or Canvas's isn't known
     */
    public static function note(Course $course, ?string $adapt_time_zone): ?string
    {
        if (!$adapt_time_zone || !$course->lms_course_id) {
            return null;
        }
        //from the cache only: Canvas can be slow, and the page shouldn't wait for it.  When it isn't cached yet, it's
        //looked up after the response, and the note shows from the next load
        $cached = Cache::get(self::cacheKey($course));
        if ($cached === null) {
            $course_id = $course->id;
            dispatch(function () use ($course_id) {
                $course = Course::find($course_id);
                if ($course) {
                    CanvasTimeZones::canvasTimeZone($course);
                }
            })->afterResponse();
            return null;
        }
        $canvas_time_zone = $cached && in_array($cached, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) ? $cached : null;
        if (!$canvas_time_zone || self::sameClock($canvas_time_zone, $adapt_time_zone)) {
            return null;
        }
        return "Canvas shows this course's times in " . self::label($canvas_time_zone) . ', and ADAPT shows yours in '
            . self::label($adapt_time_zone) . '. The sync copies the same moment, so a due date can show a different '
            . 'clock time in each (for example, 9:00 AM in one and 8:00 AM in the other). That isn\'t a sync problem, '
            . 'and there\'s nothing to fix in Canvas.';
    }

    /**
     * @param Course $course
     * @return string|null the Canvas course's time zone, e.g. America/Los_Angeles
     */
    public static function canvasTimeZone(Course $course): ?string
    {
        $time_zone = Cache::remember(self::cacheKey($course), self::CACHE_SECONDS, function () use ($course) {
            try {
                $context = new CanvasCourseContext($course);
                $result = $context->api->getCourse((int)$context->lmsCourseId());
                $canvas_course = $result['message'] ?? null;
                return $result['type'] === 'success' && is_object($canvas_course) && !empty($canvas_course->time_zone)
                    ? (string)$canvas_course->time_zone
                    : '';
            } catch (Throwable $e) {
                (new Handler(app()))->report($e);
                return '';
            }
        });
        return $time_zone && in_array($time_zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) ? $time_zone : null;
    }

    /**
     * @param Course $course
     * @return string
     */
    public static function cacheKey(Course $course): string
    {
        return "canvas-course-time-zone-$course->id";
    }

    /**
     * Whether two time zones show the same clock times all year (e.g. America/Los_Angeles and US/Pacific).
     *
     * @param string $a
     * @param string $b
     * @return bool
     */
    public static function sameClock(string $a, string $b): bool
    {
        try {
            $zone_a = new DateTimeZone($a);
            $zone_b = new DateTimeZone($b);
        } catch (Throwable $e) {
            return true;
        }
        $year = (int)date('Y');
        foreach (["$year-01-15 12:00", "$year-07-15 12:00"] as $moment) {
            $when = new DateTime($moment, new DateTimeZone('UTC'));
            if ($zone_a->getOffset($when) !== $zone_b->getOffset($when)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param string $time_zone
     * @return string e.g. "Pacific Time (America/Los_Angeles)"
     */
    public static function label(string $time_zone): string
    {
        if (class_exists(IntlTimeZone::class)) {
            $intl = IntlTimeZone::createTimeZone($time_zone);
            $name = $intl ? $intl->getDisplayName(false, IntlTimeZone::DISPLAY_LONG_GENERIC, 'en_US') : '';
            if ($name && strpos($name, 'GMT') !== 0) {
                return "$name ($time_zone)";
            }
        }
        //without the intl extension: the usual US ones
        $names = ['America/Los_Angeles' => 'Pacific Time', 'US/Pacific' => 'Pacific Time',
            'America/Denver' => 'Mountain Time', 'US/Mountain' => 'Mountain Time', 'America/Boise' => 'Mountain Time',
            'America/Phoenix' => 'Mountain Time, no daylight saving', 'US/Arizona' => 'Mountain Time, no daylight saving',
            'America/Chicago' => 'Central Time', 'US/Central' => 'Central Time',
            'America/New_York' => 'Eastern Time', 'US/Eastern' => 'Eastern Time', 'America/Detroit' => 'Eastern Time',
            'America/Indiana/Indianapolis' => 'Eastern Time', 'America/Anchorage' => 'Alaska Time',
            'US/Alaska' => 'Alaska Time', 'Pacific/Honolulu' => 'Hawaii Time', 'US/Hawaii' => 'Hawaii Time'];
        return isset($names[$time_zone]) ? "{$names[$time_zone]} ($time_zone)" : $time_zone;
    }
}
