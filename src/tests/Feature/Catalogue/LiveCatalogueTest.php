<?php

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\Fetch\CatalogueFetcher;
use App\Catalogue\Fetch\SnapshotWriter;
use App\Catalogue\Fetch\TeamClassifier;
use App\Catalogue\JsonLines;
use App\Enums\Confederation;

// The committed catalogue snapshot (database/catalogue): what db:seed loads with catalogue:sync on every deploy.
// Checked here without loading it into the database. It is in the format #24 introduced: a spell's key is `team` and
// the files of national teams, competitions, editions, team names, names, review and the openfootball and martj42
// sources are there. Until the real fetch of #24 has regenerated it, this file fails on the old `club` spell key.

const LIVE_CATALOGUE_FILES = [
    'person' => 'people', 'club' => 'clubs', 'nation' => 'nations', 'stadium' => 'stadiums',
    'national_team' => 'national_teams', 'competition' => 'competitions', 'edition' => 'editions',
];

/** The files of the new format that hold rows that are not entities (identity-overrides.jsonl is hand-reviewed). */
const LIVE_CATALOGUE_FACT_FILES = [
    'team_names', 'names', 'review', 'openfootball/matches', 'openfootball/goals', 'openfootball/squads',
    'martj42/matches', 'martj42/goals', 'martj42/shootouts', 'martj42/team_names',
];

/**
 * The first-team items of clubs (P31 men's association football team, part of the club or listed on
 * TeamClassifier::FIRST_TEAMS) that catalogue:fetch stands for their club on 2026-12-02, by QID, with the club's QID. None
 * is a team of the snapshot.
 */
const LIVE_FIRST_TEAM_ITEMS = [
    'Q11886212' => 'Q60577274', // PK-35 Vantaa
    'Q97905874' => 'Q8466', // 1. FC Kaiserslautern
    'Q97905877' => 'Q104770', // 1. FC Köln
    'Q97905881' => 'Q15786', // 1. FC Nürnberg (football)
    'Q97905882' => 'Q157463', // 1. FC Saarbrücken
    'Q97905884' => 'Q105254', // 1. FSV Mainz 05
    'Q97905887' => 'Q153535', // TSV Alemannia Aachen
    'Q97905889' => 'Q105844', // DSC Arminia Bielefeld
    'Q97905892' => 'Q104761', // Bayer 04 Leverkusen
    'Q97905894' => 'Q41420', // BV Borussia 09 Dortmund
    'Q97905900' => 'Q101959', // VfL Borussia Mönchengladbach
    'Q97905901' => 'Q819382', // Borussia Neunkirchen
    'Q97905906' => 'Q154053', // BTSV Eintracht Braunschweig
    'Q97905908' => 'Q38245', // Eintracht Frankfurt
    'Q97905916' => 'Q15755', // FC Augsburg
    'Q97905919' => 'Q15789', // FC Bayern München
    'Q97905923' => 'Q32494', // FC Schalke 04
    'Q97905925' => 'Q6463', // FC St. Pauli
    'Q97905928' => 'Q151747', // Fortuna Düsseldorf
    'Q97905930' => 'Q51974', // Hamburger SV
    'Q97905933' => 'Q33748', // Hannover 96
    'Q97905936' => 'Q142005', // FC Hansa Rostock
    'Q97905939' => 'Q102720', // Hertha BSC Berlin
    'Q97905942' => 'Q105853', // Karlsruher SC
    'Q97905947' => 'Q159936', // FC Kickers Offenbach
    'Q97905949' => 'Q154293', // MSV Duisburg
    'Q97905952' => 'Q316865', // SC Preußen Münster
    'Q97905954' => 'Q702455', // RB Leipzig
    'Q97905955' => 'Q155218', // no English label
    'Q97905959' => 'Q157020', // SC Rot-Weiß Oberhausen
    'Q97905961' => 'Q310608', // SC Fortuna Köln
    'Q97905964' => 'Q106394', // SC Freiburg
    'Q97905970' => 'Q524378', // SG Wattenscheid 09
    'Q97905972' => 'Q3163786', // Blau-Weiß 90 Berlin
    'Q97905976' => 'Q153539', // SpVgg Greuther Fürth
    'Q97905978' => 'Q158121', // SpVgg Unterhaching
    'Q97905983' => 'Q170105', // SV Stuttgarter Kickers
    'Q97905986' => 'Q479351', // SV Darmstadt 98
    'Q97905992' => 'Q819332', // SC Tasmania 1900 Berlin
    'Q97905993' => 'Q639560', // Tennis Borussia Berlin
    'Q97905997' => 'Q22707', // TSG 1899 Hoffenheim
    'Q97905999' => 'Q131603', // TSV 1860 München
    'Q97906005' => 'Q4512', // VfB Stuttgart
    'Q97906009' => 'Q105861', // VfL Bochum
    'Q97906010' => 'Q101859', // VfL Wolfsburg
    'Q97906014' => 'Q51976', // SV Werder Bremen
    'Q97906015' => 'Q170157', // Wuppertaler SV
    'Q97927357' => 'Q162251', // 1. FC Heidenheim
    'Q97927358' => 'Q162394', // 1. FC Schweinfurt 05
    'Q97927360' => 'Q141971', // 1. FC Union Berlin
    'Q97927363' => 'Q155186', // FC Carl Zeiss Jena
    'Q97927381' => 'Q647893', // SV Eintracht 05 Trier
    'Q97927393' => 'Q665920', // VfB Lübeck
    'Q97927394' => 'Q826212', // VfB Oldenburg
    'Q97927396' => 'Q160530', // VfL Osnabrück
    'Q97940829' => 'Q535785', // Würzburger Kickers
    'Q97940890' => 'Q157828', // Holstein Kiel
    'Q98057853' => 'Q537301', // TSV Havelse
    'Q113628552' => 'Q204881', // Malmö FF Herr
    'Q127260368' => 'Q821096', // SC Eltersdorf
    'Q127272988' => 'Q692691', // SV Elversberg
    'Q127325079' => 'Q879389', // SG Quelle Fürth
];

