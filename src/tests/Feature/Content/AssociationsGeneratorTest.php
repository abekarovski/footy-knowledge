<?php

use App\Content\Generation\Associations\AnswerForms;
use App\Content\Generation\Associations\AssociationsGenerator;
use App\Content\Generation\Associations\WordFilter;
use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Models\ClubStadium;
use App\Models\Entity;
use App\Models\Honour;
use App\Models\Spell;
use App\Models\Squad;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Fixtures\CatalogueFixture;

/*
 * content:generate-associations on the fixture catalogue tests/Fixtures/catalogue/snapshot/associations: the `valid`
 * snapshot plus a nation "Kingdom of the Verdant" with its national team, four stadiums in Porthaven, the clubs Almond FC
 * (Q9800021), CF Birch (Q9800022), Cedar Calcio and Dogwood Club (all founded 1871), five clubs "... Rovers", four
 * forwards born 1990 (Aron Quist, Bela Rudd, Ciro Sand, Dario Tull: each with one Rovers club of his own), a fifth less
 * known one (Joss Wren), a twin (Egon Vale) who shares everything with them but a Rovers club, and the World Cups
 * 2010 (Verdant won), 2014 and 2018 with Verdant's squads.
 */

const GENERATED_KINDS = [
    'club', 'nation-players', 'nation-clubs', 'nation-stadiums', 'winners', 'squad', 'born', 'two-clubs', 'founded', 'shirt',
];

beforeEach(function () {
    config([
        'content.associations.caps' => array_fill_keys(GENERATED_KINDS, 5),
        'content.associations.per_anchor' => array_fill_keys(GENERATED_KINDS, 1),
    ]);
    $this->snapshot = CatalogueFixture::make([], [], 'associations');
    $this->dir = sys_get_temp_dir().'/footy-generated-'.Str::random(10);
    File::ensureDirectoryExists($this->dir);
    $this->out = "{$this->dir}/associations-generated.json";
});

afterEach(function () {
    CatalogueFixture::cleanup();
    File::deleteDirectory($this->dir);
});

function syncCatalogueSnapshot(string $snapshot): void
{
    expect(Artisan::call('catalogue:sync', ['--path' => $snapshot]))->toBe(0, Artisan::output());
}

/** @return list<array<string, mixed>> the written items */
function generateAssociations(string $snapshot, string $out): array
{
    expect(Artisan::call('content:generate-associations', ['--snapshot' => $snapshot, '--out' => $out]))->toBe(0, Artisan::output());

    return json_decode(File::get($out), true, flags: JSON_THROW_ON_ERROR);
}

/** The kind of a generated key. */
function kindOfKey(string $key): string
{
    foreach (GENERATED_KINDS as $kind) {
        if (str_starts_with($key, "{$kind}-")) {
            return $kind;
        }
    }
    throw new RuntimeException("No kind for {$key}");
}

/** The anchor part of a generated key: without the kind and the four answers. */
function anchorOfKey(string $key): string
{
    $rest = mb_substr($key, mb_strlen(kindOfKey($key)) + 1);

    return (string) preg_replace('/(-q\d+){4}$/', '', $rest);
}

/**
 * @param  list<array<string, mixed>>  $items
 * @return list<array<string, mixed>> the items whose key starts with $prefix
 */
function itemsLike(array $items, string $prefix): array
{
    return array_values(array_filter($items, fn (array $item) => str_starts_with($item['key'], $prefix)));
}

/**
 * @param  list<array<string, mixed>>  $items
 * @return array<string, mixed> the one item whose key starts with $prefix
 */
function itemLike(array $items, string $prefix): array
{
    $found = itemsLike($items, $prefix);
    expect($found)->toHaveCount(1, "one item {$prefix}");

    return $found[0];
}

function qidEntity(string $qid): Entity
{
    return Entity::query()->where('wikidata_qid', $qid)->firstOrFail();
}

/** The sitelink count of a QID in the fixture snapshot's sitelinks.jsonl (0 when the file lacks it). */
function sitelinksOf(string $qid): int
{
    static $counts = null;
    $counts ??= array_column(CatalogueFixture::lines('sitelinks', 'associations'), 'sitelinks', 'qid');

    return $counts[$qid] ?? 0;
}

/** @return list<string> the four answers, by QID number (clue A1 decides which column is shown first) */
function answersOf(array $item): array
{
    $answers = array_column($item['columns'], 'answer');
    usort($answers, fn (string $a, string $b) => (int) mb_substr($a, 1) <=> (int) mb_substr($b, 1));

    return $answers;
}

