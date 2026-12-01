<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which kinds of questions Secondary Approval ("Can Submit Work") applies to:
 * any of auto_graded, open_ended, auto_graded_and_open_ended.
 * NULL means all of them, so existing assignments and templates keep their current behavior.
 */
class AddSubmittedWorkQuestionTypesToAssignments extends Migration
{
    public function up()
    {
        foreach (['assignments', 'assignment_templates'] as $table_name) {
            Schema::table($table_name, function (Blueprint $table) {
                $table->json('submitted_work_question_types')->after('submitted_work_policy')->nullable();
            });
        }
    }

    public function down()
    {
        foreach (['assignments', 'assignment_templates'] as $table_name) {
            Schema::table($table_name, function (Blueprint $table) {
                $table->dropColumn('submitted_work_question_types');
            });
        }
    }
}
