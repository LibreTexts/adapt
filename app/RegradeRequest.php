<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A student's conversation with their grader about one question, started with Contact Grader and tracked until a
 * grader resolves it. A reply from the student opens it again.
 *
 * message is the student's first message and response the grader's latest written reply; the whole conversation is
 * in regrade_request_messages.
 */
class RegradeRequest extends Model
{
    const OPEN = 'open';
    const RESOLVED = 'resolved';

    protected $guarded = [];

    protected $casts = ['resolved_at' => 'datetime'];

    public function messages(): HasMany
    {
        return $this->hasMany(RegradeRequestMessage::class)->orderBy('created_at')->orderBy('id');
    }

    public static function openRequestExists(int $assignment_id, int $question_id, int $user_id): bool
    {
        return self::where('assignment_id', $assignment_id)
            ->where('question_id', $question_id)
            ->where('user_id', $user_id)
            ->where('status', self::OPEN)
            ->exists();
    }

    /**
     * The conversation a student's next message about this question belongs in: the open one if there is one,
     * otherwise the latest. Null if they've never written about it.
     */
    public static function conversationFor(int $assignment_id, int $question_id, int $user_id): ?RegradeRequest
    {
        return self::where('assignment_id', $assignment_id)
            ->where('question_id', $question_id)
            ->where('user_id', $user_id)
            ->orderByRaw("status = ? DESC", [self::OPEN])
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->first();
    }

    public function reopenForReply(): void
    {
        $this->status = self::OPEN;
        $this->resolved_by_user_id = null;
        $this->resolved_at = null;
    }
}
