<?php

namespace Tests\Feature;

use App\Assignment;
use App\Course;
use App\Enrollment;
use App\Helpers\SubmittedWorkScope;
use App\Question;
use App\Section;
use App\Traits\Test;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test as TestAttribute;
use Tests\TestCase;

/**
 * Secondary Approval ("Can Submit Work") can be limited to auto-graded only, open-ended only,
 * and/or auto-graded + open-ended questions, with a per-question override at the usage level.
 */
class SubmittedWorkQuestionTypesTest extends TestCase
{
    use Test;

    private $points = 10;
    private $correct_value = 'aaaa-correct';
    private $auto_graded_question;
    private $open_ended_question;
    private $hybrid_question;

    public function setup(): void
    {
        parent::setUp();
        $this->user = factory(User::class)->create();
        $this->student_user = factory(User::class)->create(['role' => 3]);
        $this->course = factory(Course::class)->create(['user_id' => $this->user->id]);
        $this->section = factory(Section::class)->create(['course_id' => $this->course->id]);
        $this->assignment = factory(Assignment::class)->create([
            'course_id' => $this->course->id,
            'can_submit_work' => 1,
            'submitted_work_format' => json_encode(['file']),
            'submitted_work_policy' => 'required with manual approval',
            'submitted_work_question_types' => null]);
        factory(Enrollment::class)->create([
            'user_id' => $this->student_user->id,
            'section_id' => $this->section->id,
            'course_id' => $this->course->id
        ]);
        $this->assignUserToAssignment($this->assignment->id, 'course', $this->course->id, $this->student_user->id);

        $qti_json = json_encode([
            'questionType' => 'select_choice',
            'responseDeclaration' => ['correctResponse' => []],
            'itemBody' => '<p>Pick one: [blank1]</p>',
            'inline_choice_interactions' => [
                'blank1' => [
                    ['value' => $this->correct_value, 'text' => 'right', 'correctResponse' => true],
                    ['value' => 'bbbb-incorrect', 'text' => 'wrong', 'correctResponse' => false]
                ]
            ],
            'jsonType' => 'question_json'
        ]);
        $this->auto_graded_question = factory(Question::class)->create(['page_id' => 7001, 'technology' => 'qti', 'technology_iframe' => '', 'qti_json' => $qti_json]);
        $this->hybrid_question = factory(Question::class)->create(['page_id' => 7002, 'technology' => 'qti', 'technology_iframe' => '', 'qti_json' => $qti_json]);
        $this->open_ended_question = factory(Question::class)->create(['page_id' => 7003, 'technology' => 'text', 'technology_iframe' => '']);
        $this->addQuestion($this->auto_graded_question, '0', 1);
        $this->addQuestion($this->hybrid_question, 'file', 2);
        $this->addQuestion($this->open_ended_question, 'file', 3);
    }

    private function addQuestion(Question $question, string $open_ended_submission_type, int $order): void
    {
        DB::table('assignment_question')->insert([
            'assignment_id' => $this->assignment->id,
            'question_id' => $question->id,
            'points' => $this->points,
            'order' => $order,
            'open_ended_submission_type' => $open_ended_submission_type,
        ]);
    }

    private function setQuestionTypes(?array $types): void
    {
        $this->assignment->submitted_work_question_types = $types === null ? null : json_encode($types);
        $this->assignment->save();
    }

    private function setOverride(Question $question, ?int $override): void
    {
        DB::table('assignment_question')
            ->where('assignment_id', $this->assignment->id)
            ->where('question_id', $question->id)
            ->update(['can_submit_work_override' => $override]);
    }

    private function canSubmitWork(Question $question): bool
    {
        return SubmittedWorkScope::forQuestion($this->assignment->fresh(), $question->id);
    }

