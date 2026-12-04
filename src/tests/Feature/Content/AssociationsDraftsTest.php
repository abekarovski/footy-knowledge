<?php

use App\Catalogue\JsonLines;
use App\Content\ContentPack;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;
use Illuminate\Support\Facades\File;

// The hand-written Associations drafts (database/content/drafts/associations-<theme>.json): items in the
// associations.json format plus `new_entities` (the entities.json entries the item needs), each column with one
// derived source, the Wikidata revision of its answer. content:sync never reads drafts/; these cases check that an
// item can move into the live pack once a person has added its tier 1 or tier 2 sources. A theme without a file is
// skipped.

/** Key prefix of the items of each theme. */
const ASSOCIATIONS_DRAFT_PREFIXES = [
    'clubs' => 'clubs-',
    'national-teams' => 'nt-',
    'leagues' => 'leagues-',
    'careers' => 'careers-',
];

/** Items over all draft files: with the 2 live puzzles, the 100 hand-written ones. */
const ASSOCIATIONS_DRAFT_MINIMUM = 98;

/** Longest clue of a drafted column, in characters. */
const ASSOCIATIONS_DRAFT_CLUE_MAX = 24;

/** Snapshot file of each entity kind a draft may name. */
const ASSOCIATIONS_DRAFT_SNAPSHOT_FILES = [
    'person' => 'people',
    'club' => 'clubs',
    'nation' => 'nations',
    'stadium' => 'stadiums',
    'competition' => 'competitions',
];

/** The git-ignored research input the drafts were written from; only on the machine that wrote them. */
const ASSOCIATIONS_DRAFT_RESEARCH = 'app/research/people-60.json';

/**
 * The themes, plus the theme of any other drafts/associations-*.json (which then fails on its name). The path is
 * built from __DIR__: datasets are read before the app boots.
 *
 * @return array<string, array{string}>
 */
function associationsDraftThemes(): array
{
    $themes = array_keys(ASSOCIATIONS_DRAFT_PREFIXES);
    foreach (glob(dirname(__DIR__, 3).'/database/content/drafts/associations-*.json') ?: [] as $path) {
        $themes[] = mb_substr(basename($path, '.json'), mb_strlen('associations-'));
    }
    $themes = array_values(array_unique($themes));

    return array_combine($themes, array_map(fn (string $theme) => [$theme], $themes));
}

function associationsDraftPath(string $theme): string
{
    return database_path("content/drafts/associations-$theme.json");
}

/**
 * @return list<mixed>
 */
function associationsDraftJson(string $path): array
{
    $data = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
    expect(is_array($data) && array_is_list($data))->toBeTrue(basename($path).' must be one top-level array');

    return $data;
}

/**
 * The items of a theme's draft file; the case is skipped while there is none.
 *
 * @return list<array<string, mixed>>
 */
function associationsDraftItems(string $theme): array
{
    if (! is_file(associationsDraftPath($theme))) {
        test()->markTestSkipped("drafts/associations-$theme.json does not exist");
    }

    return associationsDraftJson(associationsDraftPath($theme));
}

/**
 * The columns of an item that are objects; ContentPack reports every other shape.
 *
 * @param  array<string, mixed>  $item
 * @return list<array<string, mixed>>
 */
function associationsDraftColumns(array $item): array
{
    return array_values(array_filter((array) ($item['columns'] ?? []), is_array(...)));
}

/**
 * The QIDs an item names: its column answers, its tags and its context.
 *
 * @param  array<string, mixed>  $item
 * @return list<string>
 */
function associationsDraftQids(array $item): array
{
    $qids = [
        ...array_column(associationsDraftColumns($item), 'answer'),
        ...array_values((array) ($item['tags'] ?? [])),
        $item['context'] ?? null,
    ];

    return array_values(array_unique(array_filter($qids, is_string(...))));
}

/**
 * The new_entities entries of an item by QID.
 *
 * @param  array<string, mixed>  $item
 * @return array<string, array<string, mixed>>
 */
