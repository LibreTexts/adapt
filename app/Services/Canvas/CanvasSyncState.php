<?php

namespace App\Services\Canvas;

use Carbon\Carbon;
use Exception;

/**
 * The state of one linked assignment, written the same way for both sides so they can be compared.  No database
 * or HTTP here, only arrays, so the rules can be tested on their own.
 *
 * A state is a flat array of keys:
 *   'published'                 bool     ADAPT "shown"  <-> Canvas "published"
 *   'base'                      ?array   ADAPT's "Everybody" (course) dates <-> Canvas's "Everyone"/"Everyone else"
 *                                        dates; null = assigned only to the sections/students below
 *                                        (Canvas: only_visible_to_overrides)
 *   'section:<canvas section>'  array    a section's dates
 *   'student:<canvas user>'     array    one student's dates
 *   'points'                    float    ADAPT's total points <-> Canvas's points possible (CanvasAssignmentSync
 *                                        decides whether a change from Canvas can be taken: CanvasPointsPull)
 * Dates are ['unlock_at' => 'Y-m-d H:i'|null, 'due_at' => 'Y-m-d H:i'|null] in UTC, to the minute (Canvas's
 * "11:59 PM" is stored as 23:59:59, ADAPT stores 23:59:00).  Canvas's lock_at is not synced: a locked external
 * tool assignment can't be opened from Canvas at all, which would stop students reviewing their work in ADAPT.
 *
 * Keys only one side can see (a Canvas section with no ADAPT section, a student who has never opened ADAPT) are
 * left out of both states, so they are never changed.
 */
class CanvasSyncState
{
    const ADAPT_WINS = 'adapt';
    const CANVAS_WINS = 'canvas';