    private function viewCanSubmitWorkByQuestionId(): array
    {
        $questions = $this->actingAs($this->student_user)
            ->getJson("/api/assignments/{$this->assignment->id}/questions/view", $this->headers())
            ->assertJson(['type' => 'success'])
            ->json('questions');
        $can_submit_work = [];
        foreach ($questions as $question) {
            $can_submit_work[$question['id']] = (int)$question['can_submit_work'];
        }
        return $can_submit_work;
    }

    private function assignmentProperties(array $overrides = []): array
    {
        $info = ['course_id' => $this->course->id,
            'name' => 'Submit Work Assignment',
            'scoring_type' => 'p',
            'source' => 'a',
            'points_per_question' => 'number of points',
            'default_points_per_question' => 2,
            'students_can_view_assignment_statistics' => 0,
            'include_in_weighted_average' => 1,
            'late_policy' => 'not accepted',
            'can_submit_work' => 1,
            'submitted_work_format' => ['file'],
            'submitted_work_policy' => 'required with manual approval',
            'submitted_work_question_types' => ['open_ended'],
            'can_contact_instructor_auto_graded' => 'never',
            'assessment_type' => 'delayed',
            'default_open_ended_submission_type' => 'file',
            'instructions' => 'Some instructions',
            'number_of_randomized_assessments' => null,
            'algorithmic' => 0,
            'can_view_hint' => 0,
            'notifications' => 1,
            'assignment_group_id' => 1,
            'formative' => 0,
            'file_upload_mode' => 'both',
            'assign_tos' => [[
                'groups' => [['value' => ['course_id' => $this->course->id], 'text' => 'Everybody']],
                'available_from_date' => '2020-06-10',
                'available_from_time' => '9:00 AM',
                'due' => '2020-06-12 09:00:00',
                'due_date' => '2020-06-12',
                'due_time' => '9:00 AM',
                'final_submission_deadline' => '2021-06-12 09:00:00',
                'final_submission_deadline_date' => '2021-06-12',
                'final_submission_deadline_time' => '9:00 AM',
            ]]];
        $info = $this->createAssignTosFromGroups($info, $info['assign_tos'][0]['groups']);
        return array_merge($info, $overrides);
    }

    private function createAssignTosFromGroups(array $info, array $groups): array
    {
        $info['assign_tos'][0]['groups'] = $groups;
        $group_info = ['groups_0' => ['Everybody'],
            'due_0' => '2020-06-12 09:00:00',
            'due_date_0' => '2020-06-12',
            'due_time_0' => '9:00 AM',
            'available_from_0' => '2020-06-10',
            'available_from_date_0' => '2020-06-12',
            'available_from_time_0' => '9:00 AM',
            'final_submission_deadline_date_0' => '2021-06-12',
            'final_submission_deadline_time_0' => '9:00 AM'];
        return array_merge($info, $group_info);
    }

    /************************ question types ************************/

    #[TestAttribute]
    public function questions_are_classified_by_auto_graded_and_open_ended_parts()
    {
        $this->assertEquals('auto_graded', SubmittedWorkScope::questionType('webwork', '0'));
        $this->assertEquals('auto_graded', SubmittedWorkScope::questionType('qti', 'none'));
        $this->assertEquals('open_ended', SubmittedWorkScope::questionType('text', 'file'));
        $this->assertEquals('open_ended', SubmittedWorkScope::questionType('text', 'rich text'));
        $this->assertEquals('open_ended', SubmittedWorkScope::questionType('text', '0'));
        $this->assertEquals('auto_graded_and_open_ended', SubmittedWorkScope::questionType('imathas', 'file'));
        $this->assertEquals('auto_graded_and_open_ended', SubmittedWorkScope::questionType('h5p', 'audio'));
    }

    /************************ scope ************************/

    #[TestAttribute]
    public function existing_assignments_without_question_types_apply_to_every_question()
    {
        $this->setQuestionTypes(null);
        $this->assertTrue($this->canSubmitWork($this->auto_graded_question));
        $this->assertTrue($this->canSubmitWork($this->hybrid_question));
        $this->assertTrue($this->canSubmitWork($this->open_ended_question));
    }