function associationsDraftNewEntities(array $item): array
{
    $entities = [];
    foreach ((array) ($item['new_entities'] ?? []) as $entity) {
        if (is_array($entity) && is_string($entity['qid'] ?? null)) {
            ksort($entity);
            $entities[$entity['qid']] = $entity;
        }
    }

    return $entities;
}

/**
 * The kinds of the live pack's entities by QID.
 *
 * @return array<string, string>
 */
function associationsDraftPackKinds(): array
{
    return array_column(associationsDraftJson(database_path('content/entities.json')), 'kind', 'qid');
}

/**
 * The QIDs the committed catalogue snapshot holds as one kind, read once per run.
 *
 * @return array<string, true>
 */
function associationsDraftSnapshot(string $kind): array
{
    static $qids = [];
    if (! isset($qids[$kind])) {
        $qids[$kind] = [];
        foreach (JsonLines::read(database_path('catalogue/'.ASSOCIATIONS_DRAFT_SNAPSHOT_FILES[$kind].'.jsonl')) as $line) {
            $qids[$kind][$line['qid']] = true;
        }
    }

    return $qids[$kind];
}

/**
 * The errors of a copy of the live pack with the items moved in: each into associations.json without its
 * new_entities (ContentPack ignores unknown keys, so the move has to drop it), those entities into entities.json.
 *
 * @param  list<array<string, mixed>>  $items
 * @return list<string>
 */
function associationsDraftPackErrors(array $items): array
{
    $dir = sys_get_temp_dir().'/footy-associations-drafts-'.bin2hex(random_bytes(6));
    try {
        File::copyDirectory(database_path('content'), $dir);
        $puzzles = associationsDraftJson("$dir/associations.json");
        $new = [];
        foreach ($items as $item) {
            foreach ((array) ($item['new_entities'] ?? []) as $entity) {
                if (is_array($entity)) {
                    ksort($entity);
                }
                // The same entry in two items is one entity; two different entries of a QID stay a duplicate qid.
                $new[json_encode($entity, JSON_THROW_ON_ERROR)] = $entity;
            }
            unset($item['new_entities']);
            $puzzles[] = $item;
        }
        $entities = [...associationsDraftJson("$dir/entities.json"), ...array_values($new)];
        File::put("$dir/associations.json", json_encode($puzzles, JSON_THROW_ON_ERROR));
        File::put("$dir/entities.json", json_encode($entities, JSON_THROW_ON_ERROR));

        return ContentPack::load($dir)->errors();
    } finally {
        File::deleteDirectory($dir);
    }
}

it('moves into the live pack with only the second source of each column missing', function (string $theme) {
    $errors = associationsDraftPackErrors(associationsDraftItems($theme));

    expect(array_values(preg_grep('/needs at least 2 sources, has 1$/', $errors, PREG_GREP_INVERT) ?: []))->toBe([]);
})->with(fn () => associationsDraftThemes());

