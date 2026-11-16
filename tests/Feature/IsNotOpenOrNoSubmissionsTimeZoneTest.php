<?php

namespace Tests\Feature;

use App\Rules\IsNotOpenOrNoSubmissions;
use Tests\TestCase;

class IsNotOpenOrNoSubmissionsTimeZoneTest extends TestCase
{
    private function localIn(string $time_zone, string $modify): array
    {
        $dt = new \DateTime('now', new \DateTimeZone($time_zone));
        $dt->modify($modify);
        return [$dt->format('Y-m-d'), $dt->format('g:i A')];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function an_assignment_that_opens_later_today_in_the_instructors_time_zone_is_not_open()
    {
        [$date, $time] = $this->localIn('America/Los_Angeles', '+4 hours');
        [$due_date, $due_time] = $this->localIn('America/Los_Angeles', '+8 days');
        $rule = new IsNotOpenOrNoSubmissions([[
            'available_from' => "$date $time",
            'due' => "$due_date $due_time"]], 'America/Los_Angeles');
        $this->assertTrue($rule->passes('total_points', 20));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function an_assignment_that_opened_earlier_in_the_instructors_time_zone_is_open()
    {
        [$date, $time] = $this->localIn('America/Los_Angeles', '-1 hour');
        [$due_date, $due_time] = $this->localIn('America/Los_Angeles', '+8 days');
        $rule = new IsNotOpenOrNoSubmissions([[
            'available_from' => "$date $time",
            'due' => "$due_date $due_time"]], 'America/Los_Angeles');
        $this->assertFalse($rule->passes('total_points', 20));
    }
}
