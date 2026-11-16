<?php

namespace Tests\Feature;

use App\Assignment;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Linking an assignment or course to the LMS again finds the LMS assignment it was linked to before by its id, even
 * if it was renamed there; the " (ADAPT)" name match is only the fallback.
 */
class RelinkLmsAssignmentTest extends TestCase
{
    use CanvasSyncSetup;

    public function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->setUpCanvasCourse();
    }

    #[Test]
    public function unlinking_a_course_remembers_each_assignment_s_lms_assignment()
    {
        $this->actingAs($this->instructor)
            ->patchJson("/api/courses/{$this->course->id}/unlink-from-lms");
        $assignment = $this->assignment->fresh();
        $this->assertNull($assignment->lms_assignment_id);
        $this->assertEquals('555', (string)$assignment->previous_lms_assignment_id);
    }

    #[Test]
    public function unlinking_a_course_turns_its_canvas_sync_off()
    {
        $this->assertEquals(1, $this->course->fresh()->lms_sync_enabled);
        $this->actingAs($this->instructor)
            ->patchJson("/api/courses/{$this->course->id}/unlink-from-lms")
            ->assertJson(['type' => 'info']);
        $course = $this->course->fresh();
        $this->assertNull($course->lms_course_id);
        $this->assertEquals(0, $course->lms_sync_enabled);
    }

    #[Test]
    public function a_copied_or_beta_course_starts_with_the_canvas_sync_off()
    {
        $this->assertEquals(1, $this->course->fresh()->lms_sync_enabled);
        foreach ([0, 1] as $import_as_beta) {
            DB::table('courses')->where('id', $this->course->id)->update(['alpha' => $import_as_beta]);
            $result = $this->course->fresh()->import($this->instructor, ['action' => 'import', 'import_as_beta' => $import_as_beta]);
            $this->assertEquals('success', $result['type'], json_encode($result));
            $copy = \App\Course::orderByDesc('id')->first();
            $this->assertNotEquals($this->course->id, $copy->id);
            $this->assertNull($copy->lms_course_id);
            $this->assertEquals(0, $copy->lms_sync_enabled);
        }
    }

    #[Test]
    public function unlinking_an_assignment_remembers_its_lms_assignment()
    {
        $this->actingAs($this->instructor)
            ->patchJson("/api/assignments/{$this->assignment->id}/unlink-from-lms");
        $this->assertEquals('555', (string)$this->assignment->fresh()->previous_lms_assignment_id);
    }

    #[Test]
    public function linking_again_finds_the_lms_assignment_by_id_even_if_it_was_renamed()
    {
        DB::table('assignments')->where('id', $this->assignment->id)
            ->update(['lms_assignment_id' => null, 'previous_lms_assignment_id' => '555', 'name' => 'Homework 3']);
        $lms_assignments = [
            ['id' => 556, 'name' => 'Homework 3 (ADAPT)'],
            ['id' => 555, 'name' => 'Renamed in Canvas']];
        $this->assertEquals(555, $this->assignment->fresh()->existsInLMS($lms_assignments)['id']);

        //not in this LMS course (e.g. another course, or deleted): by name, as before
        $this->assertEquals(556, $this->assignment->fresh()->existsInLMS([['id' => 556, 'name' => 'Homework 3 (ADAPT)']])['id']);
    }

    #[Test]
    public function the_link_icon_shows_what_an_assignment_is_linked_to()
    {
        $this->canvas_assignment['html_url'] = 'https://school.instructure.com/courses/100/assignments/555';
        $this->actingAs($this->instructor)
            ->getJson("/api/assignments/{$this->assignment->id}/lms-link")
            ->assertJson(['type' => 'success', 'linked' => true, 'missing' => false,
                'lms_assignment' => ['id' => '555', 'name' => $this->canvas_assignment['name']]]);
    }

    #[Test]
    public function an_unlinked_assignment_is_offered_the_canvas_assignment_it_had_first_and_relinking_keeps_the_sync()
    {
        DB::table('canvas_assignment_sync_states')->insert(['assignment_id' => $this->assignment->id, 'lms_assignment_id' => '555',
            'state' => json_encode(['published' => true]), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->instructor)->patchJson("/api/assignments/{$this->assignment->id}/unlink-from-lms");
        //renamed in Canvas meanwhile
        $this->canvas_assignment['name'] = 'Renamed in Canvas';
        $this->actingAs($this->instructor)
            ->getJson("/api/assignments/{$this->assignment->id}/lms-link")
            ->assertJson(['type' => 'success', 'linked' => false, 'suggested_id' => '555', 'suggested_reason' => 'previous']);

        $this->actingAs($this->instructor)
            ->patchJson("/api/assignments/{$this->assignment->id}/link-to-lms", ['lms_assignment_id' => '555'])
            ->assertJson(['type' => 'success']);
        $this->assertEquals('555', (string)$this->assignment->fresh()->lms_assignment_id);
        //the same Canvas assignment: what the sync agreed with it still holds
        $this->assertTrue(DB::table('canvas_assignment_sync_states')->where('assignment_id', $this->assignment->id)->exists());
    }

    #[Test]
    public function linking_to_a_new_canvas_assignment_starts_its_sync_fresh()
    {
        DB::table('canvas_assignment_sync_states')->insert(['assignment_id' => $this->assignment->id, 'lms_assignment_id' => '555',
            'state' => json_encode(['published' => true]), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->instructor)->patchJson("/api/assignments/{$this->assignment->id}/unlink-from-lms");
        $this->canvas_responses['POST /api/v1/courses/100/assignments'] = ['id' => 777, 'name' => 'New (ADAPT)', 'lti_context_id' => 'abc'];
        $this->actingAs($this->instructor)
            ->patchJson("/api/assignments/{$this->assignment->id}/link-to-lms", ['create_new' => true])
            ->assertJson(['type' => 'success']);
        $this->assertEquals('777', (string)$this->assignment->fresh()->lms_assignment_id);
        $this->assertFalse(DB::table('canvas_assignment_sync_states')->where('assignment_id', $this->assignment->id)->exists());
    }

    #[Test]
    public function a_canvas_assignment_linked_to_another_adapt_assignment_can_t_be_chosen()
    {
        $other = factory(Assignment::class)->create(['course_id' => $this->course->id, 'lms_assignment_id' => '555']);
        DB::table('assignments')->where('id', $this->assignment->id)->update(['lms_assignment_id' => null]);
        $this->actingAs($this->instructor)
            ->patchJson("/api/assignments/{$this->assignment->id}/link-to-lms", ['lms_assignment_id' => '555'])
            ->assertJson(['type' => 'error']);
        $this->assertNull($this->assignment->fresh()->lms_assignment_id);
    }
}
