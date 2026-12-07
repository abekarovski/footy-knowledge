<?php

use App\Catalogue\EntityWriter;
use App\Content\Generation\Clue;
use App\Content\Generation\NationClues;
use App\Content\Generation\StepCandidate;
use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Enums\FactSource;
use App\Enums\Position;
use App\Enums\Stage;
use App\Models\Edition;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\FootballMatch;
use App\Models\Honour;
use App\Models\Nation;
use App\Models\Person;
use App\Models\Shootout;
use App\Models\Spell;
use Tests\Fixtures\CatalogueFixture;

// The Step by Step nation clues, from a synced catalogue of made-up nations: Ruritania (Q990100) with a men's national
// team of 90 sitelinks, Freedonia (Q990110, its team one below the nation threshold) and Sylvania (Q990120). The
// competitions are the real World Cup and Euro.

afterEach(function () {
    CatalogueFixture::cleanup();
});

/** @return array<string, mixed> */
function ntcNation(string $qid, string $name, ?string $code, ?string $confederation, int $sitelinks = 40): array
{
    return ['qid' => $qid, 'name' => $name, 'fifa_code' => $code, 'confederation' => $confederation, 'sitelinks' => $sitelinks];
}

/** @return array<string, mixed> */
function ntcTeam(string $qid, string $name, string $nation, int $sitelinks, string $gender = 'men'): array
{
    return ['qid' => $qid, 'name' => $name, 'nation' => $nation, 'gender' => $gender, 'sitelinks' => $sitelinks];
}

/** @return array<string, mixed> */
function ntcClub(string $qid, string $name, ?string $nation, int $sitelinks): array
{
    return ['qid' => $qid, 'name' => $name, 'nation' => $nation, 'city' => null, 'founded_year' => null, 'stadiums' => [], 'sitelinks' => $sitelinks];
}

/** @return array<string, mixed> */
function ntcSpell(string $person, ?int $caps, string $team = 'Q990200', ?string $end = '2000', string $ref = 'spell', ?int $goals = null): array
{
    return [
        'team' => $team, 'start' => '1990', 'end' => $end, 'loan' => false, 'league_apps' => $caps, 'league_goals' => $goals,
        'ref' => "{$person}\$$ref", 'retrieved' => '2026-12-01',
    ];
}

/**
 * @param  list<array<string, mixed>>  $spells
 * @return array<string, mixed>
 */
function ntcPerson(string $qid, string $name, int $sitelinks, array $spells): array
{
    return ['qid' => $qid, 'name' => $name, 'born' => '1970', 'nation' => 'Q990100', 'position' => 'forward', 'spells' => $spells, 'sitelinks' => $sitelinks];
}

/**
 * @param  list<string>  $teams
 * @return array<string, mixed>
 */
function ntcEdition(string $qid, string $competition, string $season, int $sitelinks, array $teams, ?string $winner = null): array
{
    return [
        'qid' => $qid, 'competition' => $competition, 'season' => $season, 'start' => null, 'end' => null,
        'winner' => $winner === null ? null : ['team' => $winner, 'ref' => "{$qid}\$winner"],
        'teams' => array_map(fn (string $team) => ['team' => $team, 'ref' => "{$qid}\$team-{$team}"], $teams),
        'ref' => "{$qid}\$edition", 'retrieved' => '2026-12-01', 'sitelinks' => $sitelinks,
    ];
}

/** @return array<string, mixed> */
function ntcFinal(string $season, string $home, string $away, int $line): array
{
    return [
        'competition' => 'euro', 'season' => $season, 'round' => 'Final', 'date' => "$season-06-30", 'home' => $home,
        'away' => $away, 'score' => [2, 1], 'ht' => null, 'et' => null, 'pens' => null,
        'ref' => 'openfootball/euro@'.str_repeat('a', 40).":$season/euro.txt#L$line", 'retrieved' => '2026-12-01',
    ];
}

/**
 * A group match of a Euro edition, as openfootball writes it.
 *
 * @param  array{int, int}  $score
 * @return array<string, mixed>
 */
function ntcMatch(string $season, string $home, string $away, array $score, int $line, string $date = '06-15'): array
{
    return [
        'competition' => 'euro', 'season' => $season, 'round' => 'Group A', 'date' => "$season-$date", 'home' => $home,
        'away' => $away, 'score' => $score, 'ht' => null, 'et' => null, 'pens' => null,
        'ref' => 'openfootball/euro@'.str_repeat('a', 40).":$season/euro.txt#L$line", 'retrieved' => '2026-12-01',
    ];
}

function ntcMatchRef(string $season, int $line): string
{
    return 'openfootball/euro@'.str_repeat('a', 40).":$season/euro.txt#L$line";
}

/**
 * Syncs the nation fixture. $more adds editions and openfootball matches.
 *
 * @param  list<array<string, mixed>>  $editions
 * @param  list<array<string, mixed>>  $matches
 */
