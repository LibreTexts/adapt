<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddGradesReleasedToCanvasSyncStates extends Migration
{
    /**
     * canvas_assignment_sync_states.grades_released: whether the assignment's grades were last left in Canvas as
     * released (sent) or held (removed), so the sync knows when ADAPT's "scores released" changed
     * (CanvasAssignmentSync::_holdOrReleaseGrades).  null: not handled yet.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('canvas_assignment_sync_states', 'grades_released')) {
            Schema::table('canvas_assignment_sync_states', function (Blueprint $table) {
                $table->boolean('grades_released')->nullable()->after('state');
            });
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('canvas_assignment_sync_states', 'grades_released')) {
            Schema::table('canvas_assignment_sync_states', function (Blueprint $table) {
                $table->dropColumn('grades_released');
            });
        }
    }
}