/** @return list<string> every clue of an item */
function cluesOf(array $item): array
{
    return array_merge(...array_column($item['columns'], 'clues'));
}

/** @return list<string> what AssociationsRound takes for a column */
function acceptedFor(array $column): array
{
    $aliases = qidEntity($column['answer'])->aliases()->pluck('alias_norm')->all();

    return array_values(array_unique([...$aliases, ...array_map(TextNormalizer::norm(...), $column['extra_aliases'])]));
}

function columnTakes(array $column, string $guess): bool
{
    return app(AnswerMatcher::class)->isName(TextNormalizer::norm($guess), acceptedFor($column));
}

/** The test AssociationsRound::guess() makes for the final. */
function finalTakes(array $final, string $guess): bool
{
    $guess = TextNormalizer::norm($guess);

    return app(AnswerMatcher::class)->hasKeys($guess, $final['keyword_groups'])
        || in_array($guess, array_map(TextNormalizer::norm(...), [$final['text'], ...$final['accept']]), true);
}

/** @return list<string> every name a nation goes by in the fixture */
function nationTexts(?int $nationEntityId): array
{
    if ($nationEntityId === null) {
        return [];
    }
    $name = Entity::query()->findOrFail($nationEntityId)->name;

    return [$name, str_replace('Kingdom of the ', '', $name)];
}

function shownName(Entity $entity): string
{
    return AnswerForms::display($entity->name, $entity->aliases()->pluck('alias')->all());
}

/** @return list<string> every text a clue about this entity could be, read from the database */
function clueableTexts(Entity $entity): array
{
    $players = fn () => Spell::query()->where('team_id', $entity->id)->where('confirmation', '!=', Confirmation::Conflicting)
        ->get()->map(fn (Spell $spell) => Entity::query()->findOrFail($spell->person_id)->name)->all();

    switch ($entity->kind) {
        case EntityKind::Person:
            $person = DB::table('people')->where('entity_id', $entity->id)->first();
            $clubs = Spell::query()->where('person_id', $entity->id)->where('team_kind', 'club')->get()
                ->map(fn (Spell $spell) => shownName(Entity::query()->findOrFail($spell->team_id)))->all();

            return [...$clubs, ...nationTexts($person->nation_id), ucfirst((string) $person->position), "Born {$person->born_year}"];
        case EntityKind::Club:
            $club = DB::table('clubs')->where('entity_id', $entity->id)->first();
            $stadiums = ClubStadium::query()->where('club_id', $entity->id)->get()
                ->map(fn (ClubStadium $row) => shownName(Entity::query()->findOrFail($row->stadium_id)))->all();

            return [...nationTexts($club->nation_id), (string) $club->city, "Founded {$club->founded_year}", ...$stadiums, ...$players()];
        case EntityKind::Stadium:
            $stadium = DB::table('stadiums')->where('entity_id', $entity->id)->first();
            $clubs = ClubStadium::query()->where('stadium_id', $entity->id)->get()
                ->map(fn (ClubStadium $row) => shownName(Entity::query()->findOrFail($row->club_id)))->all();

            return [
                (string) $stadium->city, ...nationTexts($stadium->nation_id), 'Capacity '.number_format((int) $stadium->capacity),
                "Opened {$stadium->opened_year}", ...$clubs,
            ];
        default:
            $team = DB::table('national_teams')->where('entity_id', $entity->id)->first();
            $nation = DB::table('nations')->where('entity_id', $team->nation_id)->first();

            return [(string) $nation->confederation, "Code {$nation->fifa_code}", ...$players()];
    }
}

it('writes the same bytes again on an unchanged database and sends no request', function () {
    syncCatalogueSnapshot($this->snapshot);
    generateAssociations($this->snapshot, $this->out);
    $first = File::get($this->out);

    $this->artisan('content:generate-associations', ['--snapshot' => $this->snapshot, '--out' => $this->out])->assertSuccessful();
    expect(File::get($this->out))->toBe($first);

    generateAssociations($this->snapshot, "{$this->dir}/fresh.json");
    expect(File::get("{$this->dir}/fresh.json"))->toBe($first)
        ->and($first)->toEndWith("]\n")
        ->and($first)->toContain("\n  {\n    \"key\": ");
    Http::assertNothingSent();
});

