<?php

namespace App\Puzzles;

use App\Enums\PuzzleEntityRole;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Derives the puzzle_entities rows with role tag from puzzles.tags (Wikidata QIDs) and the entities that exist now.
 * Puzzle::syncEntities() writes them on a save; this covers what a save cannot: db:seed syncs the content pack before
 * the catalogue, so a tag may name an entity that is created later. App\Scopes\ScopeResolver::resolve() runs it first.
 */
class PuzzleTags
{
    /** Puzzles per read, QIDs per lookup and rows per insert or delete statement. */
    private const int CHUNK = 1000;

    /**
     * Brings the tag rows of every puzzle in line with its tags, in one transaction: inserts only the missing rows
     * and deletes only the stale ones, so a second run writes nothing. A QID with no entity gives no row. Fires no
     * model events.
     *
     * @return int the rows inserted and deleted
     */
    public function sync(): int
    {
        return DB::transaction(function (): int {
            $wanted = $this->wanted();
            $stale = [];
            foreach (DB::table('puzzle_entities')->where('role', PuzzleEntityRole::Tag->value)->get(['id', 'puzzle_id', 'entity_id']) as $row) {
                $key = $row->puzzle_id.'|'.$row->entity_id;
                if (isset($wanted[$key])) {
                    unset($wanted[$key]);
                } else {
                    $stale[] = $row->id;
                }
            }

            foreach (array_chunk($stale, self::CHUNK) as $ids) {
                DB::table('puzzle_entities')->whereIn('id', $ids)->delete();
            }
            foreach (array_chunk(array_values($wanted), self::CHUNK) as $rows) {
                DB::table('puzzle_entities')->insert($rows);
            }

            return count($stale) + count($wanted);
        });
    }

    /**
     * The tag rows the puzzles' tags give, keyed by "puzzle_id|entity_id".
     *
     * @return array<string, array{puzzle_id: int, entity_id: int, role: string}>
     */
    private function wanted(): array
    {
        $tags = [];
        DB::table('puzzles')->whereNotNull('tags')->select(['id', 'tags'])
            ->chunkById(self::CHUNK, function (Collection $puzzles) use (&$tags) {
                foreach ($puzzles as $puzzle) {
                    $tags[(int) $puzzle->id] = (array) json_decode((string) $puzzle->tags, true);
                }
            });

        $entities = [];
        foreach (array_chunk(array_values(array_unique(array_merge([], ...array_values($tags)))), self::CHUNK) as $qids) {
            $entities += DB::table('entities')->whereIn('wikidata_qid', $qids)->pluck('id', 'wikidata_qid')->all();
        }

        $wanted = [];
        foreach ($tags as $puzzleId => $qids) {
            foreach ($qids as $qid) {
                if (isset($entities[$qid])) {
                    $wanted[$puzzleId.'|'.$entities[$qid]] = [
                        'puzzle_id' => $puzzleId, 'entity_id' => (int) $entities[$qid], 'role' => PuzzleEntityRole::Tag->value,
                    ];
                }
            }
        }

        return $wanted;
    }
}
