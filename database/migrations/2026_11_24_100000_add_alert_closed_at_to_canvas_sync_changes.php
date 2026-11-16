<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddAlertClosedAtToCanvasSyncChanges extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('canvas_sync_changes', function (Blueprint $table) {
            $table->timestamp('alert_closed_at')
                ->nullable()
                ->after('emailed_at')
                ->comment('points from Canvas ADAPT did not take: when the instructor closed the alert about it on the assignments page');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('canvas_sync_changes', function (Blueprint $table) {
            $table->dropColumn('alert_closed_at');
        });
    }
}