it('writes every link kind, sorted by key, and reports the counts', function () {
    syncCatalogueSnapshot($this->snapshot);
    $items = generateAssociations($this->snapshot, "{$this->dir}/first.json");

    $keys = array_column($items, 'key');
    $sorted = $keys;
    sort($sorted, SORT_STRING);
    expect($keys)->toBe($sorted)->and(array_unique($keys))->toHaveCount(count($keys));
    $counts = array_count_values(array_map(kindOfKey(...), $keys));
    $shipped = (require config_path('content.php'))['associations'];
    expect(AssociationsGenerator::KINDS)->toBe(GENERATED_KINDS)
        ->and(array_keys($shipped['caps']))->toBe(GENERATED_KINDS)
        ->and(array_keys($shipped['per_anchor']))->toBe(GENERATED_KINDS);
    foreach (GENERATED_KINDS as $kind) {
        expect($counts[$kind] ?? 0)->toBeGreaterThan(0, "a {$kind} puzzle")->toBeLessThanOrEqual(5);
    }
    $levels = array_count_values(array_column($items, 'difficulty'));

    expect(Artisan::call('content:generate-associations', ['--snapshot' => $this->snapshot, '--out' => $this->out]))->toBe(0);
    $output = Artisan::output();
    foreach (GENERATED_KINDS as $kind) {
        expect($output)->toContain("{$kind}: {$counts[$kind]} puzzles (0 kept, {$counts[$kind]} new)");
    }
    expect($output)->toContain(sprintf('difficulty 1: %d, 2: %d, 3: %d', $levels[1] ?? 0, $levels[2] ?? 0, $levels[3] ?? 0))
        ->toContain('total: '.count($items));

    expect(Artisan::call('content:generate-associations', ['--snapshot' => $this->snapshot, '--out' => $this->out]))->toBe(0);
    expect(Artisan::output())->toContain("club: {$counts['club']} puzzles ({$counts['club']} kept, 0 new)");
});

it('refuses a database that was not synced from the snapshot', function () {
    $this->artisan('content:generate-associations', ['--snapshot' => $this->snapshot, '--out' => $this->out])
        ->expectsOutput("The database was not synced from the catalogue snapshot in {$this->snapshot}: run catalogue:sync first. Nothing was written.")
        ->assertExitCode(1);

    expect(File::exists($this->out))->toBeFalse();
});

