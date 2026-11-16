<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Students in a synced Canvas course are added to ADAPT before they first open it (CanvasPreregistration), with the
 * LTI user id Canvas's Names and Roles service gives, so their scores can go back to Canvas without a launch.
 */
class CreateCanvasPreregistrations extends Migration
{
    public function up()
    {
        Schema::create('canvas_preregistrations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('user_id');
            $table->string('lti_user_id', 191);
            //the ADAPT account was made for this (rather than an existing one being used)
            $table->boolean('created_account')->default(0);
            $table->timestamp('first_launch_at')->nullable();
            $table->timestamps();
            $table->unique(['course_id', 'user_id']);
            $table->index('lti_user_id');
        });
    }

    public function down()
    {
        Schema::dropIfExists('canvas_preregistrations');
    }
}
