<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The per-school switch for adding Canvas students before they open ADAPT was removed: it's always on.
 */
class DropCanvasPreregisterSetting extends Migration
{
    public function up()
    {
        if (Schema::hasColumn('lti_registrations', 'canvas_preregister')) {
            Schema::table('lti_registrations', function (Blueprint $table) {
                $table->dropColumn('canvas_preregister');
            });
        }
    }

    public function down()
    {
    }
}