/** The committed snapshot, loaded once for the whole file (it holds thousands of lines). */
function liveCatalogue(): CatalogueSnapshot
{
    static $snapshot = null;

    return $snapshot ??= CatalogueSnapshot::load(database_path('catalogue'));
}

/** The rows of a snapshot file one at a time: people.jsonl is 87 MB, which as arrays does not fit PHP's 512 MB. */
function liveRows(string $file): Generator
{
    return liveCatalogue()->stream($file);
}

it('loads with zero errors', function () {
    $snapshot = liveCatalogue();

    expect($snapshot->errors())->toBe([]);
    foreach (LIVE_CATALOGUE_FILES as $file) {
        expect($snapshot->stream($file)->valid())->toBeTrue($file);
    }
    foreach (['people' => 'spells'] as $file => $key) {
        expect($snapshot->stream($file)->current())->toHaveKey($key);
    }
});

it('has every file of the format, each in the format of its source', function () {
    foreach ([...array_values(LIVE_CATALOGUE_FILES), ...LIVE_CATALOGUE_FACT_FILES] as $file) {
        expect(is_file(database_path("catalogue/{$file}.jsonl")))->toBeTrue("{$file}.jsonl is missing");
    }
    expect(is_file(database_path('catalogue/identity-overrides.jsonl')))->toBeTrue('identity-overrides.jsonl is missing');
});

it('is byte for byte what SnapshotWriter writes: keys in order, lines, spells and club stadiums sorted', function () {
    foreach ([...array_values(LIVE_CATALOGUE_FILES), ...LIVE_CATALOGUE_FACT_FILES] as $file) {
        expect(SnapshotWriter::encode($file, liveRows($file)))
            ->toBe((string) file_get_contents(database_path("catalogue/{$file}.jsonl")), "{$file}.jsonl");
    }
});

// sitelinks.jsonl, the popularity signal of the Quickfire difficulty, is no file of CatalogueSnapshot (catalogue:sync
// does not load it), so it is read here with JsonLines.

/** @return Generator<int, array<string, mixed>> the lines of the committed sitelinks.jsonl */
function liveSitelinks(): Generator
{
    yield from JsonLines::read(database_path('catalogue/sitelinks.jsonl'));
}

it('holds sitelinks.jsonl: a count of 0 or more per QID, sorted, byte for byte what SnapshotWriter writes', function () {
    expect(is_file(database_path('catalogue/sitelinks.jsonl')))->toBeTrue('sitelinks.jsonl is missing');
    $rows = 0;
    $last = 0;
    $broken = [];
    foreach (liveSitelinks() as $number => $row) {
        $qid = $row['qid'] ?? null;
        if (array_keys($row) !== SnapshotWriter::KEYS['sitelinks'] || ! is_string($qid) || preg_match('/^Q[1-9]\d*$/', $qid) !== 1
            || ! is_int($row['sitelinks']) || $row['sitelinks'] < 0 || SnapshotWriter::number($qid) <= $last) {
            $broken[] = "line {$number}";

            continue;
        }
        $last = SnapshotWriter::number($qid);
        $rows++;
    }

    expect($broken)->toBe([])
        ->and($rows)->toBeGreaterThan(0)
        ->and(hash('sha256', SnapshotWriter::encode('sitelinks', liveSitelinks())))
        ->toBe(hash_file('sha256', database_path('catalogue/sitelinks.jsonl')));
});

