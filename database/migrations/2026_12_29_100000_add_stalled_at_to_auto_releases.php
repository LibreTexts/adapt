<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddStalledAtToAutoReleases extends Migration
{
    /**
     * Set when an auto-release was held because submissions still needed grading.
     * The instructor is emailed once and then releases the scores/statistics manually.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('auto_releases', function (Blueprint $table) {
            $table->timestamp('show_scores_stalled_at')->nullable();
            $table->timestamp('students_can_view_assignment_statistics_stalled_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('auto_releases', function (Blueprint $table) {
            $table->dropColumn(['show_scores_stalled_at', 'students_can_view_assignment_statistics_stalled_at']);
        });
    }
}
