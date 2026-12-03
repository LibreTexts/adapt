<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/**
 * A message a student sent with Contact Grader, tracked until a grader resolves it.
 */
class RegradeRequest extends Model
{
    const OPEN = 'open';
    const RESOLVED = 'resolved';

    protected $guarded = [];

    protected $casts = ['resolved_at' => 'datetime'];

    public static function openRequestExists(int $assignment_id, int $question_id, int $user_id): bool
    {
        return self::where('assignment_id', $assignment_id)
            ->where('question_id', $question_id)
            ->where('user_id', $user_id)
            ->where('status', self::OPEN)
            ->exists();
    }
}
