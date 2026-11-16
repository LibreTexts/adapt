<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCanvasRosterSync extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('sections', function (Blueprint $table) {
            $table->boolean('lms_section_unpaired')
                ->default(0)
                ->after('lms_section_id')
                ->comment('The instructor chose to leave this section without a Canvas section (Canvas sync)');
        });

        //Canvas sections the instructor chose to leave without an ADAPT section
        Schema::create('canvas_unpaired_sections', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->string('canvas_section_id', 50);
            $table->timestamps();
            $table->unique(['course_id', 'canvas_section_id']);
            $table->foreign('course_id')->references('id')->on('courses')->onDelete('cascade');
        });

        //students removed from the Canvas course, waiting for the instructor: unenroll from ADAPT or keep
        Schema::create('canvas_roster_pending', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('user_id');
            $table->string('canvas_user_id', 50);
            $table->timestamp('emailed_at')->nullable();
            $table->timestamps();
            $table->unique(['course_id', 'user_id']);
            $table->foreign('course_id')->references('id')->on('courses')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        });

        //students the instructor chose to keep in ADAPT although they're no longer in the Canvas course
        Schema::create('canvas_roster_kept', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
            $table->unique(['course_id', 'user_id']);
            $table->foreign('course_id')->references('id')->on('courses')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        });

        //what the roster sync did (or the instructor decided), for "Recent changes"
        Schema::create('canvas_roster_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('student_name')->comment('kept after an unenrollment removes the student from the course');
            $table->string('kind', 20)->comment('moved, placed (at first launch), unenrolled, kept');
            $table->string('from_section')->nullable();
            $table->string('to_section')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['course_id', 'created_at']);
            $table->foreign('course_id')->references('id')->on('courses')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('canvas_roster_changes');
        Schema::dropIfExists('canvas_roster_kept');
        Schema::dropIfExists('canvas_roster_pending');
        Schema::dropIfExists('canvas_unpaired_sections');
        Schema::table('sections', function (Blueprint $table) {
            $table->dropColumn('lms_section_unpaired');
        });
    }
}
