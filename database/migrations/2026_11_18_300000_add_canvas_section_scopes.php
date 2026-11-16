<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCanvasSectionScopes extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('lti_registrations', function (Blueprint $table) {
            $table->unsignedTinyInteger('canvas_sections_scopes')
                ->nullable()
                ->comment("Whether the school's API key allows the optional endpoints for creating and renaming Canvas sections: null = not known yet (asked for at the next grant), 1 = allowed, 0 = refused (not asked for again until checked again)");
        });
        Schema::table('lms_access_tokens', function (Blueprint $table) {
            $table->unsignedTinyInteger('sections_scopes')
                ->default(0)
                ->comment('The token was granted with the endpoints for creating and renaming Canvas sections');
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
            $table->dropColumn('canvas_sections_scopes');
        });
        Schema::table('lms_access_tokens', function (Blueprint $table) {
            $table->dropColumn('sections_scopes');
        });
    }
}
