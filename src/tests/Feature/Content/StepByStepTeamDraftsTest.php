<?php

use App\Content\ContentPack;
use App\Content\Generation\StepAliases;
use App\Support\TextNormalizer;
use Illuminate\Support\Facades\File;

// The hand-written Step by Step drafts of clubs, nations, stadiums and competitions
// (database/content/drafts/step-by-step-teams.json): not live until a reviewer adds a tier 1 or tier 2 source to
// every step and moves them into step_by_step.json. This test goes when the last draft is moved.

/** The drafts per kind of answer. */
const SBS_TEAM_DRAFT_KINDS = ['club' => 22, 'nation' => 15, 'stadium' => 10, 'competition' => 3];

/** @return list<array<string, mixed>> */
function sbsTeamDrafts(): array
{
    $path = config('content.drafts_path').'/step-by-step-teams.json';
    expect(is_file($path))->toBeTrue("$path is missing");
    $items = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    expect($items)->toBeArray()->and(array_is_list($items))->toBeTrue();

    return $items;
}

/** @return list<mixed> a live pack file */
function sbsTeamDraftPack(string $name): array
{
    return json_decode((string) file_get_contents(config('content.path')."/$name.json"), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array<string, array<string, mixed>> the pack's entities by QID */
function sbsTeamDraftPackEntities(): array
{
    return array_column(sbsTeamDraftPack('entities'), null, 'qid');
}

/** @return array<string, array<string, mixed>> the committed snapshot's lines of one kind by QID */
function sbsTeamDraftSnapshot(string $kind): array
{
    static $files = [];

    return $files[$kind] ??= array_column(array_map(
        fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
        file(database_path("catalogue/{$kind}s.jsonl"), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES),
    ), null, 'qid');
}

/** The kind of a QID in the pack or, else, in the snapshot; null when neither holds it. */
function sbsTeamDraftKindOf(string $qid): ?string
{
    $pack = sbsTeamDraftPackEntities();

    if (isset($pack[$qid])) {
        return $pack[$qid]['kind'];
    }

    foreach (array_keys(SBS_TEAM_DRAFT_KINDS) as $kind) {
        if (isset(sbsTeamDraftSnapshot($kind)[$qid])) {
            return $kind;
        }
    }

    return null;
}

it('holds 50 drafts: 22 clubs, 15 nations, 10 stadiums and 3 competitions', function () {
    $drafts = sbsTeamDrafts();

    expect(array_count_values(array_column($drafts, 'kind')))->toEqualCanonicalizing(SBS_TEAM_DRAFT_KINDS)
        ->and($drafts)->toHaveCount(50);
});

it('gives every draft a key and an answer of its own, none of the live puzzles', function () {
    $drafts = sbsTeamDrafts();
    $live = sbsTeamDraftPack('step_by_step');

    $keys = array_column($drafts, 'key');
    $answers = array_column($drafts, 'answer');
    expect($keys)->toHaveCount(50)->and(array_unique($keys))->toHaveCount(50)
        ->and($answers)->toHaveCount(50)->and(array_unique($answers))->toHaveCount(50)
        ->and(array_intersect($keys, array_column($live, 'key')))->toBeEmpty()
        ->and(array_intersect($answers, array_column($live, 'answer')))->toBeEmpty();

    foreach ($keys as $key) {
        expect($key)->toMatch('/^[a-z0-9]+(-[a-z0-9]+)*$/')
            ->not->toMatch('/^(player|club|nation|stadium|competition)-q[1-9][0-9]*$/');
    }
});

it('names every answer as the pack or the snapshot does, in its kind', function () {
    $pack = sbsTeamDraftPackEntities();

    foreach (sbsTeamDrafts() as $draft) {
        $known = $pack[$draft['answer']] ?? sbsTeamDraftSnapshot($draft['kind'])[$draft['answer']] ?? null;

        expect($known)->not->toBeNull("{$draft['key']}: {$draft['answer']} is not a known {$draft['kind']}")
            ->and(sbsTeamDraftKindOf($draft['answer']))->toBe($draft['kind'], $draft['key'])
            ->and($draft['name'])->toBe($known['name'], $draft['key']);
    }
});

it('gives every draft a difficulty, a facts date and extra aliases', function () {
    foreach (sbsTeamDrafts() as $draft) {
        expect(array_keys($draft))->toBe(
            ['key', 'kind', 'answer', 'name', 'extra_aliases', 'difficulty', 'tags', 'facts_as_of', 'steps', 'entities'],
            $draft['key'],
        )
            ->and($draft['difficulty'])->toBeIn([1, 2, 3], $draft['key'])
            ->and($draft['facts_as_of'])->toMatch('/^\d{4}-\d{2}-\d{2}$/')
            ->and(array_is_list($draft['extra_aliases']))->toBeTrue();

        $norms = array_map(TextNormalizer::norm(...), [$draft['name'], ...$draft['extra_aliases']]);
        expect(array_unique($norms))->toHaveCount(count($norms), "{$draft['key']} repeats an accepted name");
    }
});

it('gives every draft 7 steps, each with a text, https sources with a note and a check', function () {
    foreach (sbsTeamDrafts() as $draft) {
        expect($draft['steps'])->toHaveCount(7, $draft['key']);

        foreach ($draft['steps'] as $i => $step) {
            $where = "{$draft['key']} step ".($i + 1);
            expect(array_keys($step))->toBe(['text', 'sources', 'check'], $where)
                ->and(mb_trim($step['text']))->not->toBe('', $where)
                ->and(mb_trim($step['check']))->not->toBe('', $where)
                ->and($step['sources'])->not->toBeEmpty($where);

            foreach ($step['sources'] as $source) {
                expect($source['url'])->toStartWith('https://')
                    ->and(mb_trim($source['note']))->not->toBe('', $where);
            }

            // Only the catalogue's sources: no page nobody has read.
            foreach ($step['sources'] as $source) {
                expect($source['url'])->toMatch('#^https://(www\.wikidata\.org/wiki/Q[1-9][0-9]*|github\.com/(openfootball|martj42)/[a-z._-]+/blob/[0-9a-f]{40}/.+)$#');
            }
        }

        $norms = array_map(fn (array $step): string => TextNormalizer::norm($step['text']), $draft['steps']);
        expect(array_unique($norms))->toHaveCount(7, "{$draft['key']} repeats a step");
    }

    $first = array_map(
        fn (array $item): string => TextNormalizer::norm($item['steps'][0]['text']),
        [...sbsTeamDrafts(), ...sbsTeamDraftPack('step_by_step')],
    );
    expect(array_unique($first))->toHaveCount(count($first), 'two puzzles open with the same step');
});

it('never names the answer in a clue', function () {
    $pack = sbsTeamDraftPackEntities();

    foreach (sbsTeamDrafts() as $draft) {
        $words = StepAliases::answerWords([
            $draft['name'],
            ...$draft['extra_aliases'],
            ...array_column($pack[$draft['answer']]['aliases'] ?? [], 'alias'),
        ]);

        foreach ($draft['steps'] as $i => $step) {
            $found = array_intersect(explode(' ', TextNormalizer::norm($step['text'])), $words);
            expect($found)->toBeEmpty("{$draft['key']} step ".($i + 1)." names the answer: {$step['text']}");
        }
    }
});

it('tags the answer and what the clues involve, each once, and lists the entities the pack lacks', function () {
    $pack = sbsTeamDraftPackEntities();
    $defined = [];

    foreach (sbsTeamDrafts() as $draft) {
        $added = array_column($draft['entities'], null, 'qid');

        expect($draft['tags'])->toContain($draft['answer'])
            ->and(array_unique($draft['tags']))->toHaveCount(count($draft['tags']), $draft['key'])
            ->and($added)->toHaveCount(count($draft['entities']), $draft['key'])
            ->and(array_values(array_diff($draft['tags'], array_keys($pack))))->toEqualCanonicalizing(array_keys($added), $draft['key']);

        foreach ($added as $qid => $entity) {
            $kind = sbsTeamDraftKindOf($qid);
            expect($pack)->not->toHaveKey($qid)
                ->and($kind)->not->toBeNull("{$draft['key']}: $qid is not in the snapshot")
                ->and($entity['kind'])->toBe($kind, "{$draft['key']}: $qid");

            $line = sbsTeamDraftSnapshot($kind)[$qid];
            expect($entity)->toBe([
                'qid' => $qid,
                'kind' => $kind,
                ...($kind === 'competition' ? ['type' => $line['type']] : []),
                'name' => $line['name'],
                'aliases' => [],
            ], "{$draft['key']}: $qid")
                ->and($defined[$qid] ?? $entity)->toBe($entity);
            $defined[$qid] = $entity;
        }
    }
});

it('passes the pack checks once moved with a second source per step', function () {
    $drafts = sbsTeamDrafts();
    $entities = sbsTeamDraftPackEntities();
    $puzzles = sbsTeamDraftPack('step_by_step');

    foreach ($drafts as $draft) {
        $entities += array_column($draft['entities'], null, 'qid');
        $puzzles[] = [
            ...array_intersect_key($draft, array_flip(['key', 'answer', 'extra_aliases', 'difficulty', 'tags', 'facts_as_of'])),
            'steps' => array_map(fn (array $step): array => [
                'text' => $step['text'],
                'sources' => [...$step['sources'], ['url' => 'https://example.org/reviewer', 'note' => 'the tier 1 or 2 page']],
            ], $draft['steps']),
        ];
    }

    $dir = sys_get_temp_dir().'/footy-sbs-team-drafts-'.bin2hex(random_bytes(6));
    File::copyDirectory(config('content.path'), $dir);

    try {
        File::put("$dir/entities.json", json_encode(array_values($entities), JSON_THROW_ON_ERROR));
        File::put("$dir/step_by_step.json", json_encode($puzzles, JSON_THROW_ON_ERROR));

        expect(ContentPack::load($dir)->errors())->toBe([]);
    } finally {
        File::deleteDirectory($dir);
    }
});
