<?php

namespace App\Console\Commands\Cleanup;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reports questions whose solution, answer, hint, notes or text question has characters mangled by being read as
 * ISO-8859-1 instead of UTF-8 each time the question was opened for editing: a non-breaking space came back as "Â ",
 * then "Ã‚Â ", and so on; é as "Ã©". Changes nothing.
 */
class findMangledCharactersInQuestions extends Command
{
    protected $signature = 'questions:find-mangled-characters
                            {--list=20 : how many examples to show (0 for none)}
                            {--ids : print every affected question id at the end}';

    protected $description = 'Counts questions whose HTML has mangled characters (Â, Ã‚Â...) from editing. Read only.';

    const TABLES = ['questions', 'question_revisions'];
    const FIELDS = ['text_question', 'answer_html', 'solution_html', 'hint', 'notes'];

    /**
     * Certain: a non-breaking space that was mangled (Â followed by one), however it's stored.
     * Possible: any Â, Ã or â€ (the start of a mangled character), which a real word could also contain.
     */
    const CERTAIN = ["Â\u{00A0}", 'Â&nbsp;', '&Acirc;&nbsp;', '&Acirc;&#160;', 'Â&#160;'];
    const POSSIBLE = ['Â', 'Ã', 'â€', '&Acirc;', '&Atilde;', '&acirc;&euro;'];

    public function handle(): int
    {
        $affected = [];
        $rows = [];
        foreach (self::TABLES as $table) {
            foreach (self::FIELDS as $field) {
                $certain = $this->matching($table, $field, self::CERTAIN);
                $possible = $this->matching($table, $field, self::POSSIBLE);
                $rows[] = [$table, $field, $certain->count(), $possible->count()];
                foreach ($possible as $row) {
                    $question_id = $table === 'questions' ? $row->id : $row->question_id;
                    $affected[$question_id][] = [
                        'table' => $table,
                        'id' => $row->id,
                        'field' => $field,
                        'certain' => $certain->contains('id', $row->id),
                        'html' => $row->{$field}];
                }
            }
        }

        $this->info('Rows whose HTML has mangled characters (certain: a mangled non-breaking space; possible: any Â, Ã or â€).');
        $this->table(['table', 'field', 'certain', 'possible'], $rows);
        $certain_questions = collect($affected)->filter(function ($hits) {
            return collect($hits)->contains('certain', true);
        })->count();
        $this->info('Questions affected: ' . count($affected) . " possible, of which $certain_questions certain.");

        $limit = (int)$this->option('list');
        if ($limit > 0 && $affected) {
            $this->line('');
            $this->info("Examples (up to $limit):");
            $shown = 0;
            foreach ($affected as $question_id => $hits) {
                foreach ($hits as $hit) {
                    if ($shown++ >= $limit) {
                        break 2;
                    }
                    $where = $hit['table'] === 'questions' ? "question $question_id" : "question $question_id, revision {$hit['id']}";
                    $this->line(($hit['certain'] ? '[certain]  ' : '[possible] ') . "$where, {$hit['field']}: " . $this->snippet($hit['html']));
                }
            }
        }
        if ($this->option('ids') && $affected) {
            $this->line('');
            $this->info('Affected question ids:');
            $this->line(implode(',', array_keys($affected)));
        }
        return 0;
    }

    /**
     * Rows whose field contains any of the strings, compared byte for byte (the usual collation would match Â to A).
     */
    private function matching(string $table, string $field, array $strings)
    {
        $columns = $table === 'questions' ? ['id', $field] : ['id', 'question_id', $field];
        return DB::table($table)
            ->select($columns)
            ->whereNotNull($field)
            ->where(function ($query) use ($field, $strings) {
                foreach ($strings as $string) {
                    $query->orWhereRaw("CAST(`$field` AS BINARY) LIKE CAST(? AS BINARY)", ['%' . $string . '%']);
                }
            })
            ->get();
    }

    /**
     * The text around the first mangled character, on one line.
     */
    private function snippet(string $html): string
    {
        $positions = [];
        foreach (self::POSSIBLE as $string) {
            $position = mb_strpos($html, $string);
            if ($position !== false) {
                $positions[] = $position;
            }
        }
        $start = $positions ? max(0, min($positions) - 30) : 0;
        $snippet = preg_replace('/\s+/', ' ', mb_substr($html, $start, 90));
        return ($start ? '...' : '') . $snippet . '...';
    }
}