    #[TestAttribute]
    public function auto_graded_only_scope()
    {
        $this->setQuestionTypes(['auto_graded']);
        $this->assertTrue($this->canSubmitWork($this->auto_graded_question));
        $this->assertFalse($this->canSubmitWork($this->hybrid_question));
        $this->assertFalse($this->canSubmitWork($this->open_ended_question));
    }

    #[TestAttribute]
    public function open_ended_only_scope()
    {
        $this->setQuestionTypes(['open_ended']);
        $this->assertFalse($this->canSubmitWork($this->auto_graded_question));
        $this->assertFalse($this->canSubmitWork($this->hybrid_question));
        $this->assertTrue($this->canSubmitWork($this->open_ended_question));
    }

    #[TestAttribute]
    public function auto_graded_and_open_ended_scope()
    {
        $this->setQuestionTypes(['auto_graded_and_open_ended']);
        $this->assertFalse($this->canSubmitWork($this->auto_graded_question));
        $this->assertTrue($this->canSubmitWork($this->hybrid_question));
        $this->assertFalse($this->canSubmitWork($this->open_ended_question));
    }

    #[TestAttribute]
    public function scopes_can_be_combined()
    {
        $this->setQuestionTypes(['auto_graded', 'open_ended']);
        $this->assertTrue($this->canSubmitWork($this->auto_graded_question));
        $this->assertFalse($this->canSubmitWork($this->hybrid_question));
        $this->assertTrue($this->canSubmitWork($this->open_ended_question));
    }

    #[TestAttribute]
    public function nothing_can_submit_work_when_the_assignment_does_not_allow_it()
    {
        $this->assignment->can_submit_work = 0;
        $this->assignment->save();
        $this->setQuestionTypes(['auto_graded', 'open_ended', 'auto_graded_and_open_ended']);
        $this->assertFalse($this->canSubmitWork($this->auto_graded_question));
        $this->assertFalse($this->canSubmitWork($this->hybrid_question));
        $this->assertFalse($this->canSubmitWork($this->open_ended_question));
    }

    /************************ per-question override ************************/

    #[TestAttribute]
    public function override_turns_on_a_question_outside_the_scope()
    {
        $this->setQuestionTypes(['auto_graded']);
        $this->setOverride($this->open_ended_question, 1);
        $this->assertTrue($this->canSubmitWork($this->open_ended_question));
    }

    #[TestAttribute]
    public function override_turns_off_a_question_inside_the_scope()
    {
        $this->setQuestionTypes(['auto_graded']);
        $this->setOverride($this->auto_graded_question, 0);
        $this->assertFalse($this->canSubmitWork($this->auto_graded_question));
    }

    #[TestAttribute]
    public function override_cannot_turn_on_a_question_when_the_assignment_does_not_allow_it()
    {
        $this->assignment->can_submit_work = 0;
        $this->assignment->save();
        $this->setOverride($this->open_ended_question, 1);
        $this->assertFalse($this->canSubmitWork($this->open_ended_question));
    }

    #[TestAttribute]
    public function instructor_can_set_the_override_on_an_open_ended_question()
    {
        $this->setQuestionTypes(['auto_graded']);
        $this->actingAs($this->user)
            ->patchJson("/api/assignments/{$this->assignment->id}/questions/{$this->open_ended_question->id}/can-submit-work-override/1")
            ->assertJson(['type' => 'success']);
        $this->assertTrue($this->canSubmitWork($this->open_ended_question));
    }

    /************************ where students see it ************************/

    #[TestAttribute]
    public function questions_view_reports_can_submit_work_per_question()
    {
        $this->setQuestionTypes(['open_ended', 'auto_graded_and_open_ended']);
        $this->setOverride($this->hybrid_question, 0);
        $can_submit_work = $this->viewCanSubmitWorkByQuestionId();
        $this->assertSame(0, $can_submit_work[$this->auto_graded_question->id]);
        $this->assertSame(0, $can_submit_work[$this->hybrid_question->id]);
        $this->assertSame(1, $can_submit_work[$this->open_ended_question->id]);
    }