it('writes four distinct answers that satisfy the link, with four short distinct clues each', function () {
    syncCatalogueSnapshot($this->snapshot);
    $items = generateAssociations($this->snapshot, $this->out);

    foreach ($items as $item) {
        $key = $item['key'];
        expect(array_keys($item))->toBe(['key', 'difficulty', 'tags', 'columns', 'final', 'facts_as_of'])
            ->and($item['columns'])->toHaveCount(4)
            ->and(array_unique(answersOf($item)))->toHaveCount(4)
            ->and(array_unique(array_map(TextNormalizer::norm(...), array_column($item['columns'], 'name'))))->toHaveCount(4)
            ->and(mb_strlen($key))->toBeLessThanOrEqual(150)
            ->and($key)->toMatch('/^[a-z0-9]+(-[a-z0-9]+)*$/');

        foreach ($item['columns'] as $column) {
            expect(array_keys($column))->toBe(['answer', 'name', 'clues', 'extra_aliases', 'sources'])
                ->and($column['clues'])->toHaveCount(4)
                ->and(array_unique(array_map(TextNormalizer::norm(...), $column['clues'])))->toHaveCount(4);
            foreach ($column['clues'] as $clue) {
                expect(TextNormalizer::norm($clue))->not->toBe('')->and(mb_strlen($clue))->toBeLessThanOrEqual(24, "{$key}: {$clue}");
            }
        }

        $numbers = array_map(fn (string $qid) => (int) mb_substr($qid, 1), answersOf($item));
        sort($numbers);
        expect($key)->toEndWith('-'.implode('-', array_map(fn (int $n) => "q{$n}", $numbers)));

        // The link, from the database.
        $kind = kindOfKey($key);
        $anchor = anchorOfKey($key);
        $parts = explode('-', $anchor);
        $idOf = fn (string $qid) => qidEntity(mb_strtoupper($qid))->id;
        $links = [];
        foreach (answersOf($item) as $qid) {
            $answer = qidEntity($qid);
            $spellAt = fn (int $team) => Spell::query()->where('person_id', $answer->id)->where('team_id', $team)->where('is_loan', false)->exists();
            $satisfies = match ($kind) {
                'club' => $spellAt($idOf($anchor)),
                'two-clubs' => $spellAt($idOf($parts[0])) && $spellAt($idOf($parts[1])),
                'nation-players' => DB::table('people')->where('entity_id', $answer->id)->where('nation_id', $idOf($anchor))->exists(),
                'nation-clubs' => DB::table('clubs')->where('entity_id', $answer->id)->where('nation_id', $idOf($anchor))->exists(),
                'nation-stadiums' => DB::table('stadiums')->where('entity_id', $answer->id)->where('nation_id', $idOf($anchor))->exists(),
                'winners' => Honour::query()->where('winner_id', $answer->id)
                    ->whereIn('edition_id', DB::table('editions')->where('competition_id', $idOf($anchor))->pluck('entity_id'))->exists(),
                'squad' => Squad::query()->where('person_id', $answer->id)->where('edition_id', $idOf($parts[0]))->where('team_id', $idOf($parts[1]))->exists(),
                'shirt' => Squad::query()->where('person_id', $answer->id)->where('team_id', $idOf($parts[0]))->where('shirt_number', (int) $parts[1])->exists(),
                'born' => DB::table('people')->where('entity_id', $answer->id)->where('born_year', (int) $parts[0])->where('position', $parts[1])->exists(),
                'founded' => DB::table('clubs')->where('entity_id', $answer->id)->where('founded_year', (int) $anchor)->exists(),
            };
            expect($satisfies)->toBeTrue("{$qid} satisfies {$key}");
        }
        $links = match ($kind) {
            'born', 'founded' => [],
            'two-clubs', 'squad' => [mb_strtoupper($parts[0]), mb_strtoupper($parts[1])],
            'shirt' => [mb_strtoupper($parts[0])],
            default => [mb_strtoupper($anchor)],
        };

        $tags = array_values(array_unique([...answersOf($item), ...$links]));
        usort($tags, fn (string $a, string $b) => (int) mb_substr($a, 1) <=> (int) mb_substr($b, 1));
        $lowest = min(array_map(sitelinksOf(...), $tags));
        expect($item['tags'])->toBe($tags, $key)
            ->and($item['difficulty'])->toBe($lowest >= 60 ? 1 : ($lowest >= 40 ? 2 : 3), $key);
    }

    expect(array_values(array_unique(array_column($items, 'difficulty'))))->toContain(1, 2, 3);
});

it('gives no clue a word of its answer or of the final', function () {
    syncCatalogueSnapshot($this->snapshot);

    foreach (generateAssociations($this->snapshot, $this->out) as $item) {
        $final = WordFilter::words($item['final']['text'], ...$item['final']['accept'], ...array_merge(...$item['final']['keyword_groups']));
        foreach ($item['columns'] as $column) {
            $answer = WordFilter::words(
                $column['name'], ...qidEntity($column['answer'])->aliases()->pluck('alias')->all(), ...$column['extra_aliases'],
            );
            foreach ($column['clues'] as $clue) {
                expect(WordFilter::clashes($clue, $answer))->toBeFalse("{$item['key']} {$column['name']}: {$clue}")
                    ->and(WordFilter::clashes($clue, $final))->toBeFalse("{$item['key']} final: {$clue}");
            }
        }
    }
});

it('gives clues that fit no second entity of the answer kind', function () {
    syncCatalogueSnapshot($this->snapshot);
    $items = generateAssociations($this->snapshot, $this->out);

    $texts = [];
    foreach (Entity::query()->whereIn('kind', [EntityKind::Person, EntityKind::Club, EntityKind::Stadium, EntityKind::NationalTeam])->get() as $entity) {
        if (sitelinksOf((string) $entity->wikidata_qid) < 30) {
            continue;
        }
        $texts[$entity->kind->value][$entity->wikidata_qid] = clueableTexts($entity);
    }
    foreach ($items as $item) {
        foreach ($item['columns'] as $column) {
            $kind = qidEntity($column['answer'])->kind->value;
            $fits = array_keys(array_filter($texts[$kind], fn (array $of) => array_diff($column['clues'], $of) === []));
            expect($fits)->toBe([$column['answer']], "{$item['key']}: ".implode(', ', $column['clues']));
        }
    }

    // The twin (Q9800105) shares both clubs, the nation, the position and the birth year with the four: the club of
    // his own is what tells each of them apart.
    $club = itemLike($items, 'club-q9800021-');
    expect(answersOf($club))->toContain('Q9800101')->not->toContain('Q9800105');
    $quist = collect($club['columns'])->firstWhere('answer', 'Q9800101');
    expect($quist['clues'])->toContain('Elm Rovers', 'CF Birch', 'Verdant')->not->toContain('Kingdom of the Verdant');
});

