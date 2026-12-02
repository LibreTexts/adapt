<?php

namespace Tests\Feature\Instructors;

use App\Assignment;
use App\Course;
use App\Traits\Test as TestHelpers;
use App\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * External assignments are completed outside of ADAPT, so there are no solutions to release.
 * The assignments page greys out the Solutions badge and toggles; the server refuses a release too.
 */
class ExternalAssignmentSolutionsTest extends TestCase
{
    use TestHelpers;

    private $instructor;
    private $course;

    public function setUp(): void
    {
        parent::setUp();
        $this->instructor = factory(User::class)->create();
        $this->course = factory(Course::class)->create(['user_id' => $this->instructor->id]);
    }

    private function assignment(string $source, int $solutions_released): Assignment
    {
        return factory(Assignment::class)->create([
            'course_id' => $this->course->id,
            'source' => $source,
            'external_source_points' => $source === 'x' ? 100 : null,
            'solutions_released' => $solutions_released]);
    }

    #[Test]
    public function solutions_cannot_be_released_for_an_external_assignment()
    {
        $assignment = $this->assignment('x', 0);
        $this->actingAs($this->instructor)
            ->patchJson("/api/assignments/{$assignment->id}/solutions-released", ['deactivate_auto_release' => 0])
            ->assertJson(['type' => 'error',
                'message' => "Solutions aren't available for external assignments: students complete them outside of ADAPT, so there are no ADAPT solutions to release."]);
        $this->assertEquals(0, $assignment->fresh()->solutions_released);
    }

    #[Test]
    public function solutions_already_marked_released_on_an_external_assignment_can_be_hidden()
    {
        $assignment = $this->assignment('x', 1);
        $this->actingAs($this->instructor)
            ->patchJson("/api/assignments/{$assignment->id}/solutions-released", ['deactivate_auto_release' => 0])
            ->assertJson(['type' => 'info']);
        $this->assertEquals(0, $assignment->fresh()->solutions_released);
    }

    #[Test]
    public function solutions_can_still_be_released_for_an_adapt_assignment()
    {
        $assignment = $this->assignment('a', 0);
        $this->actingAs($this->instructor)
            ->patchJson("/api/assignments/{$assignment->id}/solutions-released", ['deactivate_auto_release' => 0])
            ->assertJson(['type' => 'success']);
        $this->assertEquals(1, $assignment->fresh()->solutions_released);
    }

    #[Test]
    public function non_owner_still_cannot_release_solutions()
    {
        $assignment = $this->assignment('a', 0);
        $other_instructor = factory(User::class)->create();
        $this->actingAs($other_instructor)
            ->patchJson("/api/assignments/{$assignment->id}/solutions-released", ['deactivate_auto_release' => 0])
            ->assertJson(['type' => 'error']);
        $this->assertEquals(0, $assignment->fresh()->solutions_released);
    }

    #[Test]
    public function assignments_list_includes_the_source_the_page_uses_to_grey_out_solutions()
    {
        $external = $this->assignment('x', 0);
        $this->assignUserToAssignment($external->id, 'course', $this->course->id);
        $assignments = $this->actingAs($this->instructor)
            ->getJson("/api/assignments/courses/{$this->course->id}")
            ->assertJson(['type' => 'success'])
            ->json('assignments');
        $listed = collect($assignments)->firstWhere('id', $external->id);
        $this->assertNotNull($listed);
        $this->assertEquals('x', $listed['source']);
    }
}