function ntcSync(array $editions = [], array $matches = []): void
{
    $ruritania = 'Q990100';
    $lines = [
        'nations' => [
            ntcNation($ruritania, 'Ruritania', 'RUR', 'UEFA'),
            ntcNation('Q990110', 'Freedonia', 'FRD', 'UEFA'),
            ntcNation('Q990120', 'Sylvania', null, null),
            ntcNation('Q990130', 'Genovia', null, null),
        ],
        'clubs' => [
            ntcClub('Q990400', 'Ruritania Rovers', $ruritania, 20),
            ntcClub('Q990401', 'Ruritania United', $ruritania, 80),
            ntcClub('Q990402', 'Ruritania City', $ruritania, 80),
            ntcClub('Q990403', 'Sylvania Athletic', 'Q990120', 300),
        ],
        'national_teams' => [
            ntcTeam('Q990199', 'Ruritania amateur team', $ruritania, 10),
            ntcTeam('Q990200', 'Ruritania national football team', $ruritania, 90),
            ntcTeam('Q990202', "Ruritania women's national football team", $ruritania, 200, 'women'),
            ntcTeam('Q990210', 'Freedonia national football team', 'Q990110', 59),
            ntcTeam('Q990220', 'Sylvania national football team', 'Q990120', 60),
            ntcTeam('Q990230', 'Genovia national football team', 'Q990130', 30),
        ],
        'competitions' => [
            ['qid' => 'Q19317', 'name' => 'FIFA World Cup', 'type' => 'international', 'nation' => null, 'sitelinks' => 200],
            ['qid' => 'Q260858', 'name' => 'UEFA European Championship', 'type' => 'international', 'nation' => null, 'sitelinks' => 150],
        ],
        'editions' => [
            ntcEdition('Q990500', 'Q19317', '1990', 30, ['Q990200'], 'Q990200'),
            ntcEdition('Q990501', 'Q19317', '1994', 20, ['Q990200', 'Q990220']),
            ntcEdition('Q990502', 'Q19317', '1998', 20, ['Q990200']),
            ntcEdition('Q990503', 'Q19317', '2002', 50, ['Q990200']),
            ntcEdition('Q990510', 'Q260858', '1992', 15, ['Q990200'], 'Q990200'),
            ntcEdition('Q990511', 'Q260858', '1996', 25, ['Q990200', 'Q990220'], 'Q990200'),
            ...$editions,
        ],
        'people' => [
            // None of the first five may be picked, though each has a lower QID number than Bob.
            ntcPerson('Q990290', 'Opie Open', 50, [ntcSpell('Q990290', 7, end: null)]),
            ntcPerson('Q990291', 'Nina Nocaps', 50, [ntcSpell('Q990291', null)]),
            ntcPerson('Q990292', 'Zed Zero', 50, [ntcSpell('Q990292', 0)]),
            ntcPerson('Q990293', 'Tina Twice', 50, [ntcSpell('Q990293', 5, ref: 'first'), ntcSpell('Q990293', 6, ref: 'second')]),
            ntcPerson('Q990294', 'Eve Below', 49, [ntcSpell('Q990294', 8)]),
            ntcPerson('Q990300', 'Bob Beta', 50, [ntcSpell('Q990300', 1, goals: 1)]),
            ntcPerson('Q990301', 'Ann Alpha', 50, [ntcSpell('Q990301', 12, goals: 2)]),
            ntcPerson('Q990302', 'Cy Gamma', 150, [ntcSpell('Q990302', 1234, goals: 20)]),
            ntcPerson('Q990303', 'Dee Delta', 150, [ntcSpell('Q990303', 40, goals: 5)]),
            ntcPerson('Q990305', 'Wilma Women', 500, [ntcSpell('Q990305', 90, 'Q990202')]),
            ntcPerson('Q990306', 'Carl Clubonly', 600, [ntcSpell('Q990306', 300, 'Q990400')]),
        ],
        'openfootball/matches' => $matches,
    ];

    $dir = CatalogueFixture::make(array_map(fn (array $rows) => fn () => $rows, $lines), from: '../empty');
    test()->artisan('catalogue:sync', ['--path' => $dir, '--force' => true])->assertSuccessful();
}

/** @return list<StepCandidate> */
function ntcCandidates(?int $asOfYear = 2026, int $nation = 60, int $player = 50): array
{
    return app(NationClues::class)->candidates(['nation' => $nation, 'player' => $player], $asOfYear);
}

function ntcCandidate(string $qid = 'Q990100', ?int $asOfYear = 2026): StepCandidate
{
    return collect(ntcCandidates($asOfYear))->firstOrFail(fn (StepCandidate $candidate) => $candidate->qid === $qid);
}

/** @return list<string> */
function ntcTexts(string $qid = 'Q990100', ?int $asOfYear = 2026): array
{
    return array_map(fn (Clue $clue) => $clue->text, ntcCandidate($qid, $asOfYear)->clues);
}

/** @return list<string> the texts of one ladder row */
function ntcTextsOf(string $type, string $qid = 'Q990100'): array
{
    return array_values(array_map(
        fn (Clue $clue) => $clue->text,
        array_filter(ntcCandidate($qid)->clues, fn (Clue $clue) => $clue->type === $type),
    ));
}

function ntcClue(string $text, string $qid = 'Q990100'): Clue
{
    return collect(ntcCandidate($qid)->clues)->firstOrFail(fn (Clue $clue) => $clue->text === $text);
}

function ntcId(string $qid): int
{
    return (int) Entity::query()->where('wikidata_qid', $qid)->value('id');
}

/** Sets the stage a team reached in an edition, which no catalogue source gives, through the catalogue writer. */
function ntcStage(string $edition, Stage $stage, ?Confirmation $confirmation = Confirmation::Single, string $team = 'Q990200'): void
{
    $id = ntcId($edition);
    $teamId = ntcId($team);
    $rows = EditionTeam::query()->where('edition_id', $id)->get()->map(function (EditionTeam $row) use ($teamId, $stage, $confirmation): array {
        $columns = EntityWriter::editionTeamRow($row);

        return $row->team_id === $teamId ? [...$columns, 'stage' => $stage, 'confirmation' => $confirmation] : $columns;
    })->values()->all();

    app(EntityWriter::class)->replaceEditionTeams($id, $rows);
}

/** Gives the match of a season and source line a shootout row won by a team, through the writer. */
function ntcShootout(string $season, int $line, string $winner, ?Confirmation $confirmation = Confirmation::Single): void
{
    $ref = ntcMatchRef($season, $line);
    $match = FootballMatch::query()->where('source_ref', $ref)->firstOrFail();

    app(EntityWriter::class)->replaceShootouts([$match->id], [[
        'match_id' => $match->id, 'winner_team_id' => ntcId($winner), 'winner_team_kind' => EntityKind::NationalTeam, 'first_shooter_team_id' => null,
        'first_shooter_team_kind' => null, 'source' => FactSource::Openfootball, 'source_ref' => $ref, 'retrieved_at' => '2026-12-01',
        'second_source' => null, 'second_source_ref' => null, 'second_retrieved_at' => null, 'confirmation' => $confirmation,
    ]]);
}