    #[TestAttribute]
    public function out_of_scope_auto_graded_question_keeps_its_score_under_a_required_policy()
    {
        $this->setQuestionTypes(['open_ended']);
        $response = $this->actingAs($this->student_user)->postJson('/api/submissions', [
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->auto_graded_question->id,
            'technology' => 'qti',
            'submission' => json_encode([['identifier' => 'blank1', 'value' => $this->correct_value]])
        ])->assertJson(['type' => 'success']);

        $this->assertStringNotContainsString('Submit Work', $response->json('message'));
        $this->assertFalse(DB::table('submitted_work_pending_scores')->where('question_id', $this->auto_graded_question->id)->exists());
        $this->assertEquals($this->points, (float)DB::table('submissions')
            ->where('question_id', $this->auto_graded_question->id)
            ->value('score'));
    }

    #[TestAttribute]
    public function in_scope_auto_graded_question_moves_score_to_pending_under_manual_approval()
    {
        $this->setQuestionTypes(['auto_graded']);
        $response = $this->actingAs($this->student_user)->postJson('/api/submissions', [
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->auto_graded_question->id,
            'technology' => 'qti',
            'submission' => json_encode([['identifier' => 'blank1', 'value' => $this->correct_value]])
        ])->assertJson(['type' => 'success']);

        $this->assertStringContainsString('Submit Work', $response->json('message'));
        $this->assertTrue(DB::table('submitted_work_pending_scores')->where('question_id', $this->auto_graded_question->id)->exists());
    }

    #[TestAttribute]
    public function student_cannot_submit_work_for_a_question_where_it_is_off()
    {
        Storage::fake('s3');
        $this->setQuestionTypes(['auto_graded']);
        $this->actingAs($this->student_user)
            ->patchJson("/api/submitted-work/assignments/{$this->assignment->id}/questions/{$this->open_ended_question->id}",
                ['submitted_work' => "submitted-work/{$this->assignment->id}/work.pdf", 'submitted_work_format' => 'file'])
            ->assertJson(['type' => 'error', 'message' => 'Submitting work is not enabled for this question.']);
        $this->assertDatabaseMissing('submitted_works', ['question_id' => $this->open_ended_question->id]);
    }

    #[TestAttribute]
    public function student_can_submit_work_for_a_question_where_it_is_on()
    {
        Storage::fake('s3');
        Storage::disk('s3')->put("submitted-work/{$this->assignment->id}/work.pdf", 'work');
        $this->setQuestionTypes(['open_ended']);
        $this->actingAs($this->student_user)
            ->patchJson("/api/submitted-work/assignments/{$this->assignment->id}/questions/{$this->open_ended_question->id}",
                ['submitted_work' => "submitted-work/{$this->assignment->id}/work.pdf", 'submitted_work_format' => 'file'])
            ->assertJsonMissing(['message' => 'Submitting work is not enabled for this question.']);
        $this->assertDatabaseHas('submitted_works', ['question_id' => $this->open_ended_question->id, 'user_id' => $this->student_user->id]);
    }

    #[TestAttribute]
    public function grader_page_reports_can_submit_work_for_the_question()
    {
        $this->setQuestionTypes(['auto_graded']);
        $this->actingAs($this->user)
            ->getJson("/api/submitted-work/assignments/{$this->assignment->id}/questions/{$this->open_ended_question->id}/user/{$this->student_user->id}/with-pending-score")
            ->assertJson(['type' => 'success', 'can_submit_work' => 0]);
        $this->actingAs($this->user)
            ->getJson("/api/submitted-work/assignments/{$this->assignment->id}/questions/{$this->auto_graded_question->id}/user/{$this->student_user->id}/with-pending-score")
            ->assertJson(['type' => 'success', 'can_submit_work' => 1]);
    }

