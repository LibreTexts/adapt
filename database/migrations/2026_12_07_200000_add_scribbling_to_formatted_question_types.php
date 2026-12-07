<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lists "Scribbling" among the question bank's native question types. The list is otherwise only rebuilt by
 * php artisan create:formattedQuestionTypes; each Scribbling question gets its own row in formatted_question_types
 * when it is saved.
 */
class AddScribblingToFormattedQuestionTypes extends Migration
{
    public function up()
    {
        if (!DB::table('formatted_question_type_technology')
            ->where('technology', 'qti')
            ->where('formatted_question_type', 'Scribbling')
            ->exists()) {
            DB::table('formatted_question_type_technology')->insert([
                'technology' => 'qti',
                'formatted_question_type' => 'Scribbling',
                'created_at' => now(),
                'updated_at' => now()
            ]);
        }
    }

    public function down()
    {
        DB::table('formatted_question_type_technology')
            ->where('technology', 'qti')
            ->where('formatted_question_type', 'Scribbling')
            ->delete();
    }
}
