<?php

namespace Tests\Feature;

use App\Jobs\ProcessCanvasRubricPassback;
use App\Services\Canvas\CanvasRubricSync;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Rubric results sent to Canvas (App\Services\Canvas\CanvasRubricSync).  Question 1 has a static rubric
 * (Setup 1 + Answer 3, worth 4 points), question 2 a dynamic one (+6 Correct, -1 Sign error, worth 6 points).
 */
class CanvasRubricSyncTest extends TestCase
{
    use CanvasSyncSetup;

    public function setup(): void
    {
        parent::setUp();
        Bus::fake();
        $this->setUpCanvasCourse(['show_scores' => 1]);
        DB::table('canvas_users')->insert([
            ['user_id' => $this->student_1->id, 'lti_registration_id' => DB::table('lti_schools')->value('lti_registration_id'), 'canvas_user_id' => '900', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $this->student_2->id, 'lti_registration_id' => DB::table('lti_schools')->value('lti_registration_id'), 'canvas_user_id' => '901', 'created_at' => now(), 'updated_at' => now()]]);
        DB::table('questions')->where('id', $this->question_1->id)->update(['rubric' => json_encode([
            'rubric_shown' => true,
            'rubric_items' => [['title' => 'Setup', 'description' => 'Draws the free body diagram', 'points' => 1],
                ['title' => 'Answer', 'description' => '', 'points' => 3]]])]);
        DB::table('questions')->where('id', $this->question_2->id)->update(['rubric' => json_encode([
            'scoring_style' => 'dynamic',
            'version' => 1,
            'rubric_shown' => true,
            'rubric_items' => [['id' => 'aa', 'title' => 'Correct', 'description' => '', 'points' => 6],
                ['id' => 'bb', 'title' => 'Sign error', 'description' => '', 'points' => -1]]])]);
        DB::table('rubric_points_breakdowns')->insert([
            ['user_id' => $this->student_1->id, 'assignment_id' => $this->assignment->id, 'question_id' => $this->question_1->id,
                'points_breakdown' => json_encode(['rubric_items' => [['title' => 'Setup', 'points' => 1], ['title' => 'Answer', 'points' => 1.5]]]),
                'applied_item_ids' => null, 'adjustment' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $this->student_1->id, 'assignment_id' => $this->assignment->id, 'question_id' => $this->question_2->id,
                'points_breakdown' => json_encode(['scoring_style' => 'dynamic', 'rubric_items' => []]),
                'applied_item_ids' => json_encode(['aa', 'bb']), 'adjustment' => 0.5, 'created_at' => now(), 'updated_at' => now()]]);
        $this->canvas_responses['POST /api/v1/courses/100/rubrics'] = ['rubric' => ['id' => 77, 'data' => [['id' => '_c1'], ['id' => '_c2']]],
            'rubric_association' => ['id' => 88]];
        $this->canvas_responses['PUT /api/v1/courses/100/assignments/555/submissions/900'] = ['id' => 1];
        //the rubric as Canvas has it, unchanged
        $this->canvas_responses['GET /api/v1/courses/100/rubrics/77'] = $this->canvasRubric();
    }

    private function canvasRubric(array $changes = []): array
    {
        $rubric = ['id' => 77,
            'workflow_state' => 'active',
            'data' => [['id' => '_c1', 'description' => 'Question 1', 'points' => 4],
                ['id' => '_c2', 'description' => 'Question 2', 'points' => 6]],
            'assignment_associations' => [['id' => 88, 'association_type' => 'Assignment', 'association_id' => 555, 'use_for_grading' => false]]];
        return array_replace($rubric, $changes);
    }

    private function rubricWrites(): array
    {
        return array_values(array_filter($this->canvas_requests, function ($request) {
            return strpos($request['request'], '/rubrics') !== false && strpos($request['request'], 'GET ') !== 0;
        }));
    }

