<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateCanvasSyncTables extends Migration
{
    /**
     * Tables for keeping ADAPT and Canvas in step (see App\Services\Canvas):
     *
     * courses.lms_sync_enabled          the instructor's switch for the two-way sync of an API-linked course
     * sections.lms_section_id           the Canvas section an ADAPT section stands for (matched by name when blank)
     * canvas_assignment_sync_states     the last state both sides agreed on, per assignment; a field that differs
     *                                   from it on one side only was changed on that side; late_penalty_check_at
     *                                   is set when due dates copied from Canvas mean late penalties may need
     *                                   recalculating, until the instructor has been asked; late_penalty_emailed_at
     *                                   is when the instructor was last emailed about it (email:canvasLatePenaltyChecks)
     * canvas_users                      ADAPT user <-> Canvas user id, per LTI registration
     * canvas_group_sets                 a Discuss-it question whose groups come from a Canvas group set
     * canvas_group_memberships          the members of each Canvas group, by Canvas user id
     * canvas_rubrics                    the Canvas rubric made for an assignment, and which criterion is which
     * canvas_rubric_passbacks           what was last sent for each student, so unchanged assessments aren't resent
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('courses', 'lms_sync_enabled')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->boolean('lms_sync_enabled')->after('lms_course_id')->default(0);
            });
        }
        if (!Schema::hasColumn('sections', 'lms_section_id')) {
            Schema::table('sections', function (Blueprint $table) {
                $table->string('lms_section_id')->after('crn')->nullable();
            });
        }

        Schema::create('canvas_assignment_sync_states', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('assignment_id')->unique();
            $table->string('lms_assignment_id');
            $table->json('state')->nullable();
            $table->json('failures')->nullable();
            $table->json('warnings')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('late_penalty_check_at')->nullable();
            $table->timestamp('late_penalty_emailed_at')->nullable();
            $table->timestamps();
            $table->foreign('assignment_id')->references('id')->on('assignments')->onDelete('cascade');
        });

        Schema::create('canvas_users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('lti_registration_id');
            $table->string('canvas_user_id');
            $table->timestamps();
            $table->unique(['user_id', 'lti_registration_id']);
            $table->index(['lti_registration_id', 'canvas_user_id']);
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        });

        Schema::create('canvas_group_sets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('assignment_id');
            $table->unsignedBigInteger('question_id');
            $table->string('lms_group_category_id');
            $table->string('lms_group_category_name')->nullable();
            $table->json('groups');
            $table->timestamp('synced_at')->nullable();
            $table->text('message')->nullable();
            $table->timestamps();
            $table->unique(['assignment_id', 'question_id']);
            $table->foreign('assignment_id')->references('id')->on('assignments')->onDelete('cascade');
        });

        Schema::create('canvas_group_memberships', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->string('lms_group_category_id');
            $table->string('lms_group_id');
            $table->string('canvas_user_id');
            $table->timestamps();
            $table->unique(['course_id', 'lms_group_category_id', 'canvas_user_id'], 'canvas_group_memberships_unique');
            $table->foreign('course_id')->references('id')->on('courses')->onDelete('cascade');
        });

        Schema::create('canvas_rubrics', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('assignment_id')->unique();
            $table->string('lms_rubric_id');
            $table->string('lms_rubric_association_id')->nullable();
            $table->json('criteria_map');
            $table->string('definition_hash', 64);
            $table->timestamps();
            $table->foreign('assignment_id')->references('id')->on('assignments')->onDelete('cascade');
        });

        Schema::create('canvas_rubric_passbacks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('assignment_id');
            $table->unsignedBigInteger('user_id');
            $table->string('status', 16);
            $table->string('assessment_hash', 64)->nullable();
            $table->text('message')->nullable();
            $table->timestamps();
            $table->unique(['assignment_id', 'user_id']);
            $table->foreign('assignment_id')->references('id')->on('assignments')->onDelete('cascade');
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('canvas_rubric_passbacks');
        Schema::dropIfExists('canvas_rubrics');
        Schema::dropIfExists('canvas_group_memberships');
        Schema::dropIfExists('canvas_group_sets');
        Schema::dropIfExists('canvas_users');
        Schema::dropIfExists('canvas_assignment_sync_states');
        if (Schema::hasColumn('sections', 'lms_section_id')) {
            Schema::table('sections', function (Blueprint $table) {
                $table->dropColumn('lms_section_id');
            });
        }
        if (Schema::hasColumn('courses', 'lms_sync_enabled')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->dropColumn('lms_sync_enabled');
            });
        }
    }
}
