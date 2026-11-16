<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCanvasSyncIncludesBlockedAt extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('lti_registrations', function (Blueprint $table) {
            $table->timestamp('canvas_sync_includes_blocked_at')
                ->nullable()
                ->comment('When a Canvas sync last found the API key dropping include parameters ("Allow Include Parameters" off); null once a sync gets them');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('lti_registrations', function (Blueprint $table) {
            $table->dropColumn('canvas_sync_includes_blocked_at');
        });
    }
}
