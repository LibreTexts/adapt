<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateCanvasCreatedByAdapt extends Migration
{
    /**
     * Canvas assignments ADAPT created (LmsAPI::createAssignment): they start as copies of ADAPT's, so their first
     * sync always makes Canvas match ADAPT, whatever the instructor chose for the rest when turning the sync on.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('canvas_created_by_adapt', function (Blueprint $table) {
            $table->id();
            $table->string('lms_course_id');
            $table->string('lms_assignment_id');
            $table->timestamps();
            $table->unique(['lms_course_id', 'lms_assignment_id']);
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('canvas_created_by_adapt');
    }
}
