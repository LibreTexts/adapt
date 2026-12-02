<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who entered each question score override (user_id is the student). Overrides entered before this
 * migration have no record of who entered them, so the column is nullable.
 */
class AddEnteredByUserIdToSubmissionScoreOverrides extends Migration
{
    public function up()
    {
        Schema::table('submission_score_overrides', function (Blueprint $table) {
            $table->unsignedBigInteger('entered_by_user_id')->nullable()->after('score');
            $table->foreign('entered_by_user_id')->references('id')->on('users');
        });
    }

    public function down()
    {
        Schema::table('submission_score_overrides', function (Blueprint $table) {
            $table->dropForeign(['entered_by_user_id']);
            $table->dropColumn('entered_by_user_id');
        });
    }
}
