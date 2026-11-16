<?php

namespace Tests\Feature;

use App\Assignment;
use App\Course;
use App\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * My Courses' link icon: green when the course is linked through the Canvas API, blue when its assignments are linked
 * one at a time (LTI), red when nothing is linked.  The page tells the last two apart by has_lti_linked_assignments.
 */
class CourseLmsLinkStateTest extends TestCase
{
    #[Test]
    public function my_courses_says_which_courses_have_assignments_linked_one_at_a_time()
    {
        $instructor = factory(User::class)->create(['role' => 2]);
        $lti_linked = factory(Course::class)->create(['user_id' => $instructor->id, 'lms' => 1]);
        $not_linked = factory(Course::class)->create(['user_id' => $instructor->id, 'lms' => 1]);
        factory(Assignment::class)->create(['course_id' => $lti_linked->id, 'lms_resource_link_id' => 'rl-1']);
        factory(Assignment::class)->create(['course_id' => $lti_linked->id]);
        factory(Assignment::class)->create(['course_id' => $not_linked->id]);
        foreach ([$lti_linked, $not_linked] as $order => $course) {
            DB::table('course_orders')->insert(['user_id' => $instructor->id, 'course_id' => $course->id, 'order' => $order + 1]);
        }

        $courses = collect($this->actingAs($instructor)->getJson('/api/courses')
            ->assertJson(['type' => 'success'])
            ->json('courses'))->keyBy('id');
        $this->assertEquals(1, (int)$courses[$lti_linked->id]['has_lti_linked_assignments']);
        $this->assertEquals(0, (int)$courses[$not_linked->id]['has_lti_linked_assignments']);
    }
}
