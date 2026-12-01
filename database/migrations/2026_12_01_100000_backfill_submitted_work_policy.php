<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Creating an assignment or template with "Can Submit Work" on didn't save its Submitted Work Policy (fixed in
 * AssignmentProperties::getAssignmentProperties), so some have can_submit_work = 1 and no policy.
 *
 * Without a policy, scores were never held for approval (as with "optional"), but the question page treated it as
 * required: "Submit Work (required)" and a "you must also submit your work" warning. Setting "optional" keeps how
 * these have been graded and fixes what students see.
 */
class BackfillSubmittedWorkPolicy extends Migration
{
    public function up()
    {
        foreach (['assignments', 'assignment_templates'] as $table) {
            DB::table($table)
                ->where('can_submit_work', 1)
                ->whereNull('submitted_work_policy')
                ->update(['submitted_work_policy' => 'optional']);
        }
    }

    public function down()
    {
        //nothing to undo: which rows had no policy isn't recorded, and "optional" matches how they behaved
    }
}