it('takes the short forms a player expects in a column and no over-broad ones', function () {
    syncCatalogueSnapshot($this->snapshot);
    $items = generateAssociations($this->snapshot, $this->out);

    $club = itemLike($items, 'club-q9800021-');
    $quist = collect($club['columns'])->firstWhere('answer', 'Q9800101');
    expect($quist['name'])->toBe('Aron Quist')
        ->and($quist['extra_aliases'])->toBe(['Quist'])
        ->and(columnTakes($quist, 'Quist'))->toBeTrue()
        ->and(columnTakes($quist, 'Aron Quist'))->toBeTrue()
        ->and(columnTakes($quist, 'Aron'))->toBeFalse();

    $almond = collect(itemLike($items, 'founded-1871-')['columns'])->firstWhere('answer', 'Q9800021');
    expect($almond['name'])->toBe('Almond FC')
        ->and($almond['extra_aliases'])->toBe(['Almond'])
        ->and(columnTakes($almond, 'Almond'))->toBeTrue();

    $verdant = collect(itemLike($items, 'winners-q19317-')['columns'])->firstWhere('answer', 'Q9800041');
    expect($verdant['name'])->toBe('Verdant')
        ->and($verdant['extra_aliases'])->toBe(['Kingdom of the Verdant', 'Verdant'])
        ->and(columnTakes($verdant, 'Verdant'))->toBeTrue();

    $seen = [];
    foreach ($items as $item) {
        foreach ($item['columns'] as $column) {
            $entity = qidEntity($column['answer']);
            $seen[$entity->kind->value] = true;
            expect(columnTakes($column, $column['name']))->toBeTrue($column['name']);
            if ($entity->kind === EntityKind::Person) {
                $family = AnswerForms::familyName($column['name']);
                if ($family !== null && in_array($family, $column['extra_aliases'], true)) {
                    expect(columnTakes($column, $family))->toBeTrue($family)
                        ->and(columnTakes($column, explode(' ', $column['name'])[0]))->toBeFalse("first name of {$column['name']}");
                }
            }
            if ($entity->kind === EntityKind::Club || $entity->kind === EntityKind::Stadium) {
                foreach (['FC', 'Club', 'Stadium', 'Stadion', 'Estadio', 'Stade', 'Arena', 'Park'] as $generic) {
                    expect(columnTakes($column, $generic))->toBeFalse("{$column['name']} takes {$generic}");
                }
            }
        }
    }
    expect(array_keys($seen))->toContain('person', 'club', 'stadium', 'national_team');
});

it('answers only with a person that a guess of at most four words can name', function (string $twin, bool $answers) {
    // Quist's name has five words. His family name is a short form only while the twin does not have it too.
    $snapshot = CatalogueFixture::make(['people' => fn (array $lines) => array_map(fn (array $line) => match ($line['qid']) {
        'Q9800101' => [...$line, 'name' => 'Aron Bo Cai Dan Quist'],
        'Q9800105' => [...$line, 'name' => $twin],
        default => $line,
    }, $lines)], [], 'associations');
    syncCatalogueSnapshot($snapshot);
    $items = generateAssociations($snapshot, $this->out);

    expect(in_array('Q9800101', array_merge([], ...array_map(answersOf(...), $items)), true))->toBe($answers)
        ->and(itemsLike($items, 'club-q9800021-'))->toHaveCount(1);
    foreach ($items as $item) {
        foreach ($item['columns'] as $column) {
            $solving = array_filter(acceptedFor($column), fn (string $form) => columnTakes($column, $form));
            expect($solving)->not->toBe([], "{$item['key']}: {$column['name']}");
        }
    }
})->with([
    'no short form is left' => ['Egon Quist', false],
    'the family name is one' => ['Egon Vale', true],
]);