    private function syncAfterCanvasChange(?array $canvas_rubric = null): void
    {
        (new \App\Services\Canvas\CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $this->canvas_requests = [];
        if ($canvas_rubric === null) {
            unset($this->canvas_responses['GET /api/v1/courses/100/rubrics/77']);
        } else {
            $this->canvas_responses['GET /api/v1/courses/100/rubrics/77'] = $canvas_rubric;
        }
        (new \App\Services\Canvas\CanvasAssignmentSync())->syncCourse($this->course->fresh());
    }

    #[Test]
    public function a_rubric_edited_in_canvas_is_put_back_and_listed_in_recent_changes()
    {
        $this->canvas_responses['PUT /api/v1/courses/100/rubrics/77'] = ['rubric' => $this->canvasRubric(), 'rubric_association' => ['id' => 88]];
        $this->syncAfterCanvasChange($this->canvasRubric(['data' => [['id' => '_c1', 'description' => 'My own row', 'points' => 4],
            ['id' => '_c2', 'description' => 'Question 2', 'points' => 6]]]));
        $writes = $this->rubricWrites();
        $this->assertCount(1, $writes);
        $this->assertEquals('PUT /api/v1/courses/100/rubrics/77', $writes[0]['request']);
        $this->assertEquals('Question 1', $writes[0]['data']['rubric']['criteria']['0']['description']);
        $change = DB::table('canvas_sync_changes')->where('item', 'rubric')->orderByDesc('id')->first();
        $this->assertStringContainsString('edited in Canvas', $change->note);
        $this->assertStringContainsString('rubrics are edited in ADAPT', $change->note);
    }

    #[Test]
    public function a_rubric_deleted_in_canvas_is_put_back()
    {
        $this->syncAfterCanvasChange(null);
        $writes = array_column($this->rubricWrites(), 'request');
        //the old one is gone (Canvas won't update it), so a new one goes on the assignment
        $this->assertContains('POST /api/v1/courses/100/rubrics', $writes);
        $this->assertStringContainsString('deleted in Canvas', DB::table('canvas_sync_changes')->where('item', 'rubric')->orderByDesc('id')->value('note'));
    }

    #[Test]
    public function a_rubric_set_to_grade_the_assignment_in_canvas_is_set_back()
    {
        $this->canvas_responses['PUT /api/v1/courses/100/rubrics/77'] = ['rubric' => $this->canvasRubric(), 'rubric_association' => ['id' => 88]];
        $this->syncAfterCanvasChange($this->canvasRubric(['assignment_associations' => [
            ['id' => 88, 'association_type' => 'Assignment', 'association_id' => 555, 'use_for_grading' => true]]]));
        $writes = $this->rubricWrites();
        $this->assertCount(1, $writes);
        $this->assertSame('false', $writes[0]['data']['rubric_association']['use_for_grading']);
        $this->assertStringContainsString('set to grade the assignment', DB::table('canvas_sync_changes')->where('item', 'rubric')->orderByDesc('id')->value('note'));
    }

    #[Test]
    public function a_rubric_replaced_on_the_canvas_assignment_is_put_back()
    {
        $this->canvas_responses['PUT /api/v1/courses/100/rubrics/77'] = ['rubric' => $this->canvasRubric(), 'rubric_association' => ['id' => 88]];
        $this->syncAfterCanvasChange($this->canvasRubric(['assignment_associations' => []]));
        $this->assertCount(1, $this->rubricWrites());
        //(the fake Canvas assignment has no rubric of its own: taken off, so "deleted")
        $this->assertStringContainsString('deleted in Canvas', DB::table('canvas_sync_changes')->where('item', 'rubric')->orderByDesc('id')->value('note'));
    }

    #[Test]
    public function a_rubric_edited_in_canvas_after_students_have_results_is_put_back_as_edited()
    {
        //Canvas saves the edit as a new rubric on the assignment, and the old one is gone
        $this->canvas_assignment['rubric_settings'] = ['id' => 78];
        $this->canvas_assignment['rubric'] = [['id' => '_x1', 'description' => 'Renamed in Canvas', 'points' => 4]];
        $this->syncAfterCanvasChange($this->canvasRubric(['workflow_state' => 'deleted']));
        $this->assertContains('POST /api/v1/courses/100/rubrics', array_column($this->rubricWrites(), 'request'));
        $this->assertStringContainsString('edited or replaced in Canvas', DB::table('canvas_sync_changes')->where('item', 'rubric')->orderByDesc('id')->value('note'));
    }

    #[Test]
    public function canvas_not_answering_about_the_rubric_changes_nothing()
    {
        (new \App\Services\Canvas\CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $this->canvas_requests = [];
        $logged = DB::table('canvas_sync_changes')->count();
        $sync = new CanvasRubricSync();
        $context = new \App\Services\Canvas\CanvasCourseContext($this->course->fresh());
        //(a Canvas error other than "not found": nothing is assumed)
        $this->canvas_error = [500, ['message' => 'Canvas is down']];
        $existing = DB::table('canvas_rubrics')->where('assignment_id', $this->assignment->id)->first();
        $this->assertNull($sync->changedInCanvas($context, $this->assignment, $existing, $sync->definition($this->assignment)));
        $this->assertEquals($logged, DB::table('canvas_sync_changes')->count());
    }

    private function rubricAssessmentsSent(): array
    {
        return array_values(array_filter($this->canvas_requests, function ($request) {
            return strpos($request['request'], 'PUT /api/v1/courses/100/assignments/555/submissions/') === 0;
        }));
    }

    #[Test]
    public function the_canvas_rubric_has_one_criterion_per_question()
    {
        $definition = (new CanvasRubricSync())->definition($this->assignment);
        $this->assertCount(2, $definition);
        $this->assertEquals('Question 1', $definition[0]['description']);
        $this->assertEquals(4, $definition[0]['points']);
        //the static items are listed with their points
        $this->assertStringContainsString('Setup (1): Draws the free body diagram', $definition[0]['long_description']);
        $this->assertStringContainsString('Answer (3)', $definition[0]['long_description']);
        $this->assertEquals('Question 2', $definition[1]['description']);
        $this->assertEquals(6, $definition[1]['points']);
    }

    #[Test]
    public function rubric_results_are_sent_without_making_the_rubric_the_grade()
    {
        $result = (new CanvasRubricSync())->passBack($this->assignment);
        $this->assertEquals(1, $result['sent'], json_encode($result));

        $create = collect($this->canvas_requests)->firstWhere('request', 'POST /api/v1/courses/100/rubrics');
        $this->assertEquals('555', $create['data']['rubric_association']['association_id']);
        //sent as a form (Canvas answers JSON rubric requests with a 500): the string "false", not JSON's false
        $this->assertSame('false', $create['data']['rubric_association']['use_for_grading']);
        $this->assertSame('true', $create['data']['rubric_association']['hide_score_total']);

        //only student_1 has rubric results
        $sent = $this->rubricAssessmentsSent();
        $this->assertCount(1, $sent);
        $assessment = $sent[0]['data']['rubric_assessment'];
        //question 1 (static): 1 + 1.5, with each item's points in the comments
        $this->assertEquals(2.5, $assessment['_c1']['points']);
        $this->assertStringContainsString('Setup: 1 / 1', $assessment['_c1']['comments']);
        $this->assertStringContainsString('Answer: 1.5 / 3', $assessment['_c1']['comments']);
        //question 2 (dynamic): 6 - 1 + 0.5
        $this->assertEquals(5.5, $assessment['_c2']['points']);
        $this->assertStringContainsString('Sign error', $assessment['_c2']['comments']);
    }

    #[Test]
    public function a_rubric_that_takes_off_points_is_sent_as_deductions_from_full_credit()
    {
        //checked items take points off; their points are stored as positive numbers
        DB::table('questions')->where('id', $this->question_2->id)->update(['rubric' => json_encode([
            'scoring_style' => 'dynamic',
            'version' => 1,
            'rubric_shown' => true,
            'checked_items' => 'take_off',
            'rubric_items' => [['id' => 'aa', 'title' => 'Sign error', 'description' => '', 'points' => 1],
                ['id' => 'bb', 'title' => 'Missing units', 'description' => '', 'points' => 0.5]]])]);
        DB::table('rubric_points_breakdowns')
            ->where('question_id', $this->question_2->id)
            ->update(['applied_item_ids' => json_encode(['aa']), 'adjustment' => 0]);

        $definition = (new CanvasRubricSync())->definition($this->assignment);
        $this->assertEquals(6, $definition[1]['points']);
        $this->assertStringContainsString('Starts at full credit', $definition[1]['long_description']);
        $this->assertStringContainsString('−1 Sign error', $definition[1]['long_description']);
        $this->assertStringContainsString('−0.5 Missing units', $definition[1]['long_description']);
        $this->assertStringNotContainsString('+', $definition[1]['long_description']);

        (new CanvasRubricSync())->passBack($this->assignment);
        $assessment = $this->rubricAssessmentsSent()[0]['data']['rubric_assessment'];
        //full credit 6, minus 1 for the sign error
        $this->assertEquals(5, $assessment['_c2']['points']);
        $this->assertStringContainsString('−1 Sign error', $assessment['_c2']['comments']);
        $this->assertStringContainsString('Rubric score: 5 / 6', $assessment['_c2']['comments']);
    }

    #[Test]
    public function unchanged_results_are_not_sent_again_but_changed_ones_are()
    {
        $rubricSync = new CanvasRubricSync();
        $rubricSync->passBack($this->assignment);
        $this->canvas_requests = [];
        $rubricSync->passBack($this->assignment);
        $this->assertCount(0, $this->rubricAssessmentsSent());

        DB::table('rubric_points_breakdowns')
            ->where('question_id', $this->question_2->id)
            ->update(['applied_item_ids' => json_encode(['aa'])]);
        $rubricSync->passBack($this->assignment);
        $sent = $this->rubricAssessmentsSent();
        $this->assertCount(1, $sent);
        $this->assertEquals(6, $sent[0]['data']['rubric_assessment']['_c2']['points']);
    }

    #[Test]
    public function nothing_is_sent_before_scores_are_released_or_for_overridden_scores()
    {
        $this->assignment->update(['show_scores' => 0]);
        $this->assertEquals('skipped', (new CanvasRubricSync())->passBack($this->assignment->fresh())['type']);
        $this->assertEquals([], $this->canvas_requests);

        $this->assignment->update(['show_scores' => 1]);
        DB::table('submission_score_overrides')->insert(['user_id' => $this->student_1->id,
            'assignment_id' => $this->assignment->id,
            'question_id' => $this->question_2->id,
            'score' => '6']);
        (new CanvasRubricSync())->passBack($this->assignment->fresh());
        $assessment = $this->rubricAssessmentsSent()[0]['data']['rubric_assessment'];
        $this->assertArrayNotHasKey('_c2', $assessment);
    }

    #[Test]
    public function rubric_passback_is_only_queued_for_courses_with_the_sync_on()
    {
        ProcessCanvasRubricPassback::dispatchIfSyncable($this->assignment->id, [$this->student_1->id]);
        Bus::assertDispatched(ProcessCanvasRubricPassback::class);

        $this->course->update(['lms_sync_enabled' => 0]);
        Bus::fake();
        ProcessCanvasRubricPassback::dispatchIfSyncable($this->assignment->id, [$this->student_1->id]);
        Bus::assertNotDispatched(ProcessCanvasRubricPassback::class);
    }

    #[Test]
    public function the_rubric_is_on_the_canvas_assignment_before_scores_are_released()
    {
        $this->assignment->update(['show_scores' => 0]);
        (new \App\Services\Canvas\CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $rubrics = array_values(array_filter($this->canvas_requests, function ($request) {
            return $request['request'] === 'POST /api/v1/courses/100/rubrics';
        }));
        $this->assertCount(1, $rubrics);
        $this->assertEquals('555', (string)$rubrics[0]['data']['rubric_association']['association_id']);
        $this->assertSame('false', $rubrics[0]['data']['rubric_association']['use_for_grading']);
        $this->assertCount(2, $rubrics[0]['data']['rubric']['criteria']);
        //no results before scores are released
        $this->assertEquals([], $this->rubricAssessmentsSent());

        //unchanged in ADAPT and in Canvas: Canvas is only asked, nothing is changed
        $this->canvas_requests = [];
        (new \App\Services\Canvas\CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $this->assertEquals([], $this->rubricWrites());
    }

    #[Test]
    public function an_assignment_without_rubrics_shown_gets_no_canvas_rubric()
    {
        DB::table('questions')->update(['rubric' => null]);
        (new \App\Services\Canvas\CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $this->assertEquals([], array_values(array_filter($this->canvas_requests, function ($request) {
            return strpos($request['request'], '/rubrics') !== false;
        })));
    }

    #[Test]
    public function hiding_scores_again_removes_rubric_results_from_canvas_until_they_are_released()
    {
        (new \App\Services\Canvas\CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $this->assertCount(1, $this->rubricAssessmentsSent());

        //hidden: every row sent back blank, so Canvas shows the rubric without results
        $this->canvas_requests = [];
        $this->assignment->update(['show_scores' => 0]);
        (new \App\Services\Canvas\CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $sent = $this->rubricAssessmentsSent();
        $this->assertCount(1, $sent);
        $this->assertEquals(['_c1' => ['points' => '', 'comments' => ''], '_c2' => ['points' => '', 'comments' => '']],
            $sent[0]['data']['rubric_assessment']);
        $this->assertEquals('cleared', DB::table('canvas_rubric_passbacks')->where('user_id', $this->student_1->id)->value('status'));
        $this->assertTrue(DB::table('canvas_sync_changes')->where('item', 'rubric_results')
            ->where('note', 'like', 'Scores hidden%')->exists());

        //still hidden: nothing more is sent
        $this->canvas_requests = [];
        (new \App\Services\Canvas\CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $this->assertCount(0, $this->rubricAssessmentsSent());

        //released again: the results go back
        $this->assignment->update(['show_scores' => 1]);
        (new \App\Services\Canvas\CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $sent = $this->rubricAssessmentsSent();
        $this->assertCount(1, $sent);
        $this->assertEquals(2.5, $sent[0]['data']['rubric_assessment']['_c1']['points']);
        $this->assertEquals('success', DB::table('canvas_rubric_passbacks')->where('user_id', $this->student_1->id)->value('status'));
    }

    #[Test]
    public function a_sync_sends_rubric_results_not_sent_yet_and_lists_them_in_recent_changes()
    {
        //scores were released while Canvas couldn't take the rubric: nothing went
        $this->assignment->update(['show_scores' => 1]);
        (new \App\Services\Canvas\CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $this->assertCount(1, $this->rubricAssessmentsSent());

        $changes = collect($this->actingAs($this->instructor)
            ->getJson("/api/canvas-sync/courses/{$this->course->id}/changes")
            ->json('changes'));
        $this->assertTrue($changes->contains(function ($change) {
            return $change['label'] === 'Rubric' && $change['direction'] === 'to_canvas' && strpos($change['to'], '2 rows') === 0;
        }));
        $this->assertTrue($changes->contains(function ($change) {
            return $change['label'] === 'Rubric results' && $change['to'] === '1 student';
        }));

        //already sent: the next sync sends nothing and logs nothing
        $this->canvas_requests = [];
        $logged = DB::table('canvas_sync_changes')->count();
        (new \App\Services\Canvas\CanvasAssignmentSync())->syncCourse($this->course->fresh());
        $this->assertEquals([], $this->rubricAssessmentsSent());
        $this->assertEquals($logged, DB::table('canvas_sync_changes')->count());
    }
}