/** Rewrites the confirmation of the one national team spell of a person, through the writer. */
function ntcSpellConfirmation(string $person, ?Confirmation $confirmation): void
{
    $rows = Spell::query()->where('person_id', ntcId($person))->get()
        ->map(fn (Spell $spell) => [...EntityWriter::spellRow($spell), 'confirmation' => $confirmation])->all();
    app(EntityWriter::class)->replaceSpells(ntcId($person), $rows);
}

it('gives every nation whose men\'s national team reaches the threshold, by QID number', function () {
    ntcSync();

    expect(array_map(fn (StepCandidate $candidate) => $candidate->qid, ntcCandidates()))->toBe(['Q990100', 'Q990120'])
        ->and(array_map(fn (StepCandidate $candidate) => $candidate->qid, ntcCandidates(nation: 59)))->toBe(['Q990100', 'Q990110', 'Q990120'])
        ->and(array_map(fn (StepCandidate $candidate) => $candidate->qid, ntcCandidates(nation: 91)))->toBe([]);
});

it('describes a nation with the sitelinks of its most popular men\'s team and tags that team', function () {
    ntcSync();

    $candidate = ntcCandidate();

    expect([$candidate->kind, $candidate->name, $candidate->sitelinks, $candidate->aliases, $candidate->nation, $candidate->tags])
        ->toBe(['nation', 'Ruritania', 90, ['Ruritania'], null, ['Q990200']]);
});

it('names no player by a spell longer than 30 years', function (int $end, array $texts) {
    ntcSync();
    // Bob Beta and Cy Gamma, the two the clues name: their spells start in 1990.
    Spell::query()->whereIn('person_id', [ntcId('Q990300'), ntcId('Q990302')])->update(['ended_year' => $end]);

    $players = array_filter(ntcCandidate()->clues, fn (Clue $clue) => in_array($clue->type, ['scorer', 'caps'], true));

    expect(array_values(array_map(fn (Clue $clue) => $clue->text, $players)))->toBe($texts);
})->with([
    '30 years' => [2020, ['Bob Beta scored 1 goal for them', 'Cy Gamma won 1,234 caps for them']],
    '31 years' => [2021, ['Ann Alpha scored 2 goals for them', 'Dee Delta won 40 caps for them']],
]);

/** The full fixture: a clue of every type but exit and host for Ruritania, each with an edition and an opponent of its own. */
function ntcLadderSync(): void
{
    ntcSync(
        [ntcEdition('Q990512', 'Q260858', '2000', 5, ['Q990200', 'Q990210'])],
        [
            ntcMatch('1996', 'Q990200', 'Q990220', [4, 0], 11),
            ntcMatch('2000', 'Q990200', 'Q990210', [1, 1], 20),
            ntcFinal('1992', 'Q990200', 'Q990230', 30),
        ],
    );
    ntcShootout('2000', 20, 'Q990200');
    ntcStage('Q990502', Stage::Final);
    ntcStage('Q990503', Stage::QuarterFinal);
    Edition::query()->where('entity_id', ntcId('Q990501'))->update(['host_nation_id' => ntcId('Q990100')]);
}

it('words every row of the ladder, with the sitelinks, tags, fact, keys and match of what a clue names', function () {
    ntcLadderSync();

    $ref = fn (int $line) => 'match:'.ntcMatchRef('1996', $line);

    expect(array_map(fn (Clue $clue) => [$clue->type, $clue->rank, $clue->text, $clue->sitelinks, $clue->tags, $clue->fact, $clue->keys, $clue->match], ntcCandidate()->clues))->toBe([
        ['stage', 1, 'Reached the final of the 1998 FIFA World Cup', 20, ['Q19317'], 'edition:Q990502', ['edition:Q990502'],
            ['rule' => 'stage', 'edition' => 'Q990502', 'stage' => 'final']],
        ['shootout', 2, 'Won a penalty shoot-out against Freedonia at the 2000 UEFA European Championship', 59, ['Q260858'], 'edition:Q990512',
            ['edition:Q990512', 'entity:Q990110'], ['rule' => 'shootout', 'edition' => 'Q990512', 'opponent' => 'Q990110']],
        ['result', 3, 'Beat Sylvania 4-0 at the 1996 UEFA European Championship', 60, ['Q260858'], $ref(11),
            ['edition:Q990511', 'entity:Q990120'], ['rule' => 'result', 'edition' => 'Q990511', 'opponent' => 'Q990120', 'for' => 4, 'against' => 0]],
        ['exit', 4, 'Went out in the quarter-finals of the 2002 FIFA World Cup', 50, ['Q19317'], 'edition:Q990503', ['edition:Q990503'],
            ['rule' => 'exit', 'edition' => 'Q990503', 'stage' => 'quarter_final']],
        ['host', 5, 'Hosted the 1994 FIFA World Cup', 20, ['Q19317'], 'edition:Q990501', ['edition:Q990501'], ['rule' => 'host', 'edition' => 'Q990501']],
        ['final', 6, 'Beat Genovia 2-1 in the final of the 1992 UEFA European Championship', 30, ['Q260858'], 'edition:Q990510',
            ['edition:Q990510', 'entity:Q990130'], ['rule' => 'final', 'edition' => 'Q990510', 'opponent' => 'Q990130', 'won' => 1]],
        ['honour', 7, 'Won the 1990 FIFA World Cup', 30, ['Q19317'], 'edition:Q990500', ['edition:Q990500'], ['rule' => 'honour', 'edition' => 'Q990500']],
        ['confederation', 8, 'A member of UEFA', 0, [], 'confederation', [], null],
        ['scorer', 9, 'Bob Beta scored 1 goal for them', 50, ['Q990200', 'Q990100'], 'scorer:Q990300', ['entity:Q990300'], null],
        ['club', 10, 'Home of Ruritania United', 80, ['Q990401'], 'club:Q990401', ['entity:Q990401'], null],
        ['caps', 11, 'Cy Gamma won 1,234 caps for them', 150, ['Q990200', 'Q990100'], 'caps:Q990302', ['entity:Q990302'], null],
        ['fifa_code', 12, 'Its FIFA code is RUR', 0, [], 'fifa_code', [], null],
    ]);
});

