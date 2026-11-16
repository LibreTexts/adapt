<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCanvasSyncPermissionTracking extends Migration
{
    /**
     * For finding out automatically whether a school's Canvas allows the two-way sync (CanvasSyncPermission):
     *
     * lms_access_tokens.sync_scopes                   the token was granted with the sync's endpoints
     * lti_registrations.canvas_sync_refused_at        when Canvas last refused the sync's endpoints (invalid_scope)
     * lti_registrations.canvas_sync_admin_emailed_at  when the school's Canvas admin was last asked to enable them
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('lms_access_tokens', 'sync_scopes')) {
            Schema::table('lms_access_tokens', function (Blueprint $table) {
                $table->boolean('sync_scopes')->default(0)->after('refresh_token');
            });
        }
        Schema::table('lti_registrations', function (Blueprint $table) {
            if (!Schema::hasColumn('lti_registrations', 'canvas_sync_refused_at')) {
                $table->timestamp('canvas_sync_refused_at')->nullable();
            }
            if (!Schema::hasColumn('lti_registrations', 'canvas_sync_admin_emailed_at')) {
                $table->timestamp('canvas_sync_admin_emailed_at')->nullable();
            }
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::table('lti_registrations', function (Blueprint $table) {
            foreach (['canvas_sync_refused_at', 'canvas_sync_admin_emailed_at'] as $column) {
                if (Schema::hasColumn('lti_registrations', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
        if (Schema::hasColumn('lms_access_tokens', 'sync_scopes')) {
            Schema::table('lms_access_tokens', function (Blueprint $table) {
                $table->dropColumn('sync_scopes');
            });
        }
    }
}