it('keeps the key prefix, the clue length, one revision source per column and exactly the new entities it needs', function (string $theme) {
    $items = associationsDraftItems($theme);
    $prefix = ASSOCIATIONS_DRAFT_PREFIXES[$theme] ?? null;
    expect($prefix)->not->toBeNull("associations-$theme.json is not one of the draft themes");
    $pack = associationsDraftPackKinds();

    $problems = [];
    foreach ($items as $i => $item) {
        $key = is_string($item['key'] ?? null) ? $item['key'] : 'item '.($i + 1);
        if (! str_starts_with($key, $prefix)) {
            $problems[] = "$key: the key does not start with $prefix";
        }

        foreach (associationsDraftColumns($item) as $c => $column) {
            $where = "$key column ".($c + 1);
            foreach (array_filter((array) ($column['clues'] ?? []), is_string(...)) as $clue) {
                if (mb_strlen($clue) > ASSOCIATIONS_DRAFT_CLUE_MAX) {
                    $problems[] = "$where: the clue \"$clue\" is longer than ".ASSOCIATIONS_DRAFT_CLUE_MAX.' characters';
                }
            }

            $sources = (array) ($column['sources'] ?? []);
            if (count($sources) !== 1) {
                $problems[] = "$where: has ".count($sources).' sources, a draft column carries exactly 1';
            }
            $answer = is_string($column['answer'] ?? null) ? $column['answer'] : '';
            foreach ($sources as $source) {
                $url = is_array($source) && is_string($source['url'] ?? null) ? $source['url'] : '';
                if (preg_match('/^https:\/\/www\.wikidata\.org\/w\/index\.php\?title='.preg_quote($answer, '/').'&oldid=[1-9]\d*$/', $url) !== 1) {
                    $problems[] = "$where: the source \"$url\" is not a Wikidata revision of the answer $answer";
                }
            }
        }

        $needed = array_values(array_filter(associationsDraftQids($item), fn (string $qid) => ! isset($pack[$qid])));
        $new = associationsDraftNewEntities($item);
        foreach (array_diff($needed, array_keys($new)) as $qid) {
            $problems[] = "$key: $qid is not in entities.json and not in new_entities";
        }
        foreach (array_diff(array_keys($new), $needed) as $qid) {
            $problems[] = "$key: new_entities lists $qid, which the item does not need (unused, or already in entities.json)";
        }
        if (count($new) !== count((array) ($item['new_entities'] ?? []))) {
            $problems[] = "$key: new_entities has an entry without a qid or a qid twice";
        }
        foreach ($new as $qid => $entity) {
            if (array_keys($entity) !== ['aliases', 'kind', 'name', 'qid'] || $entity['aliases'] !== []) {
                $problems[] = "$key: the new entity $qid must be {qid, kind, name, aliases: []}";
            }
        }
    }

    expect($problems)->toBe([]);
})->with(fn () => associationsDraftThemes());

it('answers with people and names only QIDs the committed snapshot holds under the same kind', function (string $theme) {
    $items = associationsDraftItems($theme);
    $pack = associationsDraftPackKinds();

    $problems = [];
    foreach ($items as $i => $item) {
        $key = is_string($item['key'] ?? null) ? $item['key'] : 'item '.($i + 1);
        $new = associationsDraftNewEntities($item);
        $kinds = $pack + array_map(fn (array $entity) => $entity['kind'] ?? null, $new);

        foreach (array_column(associationsDraftColumns($item), 'answer') as $qid) {
            if (is_string($qid) && ($kinds[$qid] ?? null) !== 'person') {
                $problems[] = "$key: the answer $qid is not a person";
            }
        }
        foreach (array_unique([...associationsDraftQids($item), ...array_keys($new)]) as $qid) {
            $kind = $kinds[$qid] ?? null;
            if (! is_string($kind) || ! isset(ASSOCIATIONS_DRAFT_SNAPSHOT_FILES[$kind])) {
                $problems[] = "$key: $qid has no kind a draft may name (".implode(', ', array_keys(ASSOCIATIONS_DRAFT_SNAPSHOT_FILES)).')';

                continue;
            }
            // competitions.jsonl lists only the fixed competitions; one the pack already holds needs no line there.
            if ($kind === 'competition' && isset($pack[$qid])) {
                continue;
            }
            if (! isset(associationsDraftSnapshot($kind)[$qid])) {
                $problems[] = "$key: $qid is not a $kind in the committed catalogue snapshot";
            }
        }
    }

    expect($problems)->toBe([]);
})->with(fn () => associationsDraftThemes());

it('takes a guess of at most four words for every column', function (string $theme) {
    $items = associationsDraftItems($theme);
    $pack = array_column(associationsDraftJson(database_path('content/entities.json')), null, 'qid');
    $matcher = new AnswerMatcher;

    $problems = [];
    foreach ($items as $item) {
        $entities = $pack + associationsDraftNewEntities($item);
        foreach (associationsDraftColumns($item) as $c => $column) {
            // What AssociationsRound matches once the item is live: the entity's name and aliases and the column's own.
            $entity = $entities[$column['answer']] ?? null;
            $forms = array_map(TextNormalizer::norm(...), [
                (string) ($entity['name'] ?? ''), ...array_column($entity['aliases'] ?? [], 'alias'), ...$column['extra_aliases'],
            ]);
            $forms = array_values(array_filter($forms, fn (string $form) => $form !== ''));
            if (array_filter($forms, fn (string $form) => $matcher->isName($form, $forms)) === []) {
                $problems[] = "{$item['key']} column ".($c + 1).": {$column['answer']}";
            }
        }
    }

    expect($problems)->toBe([]);
})->with(fn () => associationsDraftThemes());