it('neither answers with nor links to a club that no guess of at most four words can name', function () {
    $snapshot = CatalogueFixture::make(['clubs' => fn (array $lines) => array_map(
        fn (array $line) => $line['qid'] === 'Q9800021' ? [...$line, 'name' => 'The Old Almond Valley Sporting Union'] : $line, $lines,
    )], [], 'associations');
    syncCatalogueSnapshot($snapshot);
    $items = generateAssociations($snapshot, $this->out);

    expect($items)->not->toBe([])
        ->and(itemsLike($items, 'club-q9800021-'))->toBe([])
        ->and(itemsLike($items, 'two-clubs-q9800021-'))->toBe([])
        ->and(array_merge([], ...array_map(answersOf(...), $items)))->not->toContain('Q9800021')
        ->and(array_merge([], ...array_column($items, 'tags')))->not->toContain('Q9800021');
});

it('accepts the short final answer of every link kind and refuses a wrong one', function (string $prefix, array $right, array $wrong) {
    syncCatalogueSnapshot($this->snapshot);
    $final = itemLike(generateAssociations($this->snapshot, $this->out), $prefix)['final'];

    foreach ($right as $guess) {
        expect(finalTakes($final, $guess))->toBeTrue("{$final['text']} takes {$guess}");
    }
    foreach ($wrong as $guess) {
        expect(finalTakes($final, $guess))->toBeFalse("{$final['text']} refuses {$guess}");
    }
})->with([
    'club' => ['club-q9800021-', ['Almond', 'Almond FC'], ['CF Birch', 'Birch', 'FC']],
    'nation-players' => ['nation-players-q9800001-', ['Verdant', 'Kingdom of the Verdant'], ['France']],
    'nation-clubs' => ['nation-clubs-q9800001-', ['Verdant'], ['England']],
    'nation-stadiums' => ['nation-stadiums-q9800001-', ['Verdant'], ['Spain']],
    'winners' => ['winners-q19317-', ['World Cup', 'FIFA World Cup'], ['Champions League']],
    'squad' => ['squad-q9800201-q9800041-', ['Verdant World Cup', 'Verdant 2010'], ['Verdant', 'Germany 2010', 'Verdant 2018']],
    'born' => ['born-1990-forward-', ['1990', 'born in 1990', 'Forwards born in 1990'], ['1991']],
    'two-clubs' => ['two-clubs-q9800021-q9800022-', ['Almond and Birch', 'Almond FC and CF Birch'], ['Almond', 'Birch', 'Birch and Cedar']],
    'founded' => ['founded-1871-', ['1871', 'Founded in 1871'], ['1899']],
    'shirt' => ['shirt-q9800041-10-', ['10', 'number 10'], ['9', 'number 9']],
]);

it('takes a short club name that is part of another club name only on its own', function () {
    // "Almond" is also the end of "Port Almond": the final takes it as the whole guess, not inside the other name.
    $snapshot = CatalogueFixture::make(['clubs' => fn (array $lines) => array_map(
        fn (array $line) => $line['qid'] === 'Q9800024' ? [...$line, 'name' => 'Port Almond'] : $line, $lines,
    )], [], 'associations');
    syncCatalogueSnapshot($snapshot);
    $final = itemLike(generateAssociations($snapshot, $this->out), 'club-q9800021-')['final'];

    expect(finalTakes($final, 'Almond'))->toBeTrue()
        ->and(finalTakes($final, 'Almond FC'))->toBeTrue()
        ->and(finalTakes($final, 'Port Almond'))->toBeFalse();
});

it('keeps a short club name that is also a person\'s alias', function () {
    // On the real catalogue a player has "Juventus" as an alias: the club's short answer must stay.
    syncCatalogueSnapshot($this->snapshot);
    DB::table('entity_aliases')->insert(['entity_id' => qidEntity('Q9800101')->id, 'alias' => 'Almond', 'alias_norm' => 'almond', 'type' => 'nickname']);
    $items = generateAssociations($this->snapshot, $this->out);

    expect(finalTakes(itemLike($items, 'club-q9800021-')['final'], 'Almond'))->toBeTrue();

    $column = collect(itemLike($items, 'founded-1871-')['columns'])->firstWhere('answer', 'Q9800021');
    expect($column['extra_aliases'])->toContain('Almond');
});