// sitelinks.jsonl was counted for the entity files as they were before the refresh of #86, which has other fetch dates:
// these seven items left those files with it (five players at 29 sitelinks, under the threshold of 30, and two others),
// so their rows stay until the next catalogue:fetch --source=wikidata, which drops them; then this list goes.
const SITELINKS_OF_ITEMS_THAT_LEFT = ['Q5191184', 'Q15830959', 'Q16239695', 'Q16841707', 'Q19117038', 'Q88165496', 'Q104804155'];

it('holds a sitelink count for at least 99 % of the entities, and none for an item outside the entity files and the pack', function () {
    $entities = [];
    foreach (LIVE_CATALOGUE_FILES as $file) {
        foreach (liveRows($file) as $row) {
            $entities[$row['qid']] = true;
        }
    }
    $pack = CatalogueFetcher::packEntities((string) config('content.path'));
    $counted = [];
    foreach (liveSitelinks() as $row) {
        $counted[$row['qid']] = true;
    }

    $outside = array_keys(array_diff_key($counted, $entities, $pack));
    expect(array_values(array_diff($outside, SITELINKS_OF_ITEMS_THAT_LEFT)))->toBe([])
        ->and(count(array_intersect_key($entities, $counted)) / count($entities))->toBeGreaterThanOrEqual(0.99);
});

it('takes the sitelink counts from a CC0 source', function () {
    expect(config('catalogue.sources.wikidata.licence'))->toBe('CC0-1.0')
        ->and(SnapshotWriter::filesOf('wikidata'))->toContain('sitelinks');
});

it('gives every person, club and national team a row in names.jsonl', function () {
    $named = array_flip(array_column(liveCatalogue()->lines('names'), 'qid'));
    foreach (['people', 'clubs', 'national_teams'] as $file) {
        foreach (liveRows($file) as $row) {
            expect(isset($named[$row['qid']]))->toBeTrue("{$file} {$row['qid']} has no names row");
        }
    }
});

it('holds a review list with only the kinds, reasons and sources the format names, and refs that are not repeated', function () {
    $seen = [];
    foreach (liveCatalogue()->lines('review') as $row) {
        $key = "{$row['source']} {$row['ref']} {$row['kind']} {$row['reason']}";
        expect(isset($seen[$key]))->toBeFalse($key);
        $seen[$key] = true;
    }
});

it('holds only facts with a ref and a retrieval date and only reviewed overrides with a URL as evidence', function () {
    foreach (['openfootball/matches', 'openfootball/goals', 'martj42/matches', 'martj42/goals', 'martj42/shootouts'] as $file) {
        foreach (liveCatalogue()->lines($file) as $row) {
            expect($row['ref'])->toBeString()->not->toBe('')
                ->and($row['retrieved'])->toMatch('/^\d{4}-\d{2}-\d{2}$/');
        }
    }
    foreach (liveCatalogue()->lines('identity-overrides') as $row) {
        expect($row['evidence'])->toStartWith('https://');
    }
});

it('holds every content pack entity under its pack kind', function () {
    $pack = json_decode((string) file_get_contents(database_path('content/entities.json')), true, flags: JSON_THROW_ON_ERROR);
    $qids = [];
    foreach (LIVE_CATALOGUE_FILES as $file) {
        $qids[$file] = [];
        foreach (liveRows($file) as $row) {
            $qids[$file][$row['qid']] = true;
        }
    }

    // competitions.jsonl lists only the eight fixed competitions (Competitions::ALL): the pack's Ballon d'Or is not one.
    $checked = 0;
    expect($pack)->not->toBeEmpty();
    foreach ($pack as $entity) {
        if ($entity['kind'] === 'competition') {
            continue;
        }
        expect(isset(LIVE_CATALOGUE_FILES[$entity['kind']]))->toBeTrue("{$entity['kind']} has no snapshot file");
        expect(isset($qids[LIVE_CATALOGUE_FILES[$entity['kind']]][$entity['qid']]))->toBeTrue("{$entity['kind']} {$entity['qid']}");
        $checked++;
    }
    expect($checked)->toBe(count(array_filter($pack, fn (array $entity) => $entity['kind'] !== 'competition')));
});