    /**
     * @param string|null $date anything Carbon can read; ADAPT's 'Y-m-d H:i:s' is taken as UTC
     * @return string|null
     */
    public static function normalizeDate(?string $date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }
        try {
            return Carbon::parse($date, 'UTC')->setTimezone('UTC')->format('Y-m-d H:i');
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * @param string|null $date normalized
     * @return string|null ISO 8601 for Canvas
     */
    public static function toIso(?string $date): ?string
    {
        return $date === null ? null : Carbon::createFromFormat('Y-m-d H:i', $date, 'UTC')->format('Y-m-d\TH:i:00\Z');
    }

    /**
     * @param string|null $date normalized
     * @return string|null ADAPT's database format
     */
    public static function toMysql(?string $date): ?string
    {
        return $date === null ? null : $date . ':00';
    }

    /**
     * One value of a state read back from the database, in the same shape fromAdapt/fromCanvas build it.  MySQL's
     * JSON columns store object keys in their own order ({"due_at", "unlock_at"}), and values are compared with ===,
     * which for arrays includes the key order, so dates are put back as ['unlock_at', 'due_at'].
     *
     * @param mixed $value
     * @return mixed
     */
    public static function canonicalValue($value)
    {
        //points: always a float, as fromAdapt/fromCanvas make them.  Read back from the database, 10.0 comes back
        //as the integer 10, and 10 !== 10.0 would make both sides look changed (so a points change made in ADAPT
        //waited for the instructor, and "Keep ADAPT's" never stuck)
        if (is_int($value) || is_float($value)) {
            return round((float)$value, 2);
        }
        if (is_array($value) && (array_key_exists('unlock_at', $value) || array_key_exists('due_at', $value))) {
            return ['unlock_at' => $value['unlock_at'] ?? null, 'due_at' => $value['due_at'] ?? null];
        }
        return $value;
    }

    /**
     * A JSON value from the database (canvas_sync_pending's values), canonical.
     *
     * @param string|null $json
     * @return mixed
     */
    public static function decodeValue(?string $json)
    {
        return $json === null ? null : self::canonicalValue(json_decode($json, true));
    }

    /**
     * A whole state from the database (canvas_assignment_sync_states.state), canonical and sorted.
     *
     * @param string|null $json
     * @return array|null
     */
    public static function decodeState(?string $json): ?array
    {
        if (!$json) {
            return null;
        }
        $state = [];
        foreach (json_decode($json, true) ?: [] as $key => $value) {
            $state[$key] = self::canonicalValue($value);
        }
        return self::sortState($state);
    }

    /**
     * @param $unlock_at
     * @param $due_at
     * @return array
     */
    public static function dates($unlock_at, $due_at): array
    {
        return ['unlock_at' => self::normalizeDate($unlock_at), 'due_at' => self::normalizeDate($due_at)];
    }

    /**
     * The Canvas side, from a Canvas assignment fetched with include[]=overrides and override_assignment_dates=false.
     *
     * @param array $canvas_assignment decoded JSON (as an array)
     * @param array $managed_section_ids Canvas section ids that have an ADAPT section
     * @param array $managed_student_ids Canvas user ids that are ADAPT students in this course
     * @param array $group_members [canvas group id => [canvas user ids]], for group overrides
     * @return array ['state' => array, 'group_derived' => [student keys that come from a group override]]
     */
    public static function fromCanvas(array $canvas_assignment,
                                      array $managed_section_ids,
                                      array $managed_student_ids,
                                      array $group_members = []): array
    {
        $managed_section_ids = array_map('strval', $managed_section_ids);
        $managed_student_ids = array_map('strval', $managed_student_ids);
        $state = ['published' => (bool)($canvas_assignment['published'] ?? false)];
        $state['base'] = !empty($canvas_assignment['only_visible_to_overrides'])
            ? null
            : self::dates($canvas_assignment['unlock_at'] ?? null, $canvas_assignment['due_at'] ?? null);
        if (isset($canvas_assignment['points_possible'])) {
            $state['points'] = round((float)$canvas_assignment['points_possible'], 2);
        }
        $group_derived = [];
        $overrides = $canvas_assignment['overrides'] ?? [];
        //students named in an override come before groups: their own dates are the ones meant for them
        foreach ($overrides as $override) {
            $dates = self::dates($override['unlock_at'] ?? null, $override['due_at'] ?? null);
            if (isset($override['course_section_id'])) {
                $section_id = (string)$override['course_section_id'];
                if (in_array($section_id, $managed_section_ids, true)) {
                    $state["section:$section_id"] = $dates;
                }
            } else if (isset($override['student_ids'])) {
                foreach ($override['student_ids'] as $student_id) {
                    $student_id = (string)$student_id;
                    if (in_array($student_id, $managed_student_ids, true)) {
                        $state["student:$student_id"] = $dates;
                    }
                }
            }
        }
        foreach ($overrides as $override) {
            if (isset($override['group_id'])) {
                $dates = self::dates($override['unlock_at'] ?? null, $override['due_at'] ?? null);
                foreach ($group_members[(string)$override['group_id']] ?? [] as $student_id) {
                    $student_id = (string)$student_id;
                    $key = "student:$student_id";
                    if (in_array($student_id, $managed_student_ids, true) && !isset($state[$key])) {
                        $state[$key] = $dates;
                        $group_derived[] = $key;
                    }
                }
            }
        }
        return ['state' => self::sortState($state), 'group_derived' => $group_derived];
    }

    /**
     * The ADAPT side.
     *
     * @param bool $shown
     * @param array $timings [['group' => 'course'|'section'|'user', 'group_id' => int,
     *                         'available_from' => string, 'due' => string], ...] (one row per assign_to_group)
     * @param array $canvas_section_by_section_id [ADAPT section id => Canvas section id]
     * @param array $canvas_user_by_user_id [ADAPT user id => Canvas user id]
     * @param float|null $points
     * @return array ['state' => array, 'unmapped' => [descriptions of what couldn't be matched to Canvas]]
     */
    public static function fromAdapt(bool   $shown,
                                     array  $timings,
                                     array  $canvas_section_by_section_id,
                                     array  $canvas_user_by_user_id,
                                     ?float $points = null): array
    {
        $state = ['published' => $shown, 'base' => null];
        if ($points !== null) {
            $state['points'] = round($points, 2);
        }
        $unmapped = [];
        foreach ($timings as $timing) {
            $timing = (array)$timing;
            $dates = self::dates($timing['available_from'], $timing['due']);
            switch ($timing['group']) {
                case('course'):
                    $state['base'] = $dates;
                    break;
                case('section'):
                    if (isset($canvas_section_by_section_id[$timing['group_id']])) {
                        $state['section:' . $canvas_section_by_section_id[$timing['group_id']]] = $dates;
                    } else {
                        $unmapped[] = "section {$timing['group_id']}";
                    }
                    break;
                case('user'):
                    if (isset($canvas_user_by_user_id[$timing['group_id']])) {
                        $state['student:' . $canvas_user_by_user_id[$timing['group_id']]] = $dates;
                    } else {
                        $unmapped[] = "user {$timing['group_id']}";
                    }
                    break;
            }
        }
        return ['state' => self::sortState($state), 'unmapped' => $unmapped];
    }

    /**
     * Key by key: where the two sides agree, nothing to do.  Where only one side differs from the last agreed
     * state, that side was changed, so its value wins.  Where both differ (or there is no last agreed state),
     * $tie_breaker decides.  Points follow the same rule; CanvasAssignmentSync may still keep ADAPT's.
     *
     * @param array $adapt
     * @param array $canvas
     * @param array|null $last_agreed null the first time
     * @param string $tie_breaker self::ADAPT_WINS|self::CANVAS_WINS
     * @return array ['merged' => array, 'winners' => [key => 'agree'|'adapt'|'canvas']]
     */
    public static function merge(array $adapt, array $canvas, ?array $last_agreed, string $tie_breaker): array
    {
        $keys = array_unique(array_merge(array_keys($adapt), array_keys($canvas), array_keys($last_agreed ?? [])));
        $merged = [];
        $winners = [];
        foreach ($keys as $key) {
            $a = array_key_exists($key, $adapt) ? $adapt[$key] : null;
            $c = array_key_exists($key, $canvas) ? $canvas[$key] : null;
            if ($a === $c) {
                $value = $a;
                $winners[$key] = 'agree';
            } else if ($last_agreed === null) {
                $value = $tie_breaker === self::CANVAS_WINS ? $c : $a;
                $winners[$key] = $tie_breaker;
            } else {
                $s = array_key_exists($key, $last_agreed) ? $last_agreed[$key] : null;
                if ($a === $s) {
                    $value = $c;
                    $winners[$key] = self::CANVAS_WINS;
                } else if ($c === $s) {
                    $value = $a;
                    $winners[$key] = self::ADAPT_WINS;
                } else {
                    $value = $tie_breaker === self::CANVAS_WINS ? $c : $a;
                    $winners[$key] = $tie_breaker;
                }
            }
            if ($value !== null || $key === 'base') {
                $merged[$key] = $value;
            }
        }
        return ['merged' => self::sortState($merged), 'winners' => $winners];
    }

    /**
     * The keys whose values differ.
     *
     * @param array $from
     * @param array $to
     * @return array
     */
    public static function changedKeys(array $from, array $to): array
    {
        $changed = [];
        foreach (array_unique(array_merge(array_keys($from), array_keys($to))) as $key) {
            $f = array_key_exists($key, $from) ? $from[$key] : null;
            $t = array_key_exists($key, $to) ? $to[$key] : null;
            if ($f !== $t) {
                $changed[] = $key;
            }
        }
        return $changed;
    }

    /**
     * Students to give their own override in Canvas, grouped by their dates, so that students with the same
     * dates share one override.
     *
     * @param array $state
     * @return array [['dates' => [...], 'student_ids' => [...]], ...]
     */
    public static function studentOverrideGroups(array $state): array
    {
        $groups = [];
        foreach ($state as $key => $dates) {
            if (strpos($key, 'student:') === 0 && $dates !== null) {
                $signature = json_encode($dates);
                $groups[$signature]['dates'] = $dates;
                $groups[$signature]['student_ids'][] = substr($key, strlen('student:'));
            }
        }
        return array_values($groups);
    }

    /**
     * @param array $state
     * @return array keys sorted, dates in a fixed order, so equal states compare equal with ===
     */
    public static function sortState(array $state): array
    {
        foreach ($state as $key => $value) {
            if (is_array($value)) {
                $state[$key] = ['unlock_at' => $value['unlock_at'] ?? null, 'due_at' => $value['due_at'] ?? null];
            }
        }
        ksort($state);
        return $state;
    }
}