it('gives one clue of each type, never one fact or one key twice, and never a scorer who is the caps player', function () {
    ntcLadderSync();

    $clues = ntcCandidate()->clues;
    $types = array_map(fn (Clue $clue) => $clue->type, $clues);
    $facts = array_map(fn (Clue $clue) => $clue->fact, $clues);
    $keys = array_merge(...array_map(fn (Clue $clue) => $clue->keys, $clues));

    expect($types)->toBe(array_values(array_unique($types)))
        ->and($types)->not->toContain('appearance')
        ->and($facts)->toBe(array_values(array_unique($facts)))
        ->and(array_filter($facts, fn (string $fact) => $fact === ''))->toBe([])
        ->and($keys)->toBe(array_values(array_unique($keys)))
        // Cy Gamma is the best known player, so he is the caps clue and not the scorer.
        ->and(ntcTextsOf('caps'))->toBe(['Cy Gamma won 1,234 caps for them'])
        ->and(ntcTextsOf('scorer'))->toBe(['Bob Beta scored 1 goal for them']);
});

it('gives only the clues of the edition types a match, never the clues that name a person, a club or nothing', function () {
    ntcLadderSync();

    $byType = [];

    foreach (ntcCandidate()->clues as $clue) {
        $byType[$clue->type] = $clue->match === null ? null : $clue->match['rule'];
    }

    expect($byType)->toBe([
        'stage' => 'stage', 'shootout' => 'shootout', 'result' => 'result', 'exit' => 'exit', 'host' => 'host', 'final' => 'final', 'honour' => 'honour',
        'confederation' => null, 'scorer' => null, 'club' => null, 'caps' => null, 'fifa_code' => null,
    ]);
});

it('gives each type of the edition clues an edition and an opponent no harder type took', function () {
    // Both stage options are at 20 sitelinks: 1994 (the lower QID number) is the stage clue, so 1998 is the only host.
    ntcSync(
        [ntcEdition('Q990512', 'Q260858', '2000', 5, ['Q990200', 'Q990210'])],
        [
            ntcMatch('1996', 'Q990200', 'Q990220', [3, 0], 10),
            ntcMatch('2000', 'Q990200', 'Q990210', [1, 1], 20),
            // The widest win of all is at the edition and against the opponent of the shootout, so it is not the result clue.
            ntcMatch('2000', 'Q990200', 'Q990210', [6, 0], 21, '06-20'),
        ],
    );
    ntcShootout('2000', 20, 'Q990200');
    ntcStage('Q990501', Stage::Final);
    ntcStage('Q990502', Stage::SemiFinal);
    Edition::query()->whereIn('entity_id', [ntcId('Q990501'), ntcId('Q990502')])->update(['host_nation_id' => ntcId('Q990100')]);

    expect(ntcTextsOf('stage'))->toBe(['Reached the final of the 1994 FIFA World Cup'])
        ->and(ntcTextsOf('host'))->toBe(['Hosted the 1998 FIFA World Cup'])
        ->and(ntcTextsOf('shootout'))->toBe(['Won a penalty shoot-out against Freedonia at the 2000 UEFA European Championship'])
        ->and(ntcTextsOf('result'))->toBe(['Beat Sylvania 3-0 at the 1996 UEFA European Championship'])
        // Honour is the best known edition of those left: 1996 is taken by the result clue.
        ->and(ntcTextsOf('honour'))->toBe(['Won the 1990 FIFA World Cup']);

    // The only win is at the edition of the shootout: no result clue.
    FootballMatch::query()->whereIn('source_ref', [ntcMatchRef('1996', 10), ntcMatchRef('2000', 21)])->delete();
    expect(ntcTextsOf('result'))->toBe([]);
});

it('gives an exit clue for a quarter-final, round of 16 or group stage exit of an edition not won and not in doubt', function () {
    ntcSync([ntcEdition('Q990512', 'Q260858', '2000', 1, ['Q990200', 'Q990220'], 'Q990200')], [ntcFinal('2000', 'Q990220', 'Q990200', 20)]);

    expect(ntcTextsOf('exit'))->toBe([]);

    ntcStage('Q990503', Stage::QuarterFinal);
    expect(ntcTextsOf('exit'))->toBe(['Went out in the quarter-finals of the 2002 FIFA World Cup'])
        ->and(ntcClue('Went out in the quarter-finals of the 2002 FIFA World Cup')->match)->toBe(['rule' => 'exit', 'edition' => 'Q990503', 'stage' => 'quarter_final']);

    ntcStage('Q990503', Stage::RoundOf16);
    expect(ntcTextsOf('exit'))->toBe(['Went out in the round of 16 of the 2002 FIFA World Cup']);

    ntcStage('Q990503', Stage::Group);
    expect(ntcTextsOf('exit'))->toBe(['Went out in the group stage of the 2002 FIFA World Cup']);

    // The least known of two, and neither a semi-final or final, nor an edition won, nor a disputed one gives one.
    ntcStage('Q990501', Stage::Group);
    ntcStage('Q990502', Stage::SemiFinal);
    ntcStage('Q990510', Stage::Group);
    ntcStage('Q990512', Stage::Group);
    expect(ntcTextsOf('exit'))->toBe(['Went out in the group stage of the 1994 FIFA World Cup']);

    // A conflicting row of the team gives none.
    ntcStage('Q990501', Stage::Group, Confirmation::Conflicting);
    expect(ntcTextsOf('exit'))->toBe(['Went out in the group stage of the 2002 FIFA World Cup']);

    ntcStage('Q990503', Stage::Group, Confirmation::Conflicting);
    expect(ntcTextsOf('exit'))->toBe([]);
});

it('gives a host clue for the least known edition the nation hosted, not a conflicting one nor one not ended', function () {
    ntcSync();

    expect(ntcTextsOf('host'))->toBe([]);

    $hosted = fn (string $edition, array $changes = []) => Edition::query()->where('entity_id', ntcId($edition))->update(['host_nation_id' => ntcId('Q990100'), ...$changes]);
    $hosted('Q990503');
    expect(ntcTextsOf('host'))->toBe(['Hosted the 2002 FIFA World Cup'])
        ->and(ntcTextsOf('host', 'Q990120'))->toBe([]);

    $hosted('Q990502');
    expect(ntcTextsOf('host'))->toBe(['Hosted the 1998 FIFA World Cup']);

    $hosted('Q990502', ['confirmation' => Confirmation::Conflicting]);
    expect(ntcTextsOf('host'))->toBe(['Hosted the 2002 FIFA World Cup'])
        ->and(array_map(fn (Clue $clue) => $clue->text, array_filter(ntcCandidate(asOfYear: 2002)->clues, fn (Clue $clue) => $clue->type === 'host')))->toBe([]);
});

