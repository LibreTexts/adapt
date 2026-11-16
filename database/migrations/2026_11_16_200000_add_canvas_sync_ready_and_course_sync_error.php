<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCanvasSyncReadyAndCourseSyncError extends Migration
{
    /**
     * For the two-way Canvas sync (App\Services\Canvas):
     *
     * lti_registrations.canvas_sync_ready  the school's Canvas admin has added the sync's endpoints to ADAPT's API
     *                                      developer key (lms:canvasSyncReady); until then ADAPT doesn't ask for
     *                                      them, since Canvas refuses an access request for endpoints the key lacks
     * courses.lms_sync_error               why the last sync of the whole course didn't run (e.g. Canvas refused
     *                                      the token), shown to the instructor
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('lti_registrations', 'canvas_sync_ready')) {
            Schema::table('lti_registrations', function (Blueprint $table) {
                $table->boolean('canvas_sync_ready')->default(0);
            });
        }
        if (!Schema::hasColumn('courses', 'lms_sync_error')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->text('lms_sync_error')->after('lms_sync_enabled')->nullable();
            });
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('courses', 'lms_sync_error')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->dropColumn('lms_sync_error');
            });
        }
        if (Schema::hasColumn('lti_registrations', 'canvas_sync_ready')) {
            Schema::table('lti_registrations', function (Blueprint $table) {
                $table->dropColumn('canvas_sync_ready');
            });
        }
    }
}
