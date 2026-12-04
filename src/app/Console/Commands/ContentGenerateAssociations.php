<?php

namespace App\Console\Commands;

use App\Catalogue\CatalogueSync;
use App\Content\Drafting\DraftWriter;
use App\Content\Generation\Associations\AssociationsGenerator;
use App\Content\Generation\Associations\CatalogueFacts;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use JsonException;
use RuntimeException;

/**
 * Writes the generated Associations puzzles (App\Content\Generation\Associations\AssociationsGenerator) to
 * associations-generated.json of the content pack, for a reviewed PR; content:sync publishes them. It runs on a
 * developer machine after catalogue:sync, and refuses a database that was not synced from the snapshot (--snapshot,
 * else config content.catalogue_path). It reads the database, the popularity of every entity from the snapshot's
 * sitelinks.jsonl, the current output file (its puzzles keep their keys) and the clue A1 of the hand-written puzzles
 * and drafts. It writes nothing to the database and sends no request. The same
 * database and files give the same bytes.
 */
#[Signature('content:generate-associations {--snapshot= : Snapshot directory the database was synced from, instead of config content.catalogue_path} {--out= : Output file instead of <content.path>/associations-generated.json}')]
#[Description('Generate Associations puzzles from the synced catalogue into associations-generated.json')]
class ContentGenerateAssociations extends Command
{
    public function handle(AnswerMatcher $matcher): int
    {
        $snapshot = $this->option('snapshot');
        $snapshot = is_string($snapshot) && $snapshot !== '' ? $snapshot : (string) config('content.catalogue_path');
        if (CatalogueSync::unchanged($snapshot) === null) {
            $this->error("The database was not synced from the catalogue snapshot in {$snapshot}: run catalogue:sync first. Nothing was written.");

            return self::FAILURE;
        }

        $content = mb_rtrim((string) config('content.path'), '/');
        $out = $this->option('out');
        $out = is_string($out) && $out !== '' ? $out : "{$content}/associations-generated.json";
        try {
            $previous = File::exists($out) ? $this->items($out) : [];
            $usedA1 = $this->usedA1([
                "{$content}/associations.json",
                ...File::glob(mb_rtrim((string) config('content.drafts_path'), '/').'/associations-*.json'),
            ]);
        } catch (RuntimeException $e) {
            $this->error("{$e->getMessage()} Nothing was written.");

            return self::FAILURE;
        }

        $generator = new AssociationsGenerator(
            $matcher,
            config('content.associations.difficulty'),
            config('content.associations.caps'),
            config('content.associations.per_anchor'),
        );
        try {
            $facts = CatalogueFacts::load((int) config('content.associations.min_sitelinks'), $snapshot);
        } catch (RuntimeException $e) {
            $this->error("{$e->getMessage()} Nothing was written.");

            return self::FAILURE;
        }
        $items = $generator->generate($facts, $previous, $usedA1);

        File::ensureDirectoryExists(dirname($out));
        File::put($out, DraftWriter::encode($items));
        $this->report($items, $previous);

        return self::SUCCESS;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<mixed>  $previous
     */
    private function report(array $items, array $previous): void
    {
        $old = [];
        foreach ($previous as $item) {
            if (is_array($item) && is_string($item['key'] ?? null)) {
                $old[$item['key']] = true;
            }
        }
        foreach (AssociationsGenerator::KINDS as $kind) {
            $keys = array_filter(array_column($items, 'key'), fn (string $key) => str_starts_with($key, "{$kind}-"));
            $kept = count(array_filter($keys, fn (string $key) => isset($old[$key])));
            $this->line("{$kind}: ".count($keys)." puzzles ({$kept} kept, ".(count($keys) - $kept).' new)');
        }
        $levels = array_count_values(array_column($items, 'difficulty'));
        $this->line(sprintf('difficulty 1: %d, 2: %d, 3: %d', $levels[1] ?? 0, $levels[2] ?? 0, $levels[3] ?? 0));
        $this->line('total: '.count($items));
    }

    /**
     * @return list<mixed>
     *
     * @throws RuntimeException when the file is not a JSON list
     */
    private function items(string $path): array
    {
        try {
            $items = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("{$path} is not valid JSON ({$e->getMessage()}).");
        }
        if (! is_array($items) || ! array_is_list($items)) {
            throw new RuntimeException("{$path} is not a JSON list.");
        }

        return $items;
    }

    /**
     * @param  list<string>  $files  pack-format Associations files; one that is not there is skipped
     * @return list<string> norm() of the clue A1 of every item
     */
    private function usedA1(array $files): array
    {
        $used = [];
        foreach (array_filter($files, File::exists(...)) as $file) {
            foreach ($this->items($file) as $item) {
                $clue = data_get($item, 'columns.0.clues.0');
                if (is_string($clue)) {
                    $used[] = TextNormalizer::norm($clue);
                }
            }
        }

        return $used;
    }
}