it('gives a shootout clue only for a shootout the nation won, against a national team, at an edition that ended and is not in doubt', function () {
    ntcSync(
        [ntcEdition('Q990512', 'Q260858', '2000', 5, ['Q990200', 'Q990220'], 'Q990200')],
        [ntcMatch('1996', 'Q990200', 'Q990220', [1, 1], 10), ntcMatch('1996', 'Q990220', 'Q990200', [0, 0], 11, '06-16'), ntcMatch('2000', 'Q990200', 'Q990220', [2, 2], 12), ntcFinal('2000', 'Q990220', 'Q990200', 13)],
    );

    expect(ntcTextsOf('shootout'))->toBe([]);

    // A lost shootout is the other team's clue.
    ntcShootout('1996', 10, 'Q990220');
    expect(ntcTextsOf('shootout'))->toBe([])
        ->and(ntcTextsOf('shootout', 'Q990120'))->toBe(['Won a penalty shoot-out against Ruritania at the 1996 UEFA European Championship']);

    ntcShootout('1996', 10, 'Q990200');
    expect(ntcTextsOf('shootout'))->toBe(['Won a penalty shoot-out against Sylvania at the 1996 UEFA European Championship']);

    // The least known edition of two; the 2000 winner is disputed, so it is not one.
    ntcShootout('2000', 12, 'Q990200');
    expect(ntcTextsOf('shootout'))->toBe(['Won a penalty shoot-out against Sylvania at the 1996 UEFA European Championship']);

    ntcShootout('1996', 11, 'Q990200', Confirmation::Conflicting);
    FootballMatch::query()->where('source_ref', ntcMatchRef('1996', 10))->update(['confirmation' => Confirmation::Conflicting]);
    expect(ntcTextsOf('shootout'))->toBe([]);

    FootballMatch::query()->where('source_ref', ntcMatchRef('1996', 10))->update(['confirmation' => Confirmation::Single, 'edition_id' => null]);
    expect(ntcTextsOf('shootout'))->toBe([]);

    FootballMatch::query()->where('source_ref', ntcMatchRef('1996', 10))->update(['edition_id' => ntcId('Q990511')]);
    expect(ntcTextsOf('shootout'))->toBe(['Won a penalty shoot-out against Sylvania at the 1996 UEFA European Championship'])
        ->and(array_map(fn (Clue $clue) => $clue->text, array_filter(ntcCandidate(asOfYear: 1996)->clues, fn (Clue $clue) => $clue->type === 'shootout')))->toBe([]);
});

it('gives a final clue for the least known final, won by goals, won on penalties or lost', function () {
    // The 1992 final is also a win, so it is the result clue's: its edition and opponent are taken.
    ntcSync(
        [ntcEdition('Q990512', 'Q260858', '2000', 5, ['Q990200', 'Q990220'])],
        [ntcFinal('1992', 'Q990200', 'Q990230', 10), ntcFinal('2000', 'Q990220', 'Q990200', 11)],
    );

    expect(ntcTextsOf('result'))->toBe(['Beat Genovia 2-1 at the 1992 UEFA European Championship'])
        ->and(ntcTextsOf('final'))->toBe(['Lost the final of the 2000 UEFA European Championship to Sylvania'])
        ->and(ntcClue('Lost the final of the 2000 UEFA European Championship to Sylvania')->match)
        ->toBe(['rule' => 'final', 'edition' => 'Q990512', 'opponent' => 'Q990120', 'won' => 0])
        // Sylvania's win in that final is its result clue, which takes the edition and the opponent first.
        ->and(ntcTextsOf('result', 'Q990120'))->toBe(['Beat Ruritania 2-1 at the 2000 UEFA European Championship'])
        ->and(ntcTextsOf('final', 'Q990120'))->toBe([]);

    // A won final decided by the shootout has no score to name.
    $final = fn (array $changes) => FootballMatch::query()->where('source_ref', ntcMatchRef('2000', 11))->update($changes);
    $final(['home_score' => 1, 'away_score' => 1, 'home_pens' => 2, 'away_pens' => 4]);
    expect(ntcTextsOf('final'))->toBe(['Beat Sylvania on penalties in the final of the 2000 UEFA European Championship'])
        ->and(ntcClue('Beat Sylvania on penalties in the final of the 2000 UEFA European Championship')->match)
        ->toBe(['rule' => 'final', 'edition' => 'Q990512', 'opponent' => 'Q990120', 'won' => 1]);

    // A tie with no penalties and no shootout row has no winner.
    $final(['home_pens' => null, 'away_pens' => null]);
    expect(ntcTextsOf('final'))->toBe([]);

    // Only a match of round Final that is not conflicting.
    $final(['home_score' => 2, 'away_score' => 1, 'round' => 'Semi-final']);
    expect(ntcTextsOf('final'))->toBe([]);

    $final(['round' => 'Final']);
    expect(ntcTextsOf('final'))->toBe(['Lost the final of the 2000 UEFA European Championship to Sylvania']);

    $final(['confirmation' => Confirmation::Conflicting]);
    expect(ntcTextsOf('final'))->toBe([]);
});