it('builds on single and confirmed facts and never on a conflicting one', function () {
    syncCatalogueSnapshot($this->snapshot);
    $before = generateAssociations($this->snapshot, $this->out);
    expect(array_merge(...array_map(cluesOf(...), $before)))->toContain('Elm Rovers', 'Fir Rovers', 'Gum Rovers', 'Alba Stadium')
        ->and(answersOf(itemLike($before, 'club-q9800021-')))->toBe(['Q9800101', 'Q9800102', 'Q9800103', 'Q9800104'])
        ->and(itemsLike($before, 'winners-q19317-'))->toHaveCount(1)
        ->and(itemsLike($before, 'shirt-q9800041-10-'))->toHaveCount(1);

    $spell = fn (string $person, string $club) => Spell::query()
        ->where('person_id', qidEntity($person)->id)->where('team_id', qidEntity($club)->id);
    $spell('Q9800101', 'Q9800031')->toBase()->update(['confirmation' => Confirmation::Conflicting->value]);
    $spell('Q9800102', 'Q9800032')->toBase()->update(['confirmation' => Confirmation::Confirmed->value]);
    Honour::query()->where('winner_id', qidEntity('Q9800041')->id)->toBase()->update(['confirmation' => Confirmation::Conflicting->value]);
    Squad::query()->where('person_id', qidEntity('Q9800104')->id)->where('shirt_number', 10)->toBase()
        ->update(['confirmation' => Confirmation::Conflicting->value]);
    ClubStadium::query()->where('stadium_id', qidEntity('Q9800011')->id)->toBase()->update(['confirmation' => Confirmation::Conflicting->value]);

    $after = generateAssociations($this->snapshot, $this->out);
    $clues = array_merge(...array_map(cluesOf(...), $after));

    // Quist cannot be told apart without the conflicting spell: Wren takes his place. Rudd's confirmed and Sand's
    // single spells are still clues.
    expect($clues)->not->toContain('Elm Rovers', 'Alba Stadium')->toContain('Fir Rovers', 'Gum Rovers')
        ->and(answersOf(itemLike($after, 'club-q9800021-')))->toBe(['Q9800102', 'Q9800103', 'Q9800104', 'Q9800106'])
        ->and(itemsLike($after, 'winners-q19317-'))->toBe([])
        ->and(itemsLike($after, 'shirt-q9800041-10-'))->toBe([]);

    // The link fact itself.
    $spell('Q9800103', 'Q9800021')->toBase()->update(['confirmation' => Confirmation::Conflicting->value]);
    $last = generateAssociations($this->snapshot, $this->out);
    foreach ([...itemsLike($last, 'club-q9800021-'), ...itemsLike($last, 'two-clubs-q9800021-')] as $item) {
        expect(answersOf($item))->not->toContain('Q9800103');
    }
    expect(itemsLike($last, 'club-q9800021-'))->toBe([]);
});

it('changes only the puzzles built on a changed fact, and no key', function () {
    syncCatalogueSnapshot($this->snapshot);
    $before = generateAssociations($this->snapshot, $this->out);

    $changed = CatalogueFixture::make(['stadiums' => fn (array $lines) => array_map(
        fn (array $line) => $line['qid'] === 'Q9800012' ? [...$line, 'capacity' => 12500] : $line, $lines,
    )], [], 'associations');
    syncCatalogueSnapshot($changed);
    $after = generateAssociations($changed, $this->out);

    expect(array_column($after, 'key'))->toBe(array_column($before, 'key'));
    $differing = [];
    foreach ($before as $i => $item) {
        $named = in_array('Capacity 12,000', cluesOf($item), true);
        if ($after[$i] !== $item) {
            $differing[] = $item['key'];
        }
        expect($after[$i] !== $item)->toBe($named, $item['key']);
        if ($named) {
            expect(cluesOf($after[$i]))->toContain('Capacity 12,500');
        }
    }
    expect($differing)->not->toBe([]);
});

it('keeps a written puzzle when better known answers appear', function () {
    syncCatalogueSnapshot($this->snapshot);
    $before = generateAssociations($this->snapshot, $this->out);

    // Wren becomes the best known of the five.
    $changed = CatalogueFixture::make(['sitelinks' => fn (array $lines) => array_map(
        fn (array $line) => $line['qid'] === 'Q9800106' ? [...$line, 'sitelinks' => 99] : $line, $lines,
    )], [], 'associations');
    syncCatalogueSnapshot($changed);

    expect(array_column(generateAssociations($changed, $this->out), 'key'))->toBe(array_column($before, 'key'))
        ->and(answersOf(itemLike(generateAssociations($changed, "{$this->dir}/fresh.json"), 'club-q9800021-')))->toContain('Q9800106');
});

