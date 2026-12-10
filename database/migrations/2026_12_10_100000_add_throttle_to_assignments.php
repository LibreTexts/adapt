<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Threaded assignments: students work through the questions in order.
 *   throttle: null (off), 'progress' (later questions can't be seen yet) or 'submissions' (they can be seen but not
 *   submitted yet)
 *   throttle_requires_correct: 0 = a question must be submitted before the next opens (Mode A); 1 = auto-graded
 *   questions must be correct, or out of attempts, before the next opens (Mode B)
 */
class AddThrottleToAssignments extends Migration
{
    public function up()
    {
        Schema::table('assignments', function (Blueprint $table) {
            $table->string('throttle', 20)->nullable()->after('number_of_randomized_assessments');
            $table->boolean('throttle_requires_correct')->default(0)->after('throttle');
        });
    }

    public function down()
    {
        Schema::table('assignments', function (Blueprint $table) {
            $table->dropColumn(['throttle', 'throttle_requires_correct']);
        });
    }
}
