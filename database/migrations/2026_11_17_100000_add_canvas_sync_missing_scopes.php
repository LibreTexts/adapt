<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCanvasSyncMissingScopes extends Migration
{
    /**
     * lti_registrations.canvas_sync_missing_scopes: the API endpoints Canvas said it wouldn't grant the last time it
     * refused ADAPT's sync permissions (from its invalid_scope message), shown on the LMS Status tab.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('lti_registrations', 'canvas_sync_missing_scopes')) {
            Schema::table('lti_registrations', function (Blueprint $table) {
                $table->json('canvas_sync_missing_scopes')->nullable();
            });
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('lti_registrations', 'canvas_sync_missing_scopes')) {
            Schema::table('lti_registrations', function (Blueprint $table) {
                $table->dropColumn('canvas_sync_missing_scopes');
            });
        }
    }
}
