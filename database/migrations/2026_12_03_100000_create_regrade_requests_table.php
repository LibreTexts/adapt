<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every message a student sends with Contact Grader, so graders and instructors can track it on a dashboard
 * instead of relying on email alone.
 */
class CreateRegradeRequestsTable extends Migration
{
    public function up()
    {
        Schema::create('regrade_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('assignment_id');
            $table->unsignedBigInteger('question_id');
            $table->unsignedBigInteger('user_id'); //the student
            $table->unsignedBigInteger('to_user_id')->nullable(); //the grader or instructor the email went to
            $table->string('subject');
            $table->text('message');
            $table->string('status', 20)->default('open'); //open or resolved
            $table->text('response')->nullable();
            $table->unsignedBigInteger('resolved_by_user_id')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->foreign('assignment_id')->references('id')->on('assignments');
            $table->foreign('question_id')->references('id')->on('questions');
            $table->foreign('user_id')->references('id')->on('users');
            $table->foreign('to_user_id')->references('id')->on('users');
            $table->foreign('resolved_by_user_id')->references('id')->on('users');
            $table->index(['assignment_id', 'question_id', 'user_id', 'status']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('regrade_requests');
    }
}
