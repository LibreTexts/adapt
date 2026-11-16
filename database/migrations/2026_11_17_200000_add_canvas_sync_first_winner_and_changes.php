<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCanvasSyncFirstWinnerAndChanges extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('canvas_assignment_sync_states', function (Blueprint $table) {
            $table->string('first_winner', 10)
                ->nullable()
                ->after('state')
                ->comment("The instructor's choice when turning the sync on: which side wins where the two differ on the first sync (adapt or canvas); null = adapt");
        });

        Schema::create('canvas_sync_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('assignment_id');
            $table->string('item', 100)->comment('a sync state key: published, base, points, section:<id>, student:<id>');
            $table->string('direction', 20)->comment('to_canvas, to_adapt (automatic, or accepted by the instructor), kept_adapt (the instructor kept ADAPT\'s), refused (points from Canvas ADAPT couldn\'t take), dropped (changed in ADAPT before a decision)');
            $table->json('from_value')->nullable();
            $table->json('to_value')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('emailed_at')->nullable();
            $table->timestamps();
            $table->index(['course_id', 'created_at']);
            $table->foreign('course_id')->references('id')->on('courses')->onDelete('cascade');
            $table->foreign('assignment_id')->references('id')->on('assignments')->onDelete('cascade');
        });

        //dates and points changed in Canvas wait here until the instructor accepts them (or keeps ADAPT's)
        Schema::create('canvas_sync_pending', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('assignment_id');
            $table->string('item', 100);
            $table->json('adapt_value')->nullable();
            $table->json('canvas_value')->nullable();
            $table->text('cannot_accept_reason')->nullable()->comment('e.g. points from Canvas after students have submitted');
            $table->timestamp('emailed_at')->nullable();
            $table->timestamps();
            $table->unique(['assignment_id', 'item']);
            $table->foreign('course_id')->references('id')->on('courses')->onDelete('cascade');
            $table->foreign('assignment_id')->references('id')->on('assignments')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('canvas_sync_pending');
        Schema::dropIfExists('canvas_sync_changes');
        Schema::table('canvas_assignment_sync_states', function (Blueprint $table) {
            $table->dropColumn('first_winner');
        });
    }
}
