<?php

namespace Tests\Feature;

use App\Course;
use App\Enrollment;
use App\Section;
use App\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The "delete section" warning counts real students only, not the section's own test student.
 */
class SectionRealEnrolledUsersTest extends TestCase
{
    #[Test]
    public function the_sections_test_student_is_not_counted()
    {
        $instructor = factory(User::class)->create();
        $course = factory(Course::class)->create(['user_id' => $instructor->id]);
        $section = factory(Section::class)->create(['course_id' => $course->id]);
        $fake = factory(User::class)->create(['role' => 3, 'fake_student' => 1]);
        $student = factory(User::class)->create(['role' => 3, 'fake_student' => 0]);
        foreach ([$fake, $student] as $user) {
            factory(Enrollment::class)->create(['user_id' => $user->id, 'section_id' => $section->id, 'course_id' => $course->id]);
        }
        $this->actingAs($instructor)
            ->getJson("/api/sections/real-enrolled-users/{$section->id}")
            ->assertJson(['type' => 'success', 'number_of_enrolled_users' => 1, 'has_enrolled_users' => true]);
    }

    #[Test]
    public function a_section_with_only_its_test_student_has_no_enrolled_users()
    {
        $instructor = factory(User::class)->create();
        $course = factory(Course::class)->create(['user_id' => $instructor->id]);
        $section = factory(Section::class)->create(['course_id' => $course->id]);
        $fake = factory(User::class)->create(['role' => 3, 'fake_student' => 1]);
        factory(Enrollment::class)->create(['user_id' => $fake->id, 'section_id' => $section->id, 'course_id' => $course->id]);
        $this->actingAs($instructor)
            ->getJson("/api/sections/real-enrolled-users/{$section->id}")
            ->assertJson(['type' => 'success', 'number_of_enrolled_users' => 0, 'has_enrolled_users' => false]);
    }
}
