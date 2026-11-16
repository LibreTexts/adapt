<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCanvasScopesCheckedAt extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('lti_registrations', function (Blueprint $table) {
            $table->timestamp('canvas_scopes_checked_at')
                ->nullable()
                ->comment("When ADAPT last asked Canvas which of its scopes the school's API key allows (App\\Services\\Canvas\\CanvasScopeProbe)");
            $table->string('canvas_scopes_check_note', 500)
                ->nullable()
                ->comment("Why the last check couldn't tell (e.g. Canvas didn't accept the redirect URI); null when it could");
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
            $table->dropColumn(['canvas_scopes_checked_at', 'canvas_scopes_check_note']);
        });
    }
}
