<?php

namespace Tests\Feature;

use App\Assignment;
use App\AssignmentSyncQuestion;
use App\Course;
use App\Question;
use App\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use function factory;

class RichTextOpenEndedTypeTest extends TestCase
{
    private $user;
    private $assignment;

    public function setup(): void
    {
        parent::setUp();
        $this->user = factory(User::class)->create();
        $course = factory(Course::class)->create(['user_id' => $this->user->id]);
        $this->assignment = factory(Assignment::class)->create(['course_id' => $course->id]);
    }

    private function _addAndGetRow(string $type): object
    {
        $question = factory(Question::class)->create(['open_ended_submission_type' => $type]);
        $this->actingAs($this->user)
            ->postJson("/api/assignments/{$this->assignment->id}/questions/$question->id")
            ->assertJson(['type' => 'success']);
        return \DB::table('assignment_question')
            ->where('assignment_id', $this->assignment->id)
            ->where('question_id', $question->id)
            ->first();
    }

    #[Test]
    public function rich_text_question_is_added_as_text_with_rich_editor()
    {
        $row = $this->_addAndGetRow('rich text');
        $this->assertEquals('text', $row->open_ended_submission_type);
        $this->assertEquals('rich', $row->open_ended_text_editor);
    }

    #[Test]
    public function plain_text_question_is_added_as_text_with_plain_editor()
    {
        $row = $this->_addAndGetRow('plain text');
        $this->assertEquals('text', $row->open_ended_submission_type);
        $this->assertEquals('plain', $row->open_ended_text_editor);
    }

    #[Test]
    public function other_types_are_unchanged()
    {
        $this->assertEquals(['file', null], AssignmentSyncQuestion::openEndedTypeForAssignment('file', null));
        $this->assertEquals(['text', 'plain'], AssignmentSyncQuestion::openEndedTypeForAssignment('text', 'plain'));
        $this->assertEquals(['text', 'rich'], AssignmentSyncQuestion::openEndedTypeForAssignment('text', null));
    }
}