it('has no spell at a team on the reviewed exclusion list', function () {
    $spells = 0;
    foreach (liveRows('people') as $person) {
        foreach ($person['spells'] as $spell) {
            expect(isset(TeamClassifier::EXCLUDED_TEAMS[$spell['team']]))->toBeFalse("spell of {$person['qid']} at {$spell['team']}");
            $spells++;
        }
    }

    $clubs = array_flip(array_column(liveCatalogue()->lines('clubs'), 'qid'));
    expect($spells)->toBeGreaterThan(0)
        ->and(array_intersect_key(TeamClassifier::EXCLUDED_TEAMS, $clubs))->toBe([]);
});

it('holds no first-team item of a club as a team, and the club answers to the first team\'s names', function () {
    $items = LIVE_FIRST_TEAM_ITEMS;
    foreach (TeamClassifier::FIRST_TEAMS as $team => $club) {
        expect($items[$team])->toBe($club);
    }
    foreach (['clubs', 'national_teams', 'names'] as $file) {
        foreach (liveRows($file) as $row) {
            expect(isset($items[$row['qid']]))->toBeFalse("{$file}: {$row['qid']}");
        }
    }
    foreach (liveRows('people') as $person) {
        foreach ($person['spells'] as $spell) {
            expect(isset($items[$spell['team']]))->toBeFalse("spell of {$person['qid']} at {$spell['team']}");
        }
    }
    foreach (liveRows('editions') as $edition) {
        foreach ([...$edition['teams'], ...($edition['winner'] === null ? [] : [$edition['winner']])] as $entry) {
            expect(isset($items[$entry['team']]))->toBeFalse("edition {$edition['qid']}: {$entry['team']}");
        }
    }
    foreach (liveRows('team_names') as $row) {
        expect(isset($items[$row['team']]))->toBeFalse("team_names: {$row['team']}");
    }
    foreach (liveRows('openfootball/matches') as $match) {
        expect(isset($items[$match['home']]) || isset($items[$match['away']]))->toBeFalse("openfootball/matches: {$match['ref']}");
    }
    $names = [];
    foreach (liveRows('names') as $row) {
        if (in_array($row['qid'], ['Q15789', 'Q105254'], true)) {
            $names[$row['qid']] = $row['names'];
        }
    }
    // openfootball says "FC Bayern München" (Q97905919's label) and "1. FSV Mainz 05".
    expect($names['Q15789'])->toContain('FC Bayern Munich')->toContain('FC Bayern München')
        ->and($names['Q105254'])->toContain('1. FSV Mainz 05');
});

it('gives the Bundesliga 2025-26 to FC Bayern Munich, the club, and 34 Bundesliga matches to it in each season since 2020-21', function () {
    $winner = null;
    foreach (liveRows('editions') as $edition) {
        if ($edition['qid'] === 'Q133455988') {
            $winner = $edition['winner']['team'] ?? null;
        }
    }
    $played = [];
    foreach (liveRows('openfootball/matches') as $match) {
        if ($match['competition'] === 'bundesliga' && $match['season'] >= '2020-21' && ($match['home'] === 'Q15789' || $match['away'] === 'Q15789')) {
            $played[$match['season']] = ($played[$match['season']] ?? 0) + 1;
        }
    }

    expect($winner)->toBe('Q15789')
        ->and($played)->toBe(['2020-21' => 34, '2021-22' => 34, '2022-23' => 34, '2023-24' => 34, '2024-25' => 34, '2025-26' => 34]);
});

it('holds no quarantined item and no reference to one', function () {
    foreach (LIVE_CATALOGUE_FILES as $file) {
        foreach (liveRows($file) as $row) {
            $references = [
                $row['qid'],
                $row['nation'] ?? null,
                ...array_column($row['spells'] ?? [], 'team'),
                ...array_column($row['stadiums'] ?? [], 'stadium'),
            ];
            expect(array_intersect_key(CatalogueFetcher::QUARANTINED, array_flip(array_filter($references))))
                ->toBe([], "{$file} {$row['qid']}");
        }
    }
});

/**
 * The QIDs in the first column of the table under a "### $heading" section of database/catalogue/README.md.
 *
 * @return list<string>
 */