it('cites a catalogue source in every column', function () {
    syncCatalogueSnapshot($this->snapshot);
    $items = generateAssociations($this->snapshot, $this->out);

    $statement = '~^https://www\.wikidata\.org/wiki/Q\d+(#[Qq]\d+\$\S+)?$~';
    $file = '~^https://github\.com/openfootball/[\w.-]+/blob/[0-9a-f]{40}/\S+$~';
    foreach ($items as $item) {
        expect($item['facts_as_of'])->toBeIn(['2026-12-01', null]);
        foreach ($item['columns'] as $column) {
            $urls = array_column($column['sources'], 'url');
            // The link facts (two for two clubs) and at most two clue facts.
            $most = kindOfKey($item['key']) === 'two-clubs' ? 4 : 3;
            expect(count($urls))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual($most)
                ->and(array_unique($urls))->toHaveCount(count($urls));
            foreach ($column['sources'] as $source) {
                expect(array_keys($source))->toBe(['url', 'note'])
                    ->and(preg_match($statement, $source['url']) === 1 || preg_match($file, $source['url']) === 1)->toBeTrue($source['url'])
                    ->and($source['note'])->toStartWith('catalogue ');
            }
        }
    }

    $shirt = itemLike($items, 'shirt-q9800041-10-');
    expect($shirt['columns'][0]['sources'][0]['url'])->toContain('https://github.com/openfootball/worldcup/blob/')->toContain('#L')
        ->and($shirt['facts_as_of'])->toBe('2026-12-01');
    $club = itemLike($items, 'club-q9800021-');
    $quist = collect($club['columns'])->firstWhere('answer', 'Q9800101');
    expect($quist['sources'][0]['url'])->toBe('https://www.wikidata.org/wiki/Q9800101#Q9800101$fixture-spell-1');
});

it('gives every puzzle its own clue A1, never one of the hand-written puzzles or drafts', function () {
    syncCatalogueSnapshot($this->snapshot);
    $items = generateAssociations($this->snapshot, $this->out);
    $firsts = array_map(fn (array $item) => TextNormalizer::norm($item['columns'][0]['clues'][0]), $items);
    expect(array_unique($firsts))->toHaveCount(count($firsts));

    // A pack whose hand-written puzzle and draft start with two of those clues (the entities stay, so the synced
    // fingerprint still matches).
    $content = "{$this->dir}/content";
    File::copyDirectory(database_path('content'), $content);
    // Not the committed generated file: it would be read as the previous output.
    File::delete("{$content}/associations-generated.json");
    File::ensureDirectoryExists("{$content}/drafts");
    $item = fn (string $clue) => json_encode([['key' => 'taken', 'columns' => [['clues' => [mb_strtoupper($clue), 'b', 'c', 'd']]]]]);
    File::put("{$content}/associations.json", $item($items[0]['columns'][0]['clues'][0]));
    File::put("{$content}/drafts/associations-taken.json", $item($items[1]['columns'][0]['clues'][0]));
    config(['content.path' => $content, 'content.drafts_path' => "{$content}/drafts"]);

    $again = generateAssociations($this->snapshot, "{$this->dir}/again.json");
    $used = array_map(fn (array $item) => TextNormalizer::norm($item['columns'][0]['clues'][0]), $again);
    expect($used)->not->toContain($firsts[0], $firsts[1]);

    // Without --out the file goes into the content directory.
    $this->artisan('content:generate-associations', ['--snapshot' => $this->snapshot])->assertSuccessful();
    expect(File::get("{$content}/associations-generated.json"))->toBe(File::get("{$this->dir}/again.json"));
});

it('fills the squads that won their edition before better known ones', function () {
    syncCatalogueSnapshot($this->snapshot);
    $both = itemsLike(generateAssociations($this->snapshot, $this->out), 'squad-');
    expect(array_map(fn (array $item) => anchorOfKey($item['key']), $both))->toBe(['q9800201-q9800041', 'q9800203-q9800041']);

    config(['content.associations.caps.squad' => 1]);
    $one = itemLike(generateAssociations($this->snapshot, "{$this->dir}/one.json"), 'squad-');

    // 2018 is the better known edition (90 sitelinks against 35), 2010 the one Verdant won.
    expect(anchorOfKey($one['key']))->toBe('q9800201-q9800041')
        ->and(answersOf($one))->toBe(['Q9800101', 'Q9800102', 'Q9800103', 'Q9800104'])
        ->and($one['final']['text'])->toBe('Verdant at the 2010 FIFA World Cup')
        ->and($one['final']['keyword_groups'])->toBe([[' kingdom of the verdant ', ' verdant '], [' 2010 ', 'world cup']]);
});
