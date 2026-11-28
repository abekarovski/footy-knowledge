<?php

namespace Database\Seeders;

use App\Models\AssociationPuzzle;
use App\Models\ConnectionSet;
use App\Models\QuizQuestion;
use App\Models\StepPuzzle;
use App\Models\Word;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Game content from the JSON files in database/seeders/data (copied from the original quiz). Idempotent: rows are
 * matched on their natural key (word, title, question, answer, connection) and updated in place, never duplicated.
 */
class ContentSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $this->words();
            $this->connections();
            $this->quiz();
            $this->steps();
            $this->associations();
        });
    }

    private function words(): void
    {
        $rows = array_map(fn (string $w) => ['word' => $w], $this->data('words'));
        Word::query()->upsert($rows, ['word']);
    }

    private function connections(): void
    {
        foreach ($this->data('connection_sets') as $set) {
            $model = ConnectionSet::query()->updateOrCreate(['title' => $set['title']]);
            foreach ($set['pairs'] as $position => $pair) {
                $model->pairs()->updateOrCreate(['position' => $position], ['left' => $pair['left'], 'right' => $pair['right']]);
            }
            $model->pairs()->where('position', '>=', count($set['pairs']))->delete();
        }
    }

    private function quiz(): void
    {
        foreach ($this->data('quiz_questions') as $q) {
            QuizQuestion::query()->updateOrCreate(
                ['question' => $q['question']],
                ['options' => $q['options'], 'correct_option' => $q['correct_option']],
            );
        }
    }

    private function steps(): void
    {
        foreach ($this->data('step_puzzles') as $p) {
            StepPuzzle::query()->updateOrCreate(['answer' => $p['answer']], ['aliases' => $p['aliases'], 'clues' => $p['clues']]);
        }
    }

    private function associations(): void
    {
        foreach ($this->data('association_puzzles') as $p) {
            $puzzle = AssociationPuzzle::query()->updateOrCreate(['connection' => $p['connection']], ['final_keys' => $p['final_keys']]);
            foreach ($p['columns'] as $c) {
                $puzzle->columns()->updateOrCreate(
                    ['letter' => $c['letter']],
                    ['clues' => $c['clues'], 'solution' => $c['solution'], 'aliases' => $c['aliases']],
                );
            }
        }
    }

    /**
     * @return list<mixed>
     */
    private function data(string $name): array
    {
        return json_decode((string) file_get_contents(__DIR__."/data/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
    }
}