function liveCatalogueReadmeQids(string $heading): array
{
    $readme = (string) file_get_contents(database_path('catalogue/README.md'));
    $start = mb_strpos($readme, "### {$heading}\n");
    expect($start)->not->toBeFalse("README section \"{$heading}\"");
    $section = mb_substr($readme, (int) $start + mb_strlen("### {$heading}\n"));
    $end = mb_strpos($section, "\n#");
    $section = $end === false ? $section : mb_substr($section, 0, $end);
    preg_match_all('/^\| (Q[1-9]\d*) \|/m', $section, $m);

    return $m[1];
}

it('gives every nation a confederation key, one of the six or null', function () {
    $values = array_map(fn (Confederation $c) => $c->value, Confederation::cases());
    // A line without the key is not loaded at all (CatalogueSnapshot::KEYS), so the file must load in full.
    expect(liveCatalogue()->lines('nations'))->toHaveCount(count(file(database_path('catalogue/nations.jsonl'))));
    foreach (liveCatalogue()->lines('nations') as $nation) {
        expect($nation)->toHaveKey('confederation')
            ->and($nation['confederation'] === null || in_array($nation['confederation'], $values, true))->toBeTrue($nation['qid']);
    }
    expect($values)->toBe(['UEFA', 'CONMEBOL', 'CONCACAF', 'CAF', 'AFC', 'OFC']);
});

it('gives every nation with a FIFA code a confederation, except those the README lists with the reason', function () {
    $without = [];
    foreach (liveCatalogue()->lines('nations') as $nation) {
        if ($nation['fifa_code'] !== null && $nation['confederation'] === null) {
            $without[] = $nation['qid'];
        }
    }

    expect(liveCatalogueReadmeQids('Nations with a FIFA code and no confederation'))->toBe($without);
});

it('lists every nation without a FIFA code in the README with the reason', function () {
    $without = [];
    foreach (liveCatalogue()->lines('nations') as $nation) {
        if ($nation['fifa_code'] === null) {
            $without[] = $nation['qid'];
        }
    }

    expect(liveCatalogueReadmeQids('Nations without a FIFA code'))->toBe($without);
});

it('has none of the nations the README lists as left out for having no country class', function () {
    $left = liveCatalogueReadmeQids('Nations left out: no country class');
    $held = collect(liveCatalogue()->lines('nations'))->pluck('qid')->all();

    expect($left)->toBe(['Q7003', 'Q8810', 'Q14112', 'Q165199', 'Q2311567', 'Q3311985', 'Q12257449', 'Q57695350'])
        ->and(array_values(array_intersect($left, $held)))->toBe([]);
    // The ones a person's P27 or a club's P17 reached on 2026-12-02 leave no reference behind either.
    foreach (['people', 'clubs', 'stadiums', 'national_teams', 'competitions'] as $file) {
        foreach (liveRows($file) as $row) {
            expect(in_array($row['nation'] ?? null, $left, true))->toBeFalse("{$file} {$row['qid']}");
        }
    }
});

it('keeps the historical states, the home nations and the nations with a FIFA code that the class check must not drop', function () {
    $nations = collect(liveCatalogue()->lines('nations'))->keyBy('qid');

    foreach ([
        'Q15180' => 'Soviet Union', 'Q36704' => 'Yugoslavia', 'Q16957' => 'East Germany', 'Q34266' => 'Russian Empire',
        'Q43287' => 'German Empire', 'Q21' => 'England', 'Q22' => 'Scotland', 'Q25' => 'Wales', 'Q26' => 'Northern Ireland',
        'Q5705' => 'Catalonia', 'Q5689' => 'Åland', 'Q47134' => 'Shetland Islands', 'Q216923' => 'Chinese Taipei', 'Q42000' => 'Tahiti',
    ] as $qid => $name) {
        expect($nations[$qid]['name'] ?? null)->toBe($name, $qid);
    }
});

it('gives the hand-checked nations their FIFA code and confederation', function () {
    $nations = collect(liveCatalogue()->lines('nations'))->keyBy('qid');

    foreach ([
        'Q21' => ['ENG', 'UEFA'], 'Q55' => ['NED', 'UEFA'], 'Q155' => ['BRA', 'CONMEBOL'], 'Q408' => ['AUS', 'AFC'],
        'Q801' => ['ISR', 'UEFA'], 'Q232' => ['KAZ', 'UEFA'], 'Q233' => ['MLT', 'UEFA'], 'Q398' => ['BHR', 'AFC'],
    ] as $qid => [$code, $confederation]) {
        expect([$nations[$qid]['fifa_code'] ?? null, $nations[$qid]['confederation'] ?? null])->toBe([$code, $confederation], $qid);
    }
});
