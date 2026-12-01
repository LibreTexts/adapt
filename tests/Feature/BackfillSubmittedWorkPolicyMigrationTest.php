<?php

namespace Tests\Feature;

use App\Assignment;
use App\AssignmentTemplate;
use App\Course;
use App\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The migration that gives "Can Submit Work" assignments/templates saved without a policy the "optional" policy.
 */
class BackfillSubmittedWorkPolicyMigrationTest extends TestCase
{
    private $user;
    private $course;

    public function setUp(): void
    {
        parent::setUp();
        $this->user = factory(User::class)->create();
        $this->course = factory(Course::class)->create(['user_id' => $this->user->id]);
    }

    private function runMigration(): void
    {
        require_once base_path('database/migrations/2026_12_01_100000_backfill_submitted_work_policy.php');
        (new \BackfillSubmittedWorkPolicy())->up();
    }

    private function assignment(int $can_submit_work, ?string $policy): Assignment
    {
        $assignment = factory(Assignment::class)->create(['course_id' => $this->course->id]);
        //set directly, as the old create path left it
        DB::table('assignments')->where('id', $assignment->id)
            ->update(['can_submit_work' => $can_submit_work, 'submitted_work_policy' => $policy]);
        return $assignment;
    }

    private function template(int $can_submit_work, ?string $policy, string $name): AssignmentTemplate
    {
        $template = factory(AssignmentTemplate::class)->create(['user_id' => $this->user->id, 'template_name' => $name]);
        DB::table('assignment_templates')->where('id', $template->id)
            ->update(['can_submit_work' => $can_submit_work, 'submitted_work_policy' => $policy]);
        return $template;
    }

    private function policy(string $table, int $id): ?string
    {
        return DB::table($table)->where('id', $id)->value('submitted_work_policy');
    }

    #[Test]
    public function can_submit_work_assignments_without_a_policy_become_optional()
    {
        $assignment = $this->assignment(1, null);
        $this->runMigration();
        $this->assertEquals('optional', $this->policy('assignments', $assignment->id));
    }

    #[Test]
    public function assignments_with_a_policy_keep_it()
    {
        $manual = $this->assignment(1, 'required with manual approval');
        $auto = $this->assignment(1, 'required with auto-approval');
        $this->runMigration();
        $this->assertEquals('required with manual approval', $this->policy('assignments', $manual->id));
        $this->assertEquals('required with auto-approval', $this->policy('assignments', $auto->id));
    }

    #[Test]
    public function assignments_without_submit_work_are_left_alone()
    {
        $assignment = $this->assignment(0, null);
        $this->runMigration();
        $this->assertNull($this->policy('assignments', $assignment->id));
    }

    #[Test]
    public function templates_are_backfilled_too()
    {
        $missing = $this->template(1, null, 'Missing policy');
        $kept = $this->template(1, 'required with manual approval', 'Has policy');
        $off = $this->template(0, null, 'No submit work');
        $this->runMigration();
        $this->assertEquals('optional', $this->policy('assignment_templates', $missing->id));
        $this->assertEquals('required with manual approval', $this->policy('assignment_templates', $kept->id));
        $this->assertNull($this->policy('assignment_templates', $off->id));
    }

    #[Test]
    public function running_it_again_changes_nothing()
    {
        $assignment = $this->assignment(1, null);
        $this->runMigration();
        $this->runMigration();
        $this->assertEquals('optional', $this->policy('assignments', $assignment->id));
    }
}
