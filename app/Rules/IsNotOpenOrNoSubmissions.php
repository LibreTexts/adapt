<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;
use Illuminate\Support\Facades\DB;

class IsNotOpenOrNoSubmissions implements Rule
{
    private $assign_tos;
    private $time_zone;

    /**
     * Create a new rule instance.
     *
     * @return void
     */
    public function __construct($assign_tos, ?string $time_zone = null)
    {
        $this->assign_tos = $assign_tos;
        $this->time_zone = $time_zone ?: (optional(request()->user())->time_zone ?: config('app.timezone'));
    }

    /**
     * Determine if the validation rule passes.
     *
     * @param string $attribute
     * @param mixed $value
     * @return bool
     */
    public function passes($attribute, $value)
    {

        // The form's dates are in the instructor's time zone, not the server's (UTC).
        $now = time();
        foreach ($this->assign_tos as $assign_to) {
            $available_from = $this->_timestamp($assign_to['available_from']);
            $due = $this->_timestamp($assign_to['due']);
            if ($available_from !== null && $due !== null && $available_from < $now && $due > $now) {
                return false;
            }
        }
        return true;
    }

    private function _timestamp(string $local_datetime): ?int
    {
        try {
            return (new \DateTime($local_datetime, new \DateTimeZone($this->time_zone)))->getTimestamp();
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Get the validation error message.
     *
     * @return string
     */
    public function message()
    {
        return "The total points can't be changed while the assignment is open.";
    }
}