    #[TestAttribute]
    public function question_page_info_includes_the_question_types()
    {
        //questions.view.vue loads this for every assignment (students and instructors)
        $this->setQuestionTypes(['open_ended']);
        $this->actingAs($this->student_user)
            ->getJson("/api/assignments/{$this->assignment->id}/view-questions-info")
            ->assertJson(['type' => 'success', 'assignment' => ['submitted_work_question_types' => ['open_ended']]]);
    }

    private function graderView(Question $question): array
    {
        return $this->actingAs($this->user)
            ->getJson("/api/submitted-work/assignments/{$this->assignment->id}/questions/{$question->id}/user/{$this->student_user->id}/with-pending-score")
            ->assertJson(['type' => 'success'])
            ->json();
    }

    #[TestAttribute]
    public function grader_shows_a_pending_score_on_a_question_where_submitting_work_is_now_off()
    {
        //the student's score was held for approval, then the question was turned off
        DB::table('submitted_work_pending_scores')->insert([
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->open_ended_question->id,
            'user_id' => $this->student_user->id,
            'score' => 7.5,
            'created_at' => now(),
            'updated_at' => now()]);
        $this->setOverride($this->open_ended_question, 0);
        $view = $this->graderView($this->open_ended_question);
        $this->assertSame(0, $view['can_submit_work']);
        $this->assertSame(1, $view['show_submitted_work']);
        $this->assertEquals(7.5, $view['submitted_work']['pending_score']);
    }

    #[TestAttribute]
    public function grader_shows_submitted_work_on_a_question_that_is_no_longer_in_scope()
    {
        DB::table('submitted_works')->insert([
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->open_ended_question->id,
            'user_id' => $this->student_user->id,
            'submitted_work' => 'work.pdf',
            'format' => 'file',
            'created_at' => now(),
            'updated_at' => now()]);
        $this->setQuestionTypes(['auto_graded']);
        $view = $this->graderView($this->open_ended_question);
        $this->assertSame(0, $view['can_submit_work']);
        $this->assertSame(1, $view['show_submitted_work']);
        $this->assertArrayHasKey('url', $view['submitted_work']);
    }

    #[TestAttribute]
    public function grader_hides_submitted_work_on_an_off_question_with_nothing_submitted()
    {
        $this->setQuestionTypes(['auto_graded']);
        $view = $this->graderView($this->open_ended_question);
        $this->assertSame(0, $view['show_submitted_work']);
    }

    #[TestAttribute]
    public function grader_shows_submitted_work_on_a_question_where_it_is_on()
    {
        $this->setQuestionTypes(['auto_graded']);
        $view = $this->graderView($this->auto_graded_question);
        $this->assertSame(1, $view['can_submit_work']);
        $this->assertSame(1, $view['show_submitted_work']);
    }

    private function changeOpenEndedType(Question $question, $type)
    {
        return $this->actingAs($this->user)
            ->patchJson("/api/assignments/{$this->assignment->id}/questions/{$question->id}/update-open-ended-submission-type",
                ['open_ended_submission_type' => $type])
            ->assertJson(['type' => 'success']);
    }

    #[TestAttribute]
    public function changing_the_submission_type_into_scope_turns_submit_work_on()
    {
        //auto-graded + file -> auto-graded only, with Submit Work for auto-graded only
        $this->setQuestionTypes(['auto_graded']);
        $this->assertFalse($this->canSubmitWork($this->hybrid_question));
        $this->changeOpenEndedType($this->hybrid_question, 0)->assertJson(['can_submit_work' => 1]);
        $this->assertTrue($this->canSubmitWork($this->hybrid_question));
    }

    #[TestAttribute]
    public function changing_the_submission_type_out_of_scope_turns_submit_work_off()
    {
        //auto-graded only -> auto-graded + file
        $this->setQuestionTypes(['auto_graded']);
        $this->changeOpenEndedType($this->auto_graded_question, 'file')->assertJson(['can_submit_work' => 0]);
    }

