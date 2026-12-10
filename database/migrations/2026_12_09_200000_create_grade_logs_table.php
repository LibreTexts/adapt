<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Grade Tracking: every score a person changes, with what it was and what it became. Scores students get from their
 * own submissions are not logged, nor automatic recalculations. question_id is null for an assignment's total score.
 */
class CreateGradeLogsTable extends Migration
{
    public function up()
    {
        Schema::create('grade_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('assignment_id');
            $table->unsignedBigInteger('question_id')->nullable();
            $table->unsignedBigInteger('student_user_id');
            $table->unsignedBigInteger('changed_by_user_id')->nullable();
            $table->string('method', 40);
            $table->decimal('old_score', 9, 2)->nullable(); //null: there was no score
            $table->decimal('new_score', 9, 2)->nullable();
            $table->timestamps();

            //the log goes with its course or assignment; people are only ever removed rarely, so no keys on them
            $table->foreign('course_id')->references('id')->on('courses')->onDelete('cascade');
            $table->foreign('assignment_id')->references('id')->on('assignments')->onDelete('cascade');
            $table->index(['course_id', 'created_at']);
            $table->index(['assignment_id', 'created_at']);
            $table->index('student_user_id');
        });
    }

    public function down()
    {
        Schema::dropIfExists('grade_logs');
    }
}