it('names an edition of the Euro by a UEFA nation without the UEFA clue, and keeps it for any other edition or confederation', function () {
    ntcSync();
    // No World Cup honour: the only edition clue is the best known Euro the team won.
    app(EntityWriter::class)->replaceHonours(ntcId('Q990500'), []);

    expect(ntcTextsOf('honour'))->toBe(['Won the 1996 UEFA European Championship'])
        ->and(ntcTextsOf('confederation'))->toBe([]);

    // An edition of a competition open to every confederation says nothing about UEFA.
    ntcStage('Q990501', Stage::Final);
    expect(ntcTextsOf('stage'))->toBe(['Reached the final of the 1994 FIFA World Cup'])
        ->and(ntcTextsOf('confederation'))->toBe(['A member of UEFA']);

    EditionTeam::query()->where('edition_id', ntcId('Q990501'))->where('team_id', ntcId('Q990200'))->update(['stage' => null]);
    expect(ntcTextsOf('confederation'))->toBe([]);

    // The Euro says nothing about the members of another confederation.
    Nation::query()->where('entity_id', ntcId('Q990100'))->update(['confederation' => 'CAF']);
    expect(ntcTextsOf('confederation'))->toBe(['A member of CAF']);

    // With no edition clue at all it stays.
    Nation::query()->where('entity_id', ntcId('Q990100'))->update(['confederation' => 'UEFA']);
    app(EntityWriter::class)->replaceHonours(ntcId('Q990510'), []);
    app(EntityWriter::class)->replaceHonours(ntcId('Q990511'), []);
    expect(ntcTextsOf('honour'))->toBe([])
        ->and(ntcTextsOf('confederation'))->toBe(['A member of UEFA']);
});

it('gives a stage clue only for a final or semi-final of an edition the team did not win and that is not in doubt', function () {
    ntcSync();

    expect(ntcTextsOf('stage'))->toBe([]);

    ntcStage('Q990503', Stage::SemiFinal);
    expect(ntcTextsOf('stage'))->toBe(['Reached the semi-finals of the 2002 FIFA World Cup']);

    // The least known of two is the clue.
    ntcStage('Q990502', Stage::Final);
    expect(ntcTextsOf('stage'))->toBe(['Reached the final of the 1998 FIFA World Cup']);

    // A group stage row says nothing, and an edition the team won is the honour clue.
    ntcStage('Q990502', Stage::Group);
    ntcStage('Q990510', Stage::Final);
    expect(ntcTextsOf('stage'))->toBe(['Reached the semi-finals of the 2002 FIFA World Cup']);

    // A conflicting row of the team gives no clue.
    ntcStage('Q990503', Stage::SemiFinal, Confirmation::Conflicting);
    expect(ntcTextsOf('stage'))->toBe([]);
});

it('gives no stage clue from an edition whose winner the sources disagree on, nor from one not ended', function () {
    ntcSync([ntcEdition('Q990512', 'Q260858', '2000', 1, ['Q990200', 'Q990220'], 'Q990200')], [ntcFinal('2000', 'Q990220', 'Q990200', 20)]);
    ntcStage('Q990512', Stage::Final, team: 'Q990220');
    ntcStage('Q990503', Stage::Final);

    expect(ntcTextsOf('stage', 'Q990120'))->toBe([])
        ->and(ntcTextsOf('stage'))->toBe(['Reached the final of the 2002 FIFA World Cup']);

    // 2002 ends in 2002, not before it.
    expect(array_map(fn (Clue $clue) => $clue->text, array_filter(ntcCandidate(asOfYear: 2002)->clues, fn (Clue $clue) => $clue->type === 'stage')))->toBe([]);
});

it('gives a result clue for the widest win of the nation, its own goals first, and none for a draw or a defeat', function () {
    ntcSync(matches: [
        ntcMatch('1996', 'Q990200', 'Q990220', [3, 0], 10, '06-20'),
        // An away win by 5: the widest of Ruritania.
        ntcMatch('1996', 'Q990220', 'Q990200', [0, 5], 11),
        ntcMatch('1996', 'Q990200', 'Q990220', [4, 1], 12, '06-14'),
        // Sylvania's win by 3, and its win by 9 below, are its clue, not Ruritania's.
        ntcMatch('1996', 'Q990200', 'Q990220', [1, 4], 13, '06-13'),
        // A draw and a defeat count for nothing.
        ntcMatch('1996', 'Q990200', 'Q990220', [2, 2], 14, '06-16'),
        ntcMatch('1996', 'Q990220', 'Q990200', [9, 0], 15, '06-17'),
    ]);

    expect(ntcTextsOf('result'))->toBe(['Beat Sylvania 5-0 at the 1996 UEFA European Championship'])
        ->and(ntcClue('Beat Sylvania 5-0 at the 1996 UEFA European Championship')->fact)->toBe('match:'.ntcMatchRef('1996', 11))
        ->and(ntcTextsOf('result', 'Q990120'))->toBe(['Beat Ruritania 9-0 at the 1996 UEFA European Championship']);
});

it('breaks a tie of the margin by the goals, then the earlier day', function () {
    ntcSync(matches: [
        ntcMatch('1996', 'Q990200', 'Q990220', [3, 0], 10, '06-20'),
        ntcMatch('1996', 'Q990200', 'Q990220', [4, 1], 12, '06-14'),
        ntcMatch('1996', 'Q990220', 'Q990200', [0, 3], 13, '06-13'),
    ]);

    expect(ntcTextsOf('result'))->toBe(['Beat Sylvania 4-1 at the 1996 UEFA European Championship']);

    FootballMatch::query()->where('source_ref', ntcMatchRef('1996', 12))->update(['home_score' => 3, 'away_score' => 0]);

    // Three matches of margin 3 and three goals: the earliest day wins.
    expect(ntcTextsOf('result'))->toBe(['Beat Sylvania 3-0 at the 1996 UEFA European Championship']);
});

it('gives no result clue from a conflicting match, an edition not ended, a disputed edition or a match outside an edition', function () {
    ntcSync(
        [ntcEdition('Q990512', 'Q260858', '2000', 1, ['Q990200', 'Q990220'], 'Q990200')],
        [ntcMatch('1996', 'Q990200', 'Q990220', [4, 0], 11), ntcFinal('2000', 'Q990220', 'Q990200', 20), ntcMatch('2000', 'Q990200', 'Q990220', [6, 0], 21)],
    );

    // The 2000 winner is disputed: its matches say nothing.
    expect(ntcTextsOf('result'))->toBe(['Beat Sylvania 4-0 at the 1996 UEFA European Championship'])
        ->and(array_map(fn (Clue $clue) => $clue->text, array_filter(ntcCandidate(asOfYear: 1996)->clues, fn (Clue $clue) => $clue->type === 'result')))->toBe([]);

    FootballMatch::query()->where('source_ref', ntcMatchRef('1996', 11))->update(['confirmation' => Confirmation::Conflicting]);
    expect(ntcTextsOf('result'))->toBe([]);

    FootballMatch::query()->where('source_ref', ntcMatchRef('1996', 11))->update(['confirmation' => Confirmation::Single, 'edition_id' => null]);
    expect(ntcTextsOf('result'))->toBe([]);
});

