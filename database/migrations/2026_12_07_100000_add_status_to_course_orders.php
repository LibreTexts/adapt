<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a course sits on an instructor's My Courses page: Active, Sandbox (a course brought in to look
 * through, not to teach) or Archived. It is kept per instructor on course_orders, so a co-instructor can
 * archive a course without moving it for the main instructor. It changes nothing for students: whether
 * students see a course is still the course's own Shown setting.
 */
class AddStatusToCourseOrders extends Migration
{
    public function up()
    {
        Schema::table('course_orders', function (Blueprint $table) {
            $table->enum('status', ['active', 'sandbox', 'archived'])->default('active')->after('order');
        });
    }

    public function down()
    {
        Schema::table('course_orders', function (Blueprint $table) {
            $table->dropColumn('status');
        });
    }
}
