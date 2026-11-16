<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCanvasSyncCanvasName extends Migration
{
    /**
     * @return void
     */
    public function up()
    {
        Schema::table('canvas_assignment_sync_states', function (Blueprint $table) {
            $table->string('canvas_name', 255)
                ->nullable()
                ->after('adapt_name')
                ->comment("The Canvas assignment name as of the last sync: a different one means it was renamed in Canvas, which waits for the instructor's OK");
        });
        Schema::table('assignments', function (Blueprint $table) {
            $table->string('previous_lms_assignment_id')
                ->nullable()
                ->after('lms_assignment_id')
                ->comment('The Canvas (LMS) assignment this was linked to before it was unlinked: relinking reuses it when it is still in the LMS course');
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::table('canvas_assignment_sync_states', function (Blueprint $table) {
            $table->dropColumn('canvas_name');
        });
        Schema::table('assignments', function (Blueprint $table) {
            $table->dropColumn('previous_lms_assignment_id');
        });
    }
}
