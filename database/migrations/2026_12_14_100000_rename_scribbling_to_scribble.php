<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The question type "Scribbling" is now called "Scribble": renames it in the question bank's list of native types and
 * on the questions already saved with it.
 */
class RenameScribblingToScribble extends Migration
{
    public function up()
    {
        $this->rename('Scribbling', 'Scribble');
    }

    public function down()
    {
        $this->rename('Scribble', 'Scribbling');
    }

    private function rename(string $from, string $to): void
    {
        if (DB::table('formatted_question_type_technology')->where('technology', 'qti')->where('formatted_question_type', $to)->exists()) {
            DB::table('formatted_question_type_technology')->where('technology', 'qti')->where('formatted_question_type', $from)->delete();
        } else {
            DB::table('formatted_question_type_technology')->where('technology', 'qti')->where('formatted_question_type', $from)
                ->update(['formatted_question_type' => $to, 'updated_at' => now()]);
        }
        DB::table('formatted_question_types')->where('formatted_question_type', $from)
            ->update(['formatted_question_type' => $to, 'updated_at' => now()]);
    }
}