    #[TestAttribute]
    public function an_override_still_wins_after_changing_the_submission_type()
    {
        $this->setQuestionTypes(['auto_graded']);
        $this->setOverride($this->auto_graded_question, 1);
        $this->changeOpenEndedType($this->auto_graded_question, 'file')->assertJson(['can_submit_work' => 1]);
    }

    #[TestAttribute]
    public function changing_the_submission_type_reports_off_when_the_assignment_does_not_allow_submit_work()
    {
        $this->assignment->can_submit_work = 0;
        $this->assignment->save();
        $this->changeOpenEndedType($this->hybrid_question, 0)->assertJson(['can_submit_work' => 0]);
    }

    /************************ saving the setting ************************/

    #[TestAttribute]
    public function creating_an_assignment_saves_question_types_and_policy()
    {
        $this->actingAs($this->user)->postJson('/api/assignments', $this->assignmentProperties())
            ->assertJson(['type' => 'success']);
        $assignment = Assignment::where('name', 'Submit Work Assignment')->first();
        $this->assertEquals(['open_ended'], json_decode($assignment->submitted_work_question_types, true));
        $this->assertEquals('required with manual approval', $assignment->submitted_work_policy);
    }

    #[TestAttribute]
    public function updating_an_assignment_saves_question_types()
    {
        $this->actingAs($this->user)->postJson('/api/assignments', $this->assignmentProperties())
            ->assertJson(['type' => 'success']);
        $assignment = Assignment::where('name', 'Submit Work Assignment')->first();
        $this->actingAs($this->user)->patchJson("/api/assignments/{$assignment->id}",
            $this->assignmentProperties(['submitted_work_question_types' => ['auto_graded', 'auto_graded_and_open_ended']]))
            ->assertJson(['type' => 'success']);
        $this->assertEquals(['auto_graded', 'auto_graded_and_open_ended'], json_decode($assignment->fresh()->submitted_work_question_types, true));
    }

    #[TestAttribute]
    public function at_least_one_question_type_is_required_when_students_can_submit_work()
    {
        $this->actingAs($this->user)->postJson('/api/assignments', $this->assignmentProperties(['submitted_work_question_types' => []]))
            ->assertJsonValidationErrors(['submitted_work_question_types']);
    }

    #[TestAttribute]
    public function question_types_must_be_valid()
    {
        $this->actingAs($this->user)->postJson('/api/assignments', $this->assignmentProperties(['submitted_work_question_types' => ['everything']]))
            ->assertJsonValidationErrors(['submitted_work_question_types.0']);
    }

    #[TestAttribute]
    public function question_types_are_not_required_when_students_cannot_submit_work()
    {
        $info = $this->assignmentProperties(['can_submit_work' => 0]);
        unset($info['submitted_work_question_types'], $info['submitted_work_format'], $info['submitted_work_policy']);
        $this->actingAs($this->user)->postJson('/api/assignments', $info)
            ->assertJson(['type' => 'success']);
        $this->assertNull(Assignment::where('name', 'Submit Work Assignment')->first()->submitted_work_question_types);
    }

    #[TestAttribute]
    public function templates_save_question_types_and_policy()
    {
        $info = $this->assignmentProperties([
            'template_name' => 'Submit Work Template',
            'template_description' => 'A template for submitted work',
            'is_template' => 1,
            'assign_to_everyone' => 1]);
        unset($info['assign_tos']);
        $this->actingAs($this->user)->postJson('/api/assignment-templates', $info)
            ->assertJson(['type' => 'success']);
        $template = DB::table('assignment_templates')->where('template_name', 'Submit Work Template')->first();
        $this->assertEquals(['open_ended'], json_decode($template->submitted_work_question_types, true));
        $this->assertEquals('required with manual approval', $template->submitted_work_policy);
    }
}
