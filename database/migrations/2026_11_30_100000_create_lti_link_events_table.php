<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateLtiLinkEventsTable extends Migration
{
    /**
     * A trail for support: an ADAPT course shared with a second Canvas course, a link moved after a warning, or a
     * copy of an ADAPT course made for a (copied) Canvas course from the "link this assignment" page.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('lti_link_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('assignment_id')->nullable();
            $table->string('action', 20)->comment('share, move or copy');
            $table->string('canvas_course')->nullable()->comment('the Canvas course linked from: name (Canvas course number)');
            $table->string('other_canvas_course')->nullable()->comment('the Canvas course the ADAPT course or assignment was already used with');
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['course_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('lti_link_events');
    }
}
