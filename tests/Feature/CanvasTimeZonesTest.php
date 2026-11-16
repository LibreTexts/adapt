<?php

namespace Tests\Feature;

use App\Services\Canvas\CanvasTimeZones;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A note when the Canvas course shows times in another time zone than the instructor's in ADAPT
 * (App\Services\Canvas\CanvasTimeZones).
 */
class CanvasTimeZonesTest extends TestCase
{
    use CanvasSyncSetup;

    public function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Cache::flush();
        $this->setUpCanvasCourse();
        $this->canvas_responses['GET /api/v1/courses/100'] = ['id' => 100, 'time_zone' => 'America/Los_Angeles'];
    }

    private function setTimeZone(string $time_zone): void
    {
        DB::table('users')->where('id', $this->instructor->id)->update(['time_zone' => $time_zone]);
        $this->instructor->refresh();
    }

    #[Test]
    public function different_time_zones_get_a_note_in_the_sync_status()
    {
        $this->setTimeZone('America/Denver');
        //looked up after a response; the note shows from the next load
        CanvasTimeZones::canvasTimeZone($this->course);
        $note = $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->json('time_zone_note');
        $this->assertStringContainsString('America/Los_Angeles', $note);
        $this->assertStringContainsString('America/Denver', $note);
    }

    #[Test]
    public function the_same_clock_times_get_no_note()
    {
        $this->setTimeZone('US/Pacific');
        CanvasTimeZones::canvasTimeZone($this->course);
        $this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}")
            ->assertJson(['time_zone_note' => null]);
    }

    #[Test]
    public function canvas_is_asked_at_most_twice_a_day()
    {
        $this->setTimeZone('America/Denver');
        CanvasTimeZones::canvasTimeZone($this->course);
        CanvasTimeZones::canvasTimeZone($this->course);
        $this->assertEquals(1, collect($this->canvas_requests)->where('request', 'GET /api/v1/courses/100')->count());
    }

    #[Test]
    public function zones_with_the_same_offsets_all_year_count_as_the_same()
    {
        $this->assertTrue(CanvasTimeZones::sameClock('America/Los_Angeles', 'US/Pacific'));
        $this->assertFalse(CanvasTimeZones::sameClock('America/Denver', 'America/Phoenix'));
    }
}
