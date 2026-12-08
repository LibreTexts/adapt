<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A regrade request becomes a conversation: the student's first message, the grader's replies, the student's
 * replies, each with an optional file. Existing requests are copied in: the student's message, then the reply if
 * there is one.
 */
class CreateRegradeRequestMessagesTable extends Migration
{
    public function up()
    {
        Schema::create('regrade_request_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('regrade_request_id');
            $table->unsignedBigInteger('user_id')->nullable(); //who wrote it
            $table->string('author_role', 10); //student or grader
            $table->text('message')->nullable(); //a message can be just a file
            $table->string('attachment_s3_key')->nullable();
            $table->string('attachment_filename')->nullable();
            $table->timestamps();

            //the requests are removed along with their assignment, question or student, so their messages go too
            $table->foreign('regrade_request_id')->references('id')->on('regrade_requests')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users');
            $table->index(['regrade_request_id', 'created_at']);
        });

        DB::table('regrade_requests')->orderBy('id')->chunk(500, function ($regrade_requests) {
            $messages = [];
            foreach ($regrade_requests as $regrade_request) {
                $messages[] = [
                    'regrade_request_id' => $regrade_request->id,
                    'user_id' => $regrade_request->user_id,
                    'author_role' => 'student',
                    'message' => $regrade_request->message,
                    'created_at' => $regrade_request->created_at,
                    'updated_at' => $regrade_request->created_at];
                if ($regrade_request->response !== null && trim($regrade_request->response) !== '') {
                    $replied_at = $regrade_request->resolved_at ?: $regrade_request->updated_at;
                    $messages[] = [
                        'regrade_request_id' => $regrade_request->id,
                        'user_id' => $regrade_request->resolved_by_user_id,
                        'author_role' => 'grader',
                        'message' => $regrade_request->response,
                        'created_at' => $replied_at,
                        'updated_at' => $replied_at];
                }
            }
            DB::table('regrade_request_messages')->insert($messages);
        });
    }

    public function down()
    {
        Schema::dropIfExists('regrade_request_messages');
    }
}