it('cites the match row of the result clue', function () {
    ntcSync(matches: [ntcMatch('1996', 'Q990200', 'Q990220', [4, 0], 11)]);

    expect(ntcClue('Beat Sylvania 4-0 at the 1996 UEFA European Championship')->sources)->toBe([
        ['url' => 'https://github.com/openfootball/euro/blob/'.str_repeat('a', 40).'/1996/euro.txt#L11', 'note' => 'openfootball match: '.ntcMatchRef('1996', 11).', retrieved 2026-12-01'],
    ]);
});

it('states no goal count that cannot be true and uses the next scorer', function () {
    ntcSync();

    // Bob Beta, a forward: 571 goals in 61 caps.
    Spell::query()->where('person_id', ntcId('Q990300'))->update(['league_apps' => 61, 'league_goals' => 571]);
    expect(ntcTextsOf('scorer'))->toBe(['Ann Alpha scored 2 goals for them']);

    // A defender who scored in more than half of his caps is no scorer either: 7 goals in 12 caps.
    Person::query()->where('entity_id', ntcId('Q990301'))->update(['position' => Position::Defender]);
    Spell::query()->where('person_id', ntcId('Q990301'))->update(['league_goals' => 7]);
    expect(ntcTextsOf('scorer'))->toBe(['Dee Delta scored 5 goals for them']);

    // 6 goals in 12 caps is as many as a defender may have.
    Spell::query()->where('person_id', ntcId('Q990301'))->update(['league_goals' => 6]);
    expect(ntcTextsOf('scorer'))->toBe(['Ann Alpha scored 6 goals for them']);
});

it('gives a scorer clue for the least known player who scored, not for one without a goal', function () {
    ntcSync();
    expect(ntcTextsOf('scorer'))->toBe(['Bob Beta scored 1 goal for them']);

    // Bob and Ann tie on sitelinks (the lower QID number first): without Bob's goal Ann is next.
    Spell::query()->where('person_id', ntcId('Q990300'))->update(['league_goals' => 0]);
    expect(ntcTextsOf('scorer'))->toBe(['Ann Alpha scored 2 goals for them']);

    Spell::query()->where('person_id', ntcId('Q990301'))->update(['league_goals' => null]);
    expect(ntcTextsOf('scorer'))->toBe(['Dee Delta scored 5 goals for them']);

    // Cy Gamma is the caps player, and Dee the only other player with a goal.
    Spell::query()->where('person_id', ntcId('Q990303'))->update(['league_goals' => null]);
    expect(ntcTextsOf('scorer'))->toBe([])
        ->and(ntcTextsOf('caps'))->toBe(['Cy Gamma won 1,234 caps for them']);
});

it('cites the rows and the Wikidata pages the clues stand on', function () {
    ntcSync();

    $item = fn (string $qid) => "https://www.wikidata.org/wiki/$qid";
    $row = fn (string $subject, string $property, string $ref) => [['url' => $item($subject), 'note' => "Wikidata $property: $subject\$$ref, retrieved 2026-12-01"]];
    $column = fn (string $qid, string $property) => [['url' => $item($qid), 'note' => "Wikidata $property: $qid"]];

    expect(ntcClue('Bob Beta scored 1 goal for them')->sources)->toBe($row('Q990300', 'P54', 'spell'))
        ->and(ntcClue('Cy Gamma won 1,234 caps for them')->sources)->toBe($row('Q990302', 'P54', 'spell'))
        ->and(ntcClue('Won the 1990 FIFA World Cup')->sources)->toBe($row('Q990500', 'P1346', 'winner'))
        ->and(ntcClue('A member of UEFA')->sources)->toBe($column('Q990100', 'P463'))
        ->and(ntcClue('Home of Ruritania United')->sources)->toBe($column('Q990401', 'P159, P131, P17'))
        ->and(ntcClue('Its FIFA code is RUR')->sources)->toBe($column('Q990100', 'P3441'));

    ntcStage('Q990503', Stage::SemiFinal);
    ntcStage('Q990502', Stage::QuarterFinal);
    Edition::query()->where('entity_id', ntcId('Q990501'))->update(['host_nation_id' => ntcId('Q990100')]);

    expect(ntcClue('Reached the semi-finals of the 2002 FIFA World Cup')->sources)->toBe($row('Q990503', 'P1923', 'team-Q990200'))
        ->and(ntcClue('Went out in the quarter-finals of the 1998 FIFA World Cup')->sources)->toBe($row('Q990502', 'P1923', 'team-Q990200'))
        ->and(ntcClue('Hosted the 1994 FIFA World Cup')->sources)->toBe($row('Q990501', 'P17', 'edition'));
});

it('cites the match and shootout rows of the shootout and final clues', function () {
    ntcSync([ntcEdition('Q990512', 'Q260858', '2000', 5, ['Q990200', 'Q990230'])], [ntcMatch('1996', 'Q990200', 'Q990220', [1, 1], 11), ntcFinal('2000', 'Q990230', 'Q990200', 12)]);
    ntcShootout('1996', 11, 'Q990200');

    $sha = str_repeat('a', 40);

    expect(ntcClue('Won a penalty shoot-out against Sylvania at the 1996 UEFA European Championship')->sources)->toBe([
        ['url' => "https://github.com/openfootball/euro/blob/$sha/1996/euro.txt#L11", 'note' => 'openfootball shootout: '.ntcMatchRef('1996', 11).', retrieved 2026-12-01'],
    ])
        ->and(ntcClue('Lost the final of the 2000 UEFA European Championship to Genovia')->sources)->toBe([
            ['url' => "https://github.com/openfootball/euro/blob/$sha/2000/euro.txt#L12", 'note' => 'openfootball match: '.ntcMatchRef('2000', 12).', retrieved 2026-12-01'],
        ]);
});

