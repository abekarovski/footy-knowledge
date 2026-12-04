<?php

use App\Catalogue\Identity\NameForms;
use App\Content\ContentPack;
use App\Content\Generation\StepAliases;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;
use Tests\Fixtures\ContentPackFixture;

// The drafts of the hand-written player puzzles (database/content/drafts/step-by-step-players.json). Temporary: it
// goes with the file once the owner has checked the tier 1 or tier 2 pages and moved the puzzles into
// step_by_step.json.

afterEach(function () {
    ContentPackFixture::cleanup();
});

/** @return list<array<string, mixed>> */
function sbsPlayerDrafts(): array
{
    $json = (string) file_get_contents(database_path('content/drafts/step-by-step-players.json'));
    $items = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    return is_array($items) && array_is_list($items) ? $items : [];
}

/** @return list<array<string, mixed>> a live pack file */
function sbsPlayerDraftPack(string $name): array
{
    return json_decode((string) file_get_contents(database_path("content/$name.json")), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array<string, array<string, mixed>> the entities of entities.json by QID */
function sbsPlayerDraftEntities(): array
{
    return array_column(sbsPlayerDraftPack('entities'), null, 'qid');
}

/**
 * The snapshot lines of the wanted QIDs, with the entity kind of their file.
 *
 * @param  list<string>  $qids
 * @return array<string, array{kind: string, name: string}>
 */
function sbsPlayerDraftSnapshot(array $qids): array
{
    $wanted = array_fill_keys($qids, true);
    $found = [];
    foreach (['people' => 'person', 'clubs' => 'club', 'nations' => 'nation', 'stadiums' => 'stadium', 'competitions' => 'competition'] as $file => $kind) {
        $handle = fopen(database_path("catalogue/$file.jsonl"), 'r');
        while (($line = fgets($handle)) !== false) {
            if (preg_match('/^\{"qid":"(Q[0-9]+)"/', $line, $match) === 1 && isset($wanted[$match[1]])) {
                $found[$match[1]] = ['kind' => $kind, 'name' => json_decode($line, true, flags: JSON_THROW_ON_ERROR)['name']];
            }
        }
        fclose($handle);
    }

    return $found;
}

/** @return array<string, array{kind: string, name: string}> the snapshot lines of every answer, tag and entity */
function sbsPlayerDraftReferenced(): array
{
    $qids = [];
    foreach (sbsPlayerDrafts() as $item) {
        array_push($qids, $item['answer'], ...$item['tags'], ...array_column($item['entities'], 'qid'));
    }

    return sbsPlayerDraftSnapshot(array_values(array_unique($qids)));
}

/** @return list<string> the name, the pack or draft aliases and the extra aliases of an item's answer */
function sbsPlayerDraftNames(array $item): array
{
    $pack = sbsPlayerDraftEntities();
    $entity = $pack[$item['answer']] ?? array_column($item['entities'], null, 'qid')[$item['answer']] ?? [];

    return [$item['name'], ...array_column($entity['aliases'] ?? [], 'alias'), ...$item['extra_aliases']];
}

it('holds 50 puzzles with distinct keys and answers that step_by_step.json does not have', function () {
    $items = sbsPlayerDrafts();
    $live = sbsPlayerDraftPack('step_by_step');
    $keys = array_column($items, 'key');
    $answers = array_column($items, 'answer');

    expect($items)->toHaveCount(50)
        ->and(array_unique($keys))->toHaveCount(50)
        ->and(array_unique($answers))->toHaveCount(50)
        ->and(array_intersect($keys, array_column($live, 'key')))->toBe([])
        ->and(array_intersect($answers, array_column($live, 'answer')))->toBe([]);

    foreach ($items as $item) {
        expect(array_keys($item))->toBe(['key', 'kind', 'name', 'answer', 'extra_aliases', 'difficulty', 'tags', 'facts_as_of', 'entities', 'steps'])
            ->and($item['key'])->toMatch('/^[a-z0-9]+(-[a-z0-9]+)*$/D')
            ->and($item['key'])->not->toMatch('/^(player|club|nation|stadium|competition)-q[1-9][0-9]*$/D')
            ->and($item['kind'])->toBe('player')
            ->and($item['difficulty'])->toBeIn([1, 2, 3], $item['key'])
            ->and($item['facts_as_of'] === null || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $item['facts_as_of']) === 1)->toBeTrue($item['key']);
    }
});

it('names a person of the catalogue or entities.json as the answer', function () {
    $pack = sbsPlayerDraftEntities();
    $snapshot = sbsPlayerDraftReferenced();

    foreach (sbsPlayerDrafts() as $item) {
        $entity = $pack[$item['answer']] ?? $snapshot[$item['answer']] ?? null;

        expect($entity)->not->toBeNull($item['key'])
            ->and($entity['kind'])->toBe('person', $item['key'])
            ->and($item['name'])->toBe($entity['name'], $item['key']);
    }
});

it('tags the answer, and lists every entity the move needs', function () {
    $pack = sbsPlayerDraftEntities();
    $snapshot = sbsPlayerDraftReferenced();

    foreach (sbsPlayerDrafts() as $item) {
        $entities = array_column($item['entities'], null, 'qid');

        expect($item['tags'])->toContain($item['answer'])
            ->and(array_unique($item['tags']))->toHaveCount(count($item['tags']), $item['key'])
            ->and($entities)->toHaveCount(count($item['entities']), $item['key'])
            ->and(array_keys($entities))->toEqualCanonicalizing(
                array_values(array_filter($item['tags'], fn (string $tag) => ! isset($pack[$tag]))),
                $item['key'],
            );

        foreach ($item['entities'] as $entity) {
            expect($snapshot[$entity['qid']] ?? null)->toBe(['kind' => $entity['kind'], 'name' => $entity['name']], "{$item['key']} {$entity['qid']}")
                ->and($entity['aliases'])->toBeArray();
        }
    }
});

it('has 7 distinct steps, each with a catalogue source and a check note', function () {
    $source = '#^https://(www\.wikidata\.org/wiki/Q[1-9][0-9]*|github\.com/(openfootball|martj42)/[^/]+/blob/[0-9a-f]{40}/\S+)$#D';

    foreach (sbsPlayerDrafts() as $item) {
        $texts = array_column($item['steps'], 'text');

        expect($item['steps'])->toHaveCount(7, $item['key'])
            ->and($texts)->toHaveCount(7, $item['key'])
            ->and(array_unique(array_map(TextNormalizer::norm(...), $texts)))->toHaveCount(7, $item['key']);

        foreach ($item['steps'] as $i => $step) {
            $where = "{$item['key']} step ".($i + 1);

            expect(array_keys($step))->toBe(['text', 'sources', 'check'], $where)
                ->and(mb_trim($step['text']))->not->toBe('', $where)
                ->and(mb_trim($step['check']))->not->toBe('', $where)
                ->and($step['sources'])->not->toBeEmpty($where);

            foreach ($step['sources'] as $cited) {
                expect($cited['url'])->toMatch($source, $where)
                    ->and(mb_trim($cited['note']))->not->toBe('', $where);
            }
        }
    }
});

it('opens no two puzzles with the same step, drafts and live ones together', function () {
    $first = array_map(
        fn (array $item) => TextNormalizer::norm($item['steps'][0]['text']),
        [...sbsPlayerDrafts(), ...sbsPlayerDraftPack('step_by_step')],
    );

    expect(sbsPlayerDrafts())->not->toBeEmpty()
        ->and(array_diff_assoc($first, array_unique($first)))->toBe([]);
});

it('names the answer in no clue', function () {
    foreach (sbsPlayerDrafts() as $item) {
        $answer = StepAliases::answerWords(sbsPlayerDraftNames($item));

        foreach (array_column($item['steps'], 'text') as $text) {
            expect(array_values(array_intersect(NameForms::tokens($text), $answer)))->toBe([], "{$item['key']}: $text");
        }
    }
});

it('accepts the family name of every player', function () {
    $matcher = new AnswerMatcher;

    foreach (sbsPlayerDrafts() as $item) {
        // None of the fifty belongs to a nation that writes the family name first.
        $family = StepAliases::familyName($item['name'], false);
        if ($family === null) {
            continue;
        }

        expect($matcher->isName(TextNormalizer::norm($family), array_map(TextNormalizer::norm(...), sbsPlayerDraftNames($item))))
            ->toBeTrue("{$item['key']}: $family");
    }
});

it('passes the pack checks once moved, with the second source added', function () {
    $drafts = sbsPlayerDrafts();
    $dir = sys_get_temp_dir().'/footy-sbs-player-drafts-'.bin2hex(random_bytes(6));
    Illuminate\Support\Facades\File::copyDirectory(database_path('content'), $dir);

    $entities = sbsPlayerDraftEntities();
    $steps = sbsPlayerDraftPack('step_by_step');
    foreach ($drafts as $item) {
        foreach ($item['entities'] as $entity) {
            $entities[$entity['qid']] ??= $entity;
        }
        $steps[] = [
            ...array_intersect_key($item, array_flip(['key', 'answer', 'extra_aliases', 'difficulty', 'tags', 'facts_as_of'])),
            // The tier 1 or tier 2 page the owner reads stands in as the second source.
            'steps' => array_map(fn (array $step) => [
                'text' => $step['text'],
                'sources' => [...$step['sources'], ['url' => 'https://example.org/tier-2']],
            ], $item['steps']),
        ];
    }
    file_put_contents("$dir/entities.json", json_encode(array_values($entities), JSON_THROW_ON_ERROR));
    file_put_contents("$dir/step_by_step.json", json_encode($steps, JSON_THROW_ON_ERROR));

    $errors = ContentPack::load($dir)->errors();
    Illuminate\Support\Facades\File::deleteDirectory($dir);

    expect($drafts)->not->toBeEmpty()
        ->and($errors)->toBe([]);
});
