<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCanvasSyncAdaptName extends Migration
{
    /**
     * @return void
     */
    public function up()
    {
        Schema::table('canvas_assignment_sync_states', function (Blueprint $table) {
            $table->string('adapt_name', 255)
                ->nullable()
                ->after('first_winner')
                ->comment("The ADAPT assignment name as of the last sync: renaming it in ADAPT sends the new name to Canvas (names only go from ADAPT to Canvas)");
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::table('canvas_assignment_sync_states', function (Blueprint $table) {
            $table->dropColumn('adapt_name');
        });
    }
}