it('cites both sources of a confirmed winner', function () {
    ntcSync(matches: [ntcFinal('1996', 'Q990200', 'Q990220', 10)]);
    // The honour clue is the best known edition not taken: with the 1990 honour gone and the 1996 match no final and no
    // win, 1996 is left to it.
    FootballMatch::query()->where('source_ref', ntcMatchRef('1996', 10))->update(['round' => 'Semi-final', 'home_score' => 1, 'away_score' => 1]);
    app(EntityWriter::class)->replaceHonours(ntcId('Q990500'), []);

    $ref = 'openfootball/euro@'.str_repeat('a', 40).':1996/euro.txt#L10';

    expect(Honour::query()->where('confirmation', Confirmation::Confirmed)->count())->toBe(1)
        ->and(ntcClue('Won the 1996 UEFA European Championship')->sources)->toBe([
            ['url' => 'https://www.wikidata.org/wiki/Q990511', 'note' => 'Wikidata P1346: Q990511$winner, retrieved 2026-12-01'],
            ['url' => 'https://github.com/openfootball/euro/blob/'.str_repeat('a', 40).'/1996/euro.txt#L10', 'note' => "openfootball winner: $ref, retrieved 2026-12-01"],
        ]);
});

it('gives no clue from a winner the sources disagree on, nor a stage or exit for the edition it names', function () {
    ntcSync(
        [ntcEdition('Q990512', 'Q260858', '2000', 1, ['Q990200', 'Q990220'], 'Q990200')],
        [ntcFinal('2000', 'Q990220', 'Q990200', 20)],
    );

    expect(Honour::query()->where('confirmation', Confirmation::Conflicting)->count())->toBe(1)
        // 1990 is the best known of the editions Ruritania won that are not in dispute.
        ->and(ntcTextsOf('honour'))->toBe(['Won the 1990 FIFA World Cup'])
        ->and(ntcTextsOf('honour', 'Q990120'))->toBe([]);

    ntcStage('Q990512', Stage::Group);
    ntcStage('Q990512', Stage::Final, team: 'Q990220');
    expect(ntcTextsOf('exit'))->toBe([])
        ->and(ntcTextsOf('stage', 'Q990120'))->toBe([]);
});

it('gives no winner of an edition one of whose winner rows is conflicting', function () {
    ntcSync();
    $edition = ntcId('Q990510');
    $held = EntityWriter::honourRow(Honour::query()->where('edition_id', $edition)->firstOrFail());
    app(EntityWriter::class)->replaceHonours($edition, [
        $held,
        [...$held, 'winner_id' => ntcId('Q990220'), 'confirmation' => Confirmation::Conflicting],
    ]);

    expect(ntcTextsOf('honour'))->toBe(['Won the 1990 FIFA World Cup'])
        ->and(ntcTextsOf('honour', 'Q990120'))->toBe([]);
});

it('uses single, confirmed and unmarked spells and no conflicting one', function () {
    ntcSync();
    expect(ntcTextsOf('scorer'))->toBe(['Bob Beta scored 1 goal for them']);

    ntcSpellConfirmation('Q990300', null);
    expect(ntcTextsOf('scorer'))->toBe(['Bob Beta scored 1 goal for them']);

    ntcSpellConfirmation('Q990300', Confirmation::Confirmed);
    expect(ntcTextsOf('scorer'))->toBe(['Bob Beta scored 1 goal for them']);

    ntcSpellConfirmation('Q990300', Confirmation::Conflicting);
    expect(ntcTextsOf('scorer'))->toBe(['Ann Alpha scored 2 goals for them']);
});

it('picks the same person for no two clues', function () {
    ntcSync();

    // With only one person at or above the threshold there is no second player clue.
    $clues = collect(ntcCandidates(player: 150))->firstOrFail()->clues;
    $players = array_values(array_map(fn (Clue $clue) => [$clue->type, $clue->text], array_filter($clues, fn (Clue $clue) => str_ends_with($clue->text, 'for them'))));

    expect($players)->toBe([['scorer', 'Dee Delta scored 5 goals for them'], ['caps', 'Cy Gamma won 1,234 caps for them']])
        ->and(collect(ntcCandidates(player: 151))->firstOrFail()->clues)->each(fn ($clue) => $clue->text->not->toEndWith('for them'));
});

it('takes only editions that ended before the as-of year', function () {
    ntcSync(matches: [ntcMatch('1996', 'Q990200', 'Q990220', [4, 0], 11)]);
    ntcStage('Q990502', Stage::Final);
    Edition::query()->where('entity_id', ntcId('Q990503'))->update(['host_nation_id' => ntcId('Q990100')]);

    // 1998 and 2002 have not ended before 1996, and neither has the 1996 Euro itself.
    expect(ntcTexts(asOfYear: 1997))->toContain('Beat Sylvania 4-0 at the 1996 UEFA European Championship', 'Won the 1990 FIFA World Cup')
        ->not->toContain('Reached the final of the 1998 FIFA World Cup', 'Hosted the 2002 FIFA World Cup')
        ->and(ntcTexts(asOfYear: 1996))->not->toContain('Beat Sylvania 4-0 at the 1996 UEFA European Championship')
        ->and(array_filter(ntcCandidate()->clues, fn (Clue $clue) => $clue->type === 'stage'))->not->toBe([]);

    $named = array_filter(ntcCandidate(asOfYear: null)->clues, fn (Clue $clue) => array_filter($clue->keys, fn (string $key) => str_starts_with($key, 'edition:')) !== []);

    expect($named)->toBe([])
        ->and(ntcTexts(asOfYear: null))->toContain('Bob Beta scored 1 goal for them', 'Its FIFA code is RUR', 'A member of UEFA');
});

it('leaves out what a nation has no value for', function () {
    ntcSync();

    expect(array_map(fn (Clue $clue) => $clue->type, ntcCandidate('Q990120')->clues))->toBe(['club']);
});