it('shares no key and no first clue with another puzzle, and no differing new entity with another file', function (string $theme) {
    $items = associationsDraftItems($theme);
    $others = ['associations.json' => associationsDraftJson(database_path('content/associations.json'))];
    foreach (File::glob(database_path('content/drafts/associations-*.json')) as $path) {
        if ($path !== associationsDraftPath($theme)) {
            $others['drafts/'.basename($path)] = associationsDraftJson($path);
        }
    }
    $a1 = fn (array $item): ?string => is_string($clue = associationsDraftColumns($item)[0]['clues'][0] ?? null)
        ? TextNormalizer::norm($clue)
        : null;

    $keys = [];
    $clues = [];
    $entities = [];
    foreach ($others as $file => $puzzles) {
        foreach ($puzzles as $puzzle) {
            $where = "$file \"".($puzzle['key'] ?? '?').'"';
            $keys[$puzzle['key'] ?? ''] = $where;
            if (($clue = $a1($puzzle)) !== null) {
                $clues[$clue] = $where;
            }
            foreach (associationsDraftNewEntities($puzzle) as $qid => $entity) {
                $entities[$qid] = [$entity, $where];
            }
        }
    }

    $problems = [];
    foreach ($items as $i => $item) {
        $key = is_string($item['key'] ?? null) ? $item['key'] : 'item '.($i + 1);
        $where = "drafts/associations-$theme.json \"$key\"";
        if (isset($keys[$key])) {
            $problems[] = "$key: the key is also {$keys[$key]}";
        }
        $keys[$key] = $where;
        if (($clue = $a1($item)) !== null) {
            if (isset($clues[$clue])) {
                $problems[] = "$key: clue A1 \"$clue\" is also clue A1 of {$clues[$clue]}";
            }
            $clues[$clue] = $where;
        }
        foreach (associationsDraftNewEntities($item) as $qid => $entity) {
            if (isset($entities[$qid]) && $entities[$qid][0] !== $entity) {
                $problems[] = "$key: the new entity $qid differs from the one of {$entities[$qid][1]}";
            }
            $entities[$qid] ??= [$entity, $where];
        }
    }

    expect($problems)->toBe([]);
})->with(fn () => associationsDraftThemes());

it('takes every answer and its source from the research file', function (string $theme) {
    $items = associationsDraftItems($theme);
    if (! is_file(storage_path(ASSOCIATIONS_DRAFT_RESEARCH))) {
        test()->markTestSkipped('storage/'.ASSOCIATIONS_DRAFT_RESEARCH.' is git-ignored and not on this machine');
    }
    $research = array_column(associationsDraftJson(storage_path(ASSOCIATIONS_DRAFT_RESEARCH)), 'sources', 'qid');

    $problems = [];
    foreach ($items as $i => $item) {
        $key = is_string($item['key'] ?? null) ? $item['key'] : 'item '.($i + 1);
        foreach (associationsDraftColumns($item) as $c => $column) {
            $where = "$key column ".($c + 1);
            $answer = is_string($column['answer'] ?? null) ? $column['answer'] : '';
            if (! isset($research[$answer])) {
                $problems[] = "$where: the answer $answer is not in the research file";
            } elseif (($column['sources'] ?? null) != $research[$answer]) {
                $problems[] = "$where: the source is not the one of $answer in the research file";
            }
        }
    }

    expect($problems)->toBe([]);
})->with(fn () => associationsDraftThemes());

it('holds at least '.ASSOCIATIONS_DRAFT_MINIMUM.' items over all draft files', function () {
    $items = 0;
    foreach (File::glob(database_path('content/drafts/associations-*.json')) as $path) {
        $items += count(associationsDraftJson($path));
    }

    expect($items)->toBeGreaterThanOrEqual(ASSOCIATIONS_DRAFT_MINIMUM);
});
