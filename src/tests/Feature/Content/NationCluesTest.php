<?php

use App\Catalogue\EntityWriter;
use App\Content\Generation\Clue;
use App\Content\Generation\NationClues;
use App\Content\Generation\StepCandidate;
use App\Enums\Confirmation;
use App\Enums\Position;
use App\Enums\Stage;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\FootballMatch;
use App\Models\Honour;
use App\Models\Nation;
use App\Models\Person;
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

it('words every row of the ladder, with the sitelinks, tags and fact of what a clue names', function () {
    ntcSync(matches: [ntcMatch('1996', 'Q990200', 'Q990220', [4, 0], 11)]);
    ntcStage('Q990502', Stage::Final);

    expect(array_map(fn (Clue $clue) => [$clue->type, $clue->rank, $clue->text, $clue->sitelinks, $clue->tags, $clue->fact], ntcCandidate()->clues))->toBe([
        ['scorer', 1, 'Bob Beta scored 1 goal for them', 50, ['Q990200', 'Q990100'], 'scorer:Q990300'],
        // 1994 and 1998 have the fewest sitelinks of the editions not won; 1998 is the stage clue, so 1994 is the appearance.
        ['appearance', 2, 'Played at the 1994 FIFA World Cup', 20, ['Q19317'], 'edition:Q990501'],
        ['stage', 3, 'Reached the final of the 1998 FIFA World Cup', 20, ['Q19317'], 'edition:Q990502'],
        ['confederation', 4, 'A member of UEFA', 0, [], 'confederation'],
        ['result', 5, 'Beat Sylvania 4-0 at the 1996 UEFA European Championship', 60, ['Q260858'], 'match:'.ntcMatchRef('1996', 11)],
        ['honour', 6, 'Won the 1992 UEFA European Championship', 15, ['Q260858'], 'edition:Q990510'],
        ['honour', 6, 'Won the 1996 UEFA European Championship', 25, ['Q260858'], 'edition:Q990511'],
        ['club', 7, 'Home of Ruritania United', 80, ['Q990401'], 'club:Q990401'],
        ['caps', 8, 'Cy Gamma won 1,234 caps for them', 150, ['Q990200', 'Q990100'], 'caps:Q990302'],
        ['fifa_code', 9, 'Its FIFA code is RUR', 0, [], 'fifa_code'],
    ]);
});

it('gives one clue of each type but honour, never one fact twice and never a scorer who is the caps player', function () {
    ntcSync(matches: [ntcMatch('1996', 'Q990200', 'Q990220', [4, 0], 11)]);
    ntcStage('Q990501', Stage::Final);
    ntcStage('Q990502', Stage::SemiFinal);

    $clues = ntcCandidate()->clues;
    $types = array_count_values(array_map(fn (Clue $clue) => $clue->type, $clues));
    $facts = array_map(fn (Clue $clue) => $clue->fact, $clues);

    expect($types)->toBe(['scorer' => 1, 'appearance' => 1, 'stage' => 1, 'confederation' => 1, 'result' => 1, 'honour' => 2, 'club' => 1, 'caps' => 1, 'fifa_code' => 1])
        ->and($facts)->toBe(array_values(array_unique($facts)))
        ->and(array_filter($facts, fn (string $fact) => $fact === ''))->toBe([])
        // 1994 is the least known final, so the appearance names another edition.
        ->and(ntcTextsOf('stage'))->toBe(['Reached the final of the 1994 FIFA World Cup'])
        ->and(ntcTextsOf('appearance'))->toBe(['Played at the 1998 FIFA World Cup'])
        // Cy Gamma is the best known player, so he is the caps clue and not the scorer.
        ->and(ntcTextsOf('caps'))->toBe(['Cy Gamma won 1,234 caps for them'])
        ->and(ntcTextsOf('scorer'))->toBe(['Bob Beta scored 1 goal for them']);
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

it('gives no appearance clue for the edition the result clue names', function () {
    // 2004 has the fewest sitelinks of the editions Ruritania did not win, so it would be the appearance clue.
    ntcSync(
        [ntcEdition('Q990513', 'Q260858', '2004', 1, ['Q990200', 'Q990220'])],
        [ntcMatch('2004', 'Q990200', 'Q990220', [4, 0], 11)],
    );

    expect(ntcTextsOf('result'))->toBe(['Beat Sylvania 4-0 at the 2004 UEFA European Championship'])
        ->and(ntcTextsOf('appearance'))->toBe(['Played at the 1994 FIFA World Cup']);

    // With no other edition to name, it has no appearance clue at all.
    EditionTeam::query()->where('team_id', ntcId('Q990200'))->where('edition_id', '!=', ntcId('Q990513'))->delete();

    expect(ntcTextsOf('result'))->toBe(['Beat Sylvania 4-0 at the 2004 UEFA European Championship'])
        ->and(ntcTextsOf('appearance'))->toBe([]);
});

it('names an appearance at the Euro of a UEFA nation only when it has no other, and then leaves out the UEFA clue', function () {
    // 2004 has the fewest sitelinks of the editions Ruritania did not win: without the rule it is the appearance clue.
    ntcSync([ntcEdition('Q990513', 'Q260858', '2004', 1, ['Q990200', 'Q990220'])]);

    // Only UEFA members play the Euro, so the confederation clue would add nothing: the World Cup appearance is named.
    expect(ntcTextsOf('appearance'))->toBe(['Played at the 1994 FIFA World Cup'])
        ->and(ntcTextsOf('confederation'))->toBe(['A member of UEFA']);

    // No other appearance: the Euro one stays and the confederation clue goes.
    EditionTeam::query()->where('team_id', ntcId('Q990200'))->whereIn('edition_id', [ntcId('Q990501'), ntcId('Q990502'), ntcId('Q990503')])->delete();

    expect(ntcTextsOf('appearance'))->toBe(['Played at the 2004 UEFA European Championship'])
        ->and(ntcTextsOf('confederation'))->toBe([]);

    // The Euro says nothing about the members of another confederation, which keeps both.
    Nation::query()->where('entity_id', ntcId('Q990100'))->update(['confederation' => 'CAF']);

    expect(ntcTextsOf('appearance'))->toBe(['Played at the 2004 UEFA European Championship'])
        ->and(ntcTextsOf('confederation'))->toBe(['A member of CAF']);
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
        ->and(ntcClue('Played at the 1994 FIFA World Cup')->sources)->toBe($row('Q990501', 'P1923', 'team-Q990200'))
        ->and(ntcClue('Won the 1992 UEFA European Championship')->sources)->toBe($row('Q990510', 'P1346', 'winner'))
        ->and(ntcClue('A member of UEFA')->sources)->toBe($column('Q990100', 'P463'))
        ->and(ntcClue('Home of Ruritania United')->sources)->toBe($column('Q990401', 'P159, P131, P17'))
        ->and(ntcClue('Its FIFA code is RUR')->sources)->toBe($column('Q990100', 'P3441'));

    ntcStage('Q990503', Stage::SemiFinal);

    expect(ntcClue('Reached the semi-finals of the 2002 FIFA World Cup')->sources)->toBe($row('Q990503', 'P1923', 'team-Q990200'));
});

it('cites both sources of a confirmed winner', function () {
    ntcSync(matches: [ntcFinal('1996', 'Q990200', 'Q990220', 10)]);

    $ref = 'openfootball/euro@'.str_repeat('a', 40).':1996/euro.txt#L10';

    expect(Honour::query()->where('confirmation', Confirmation::Confirmed)->count())->toBe(1)
        ->and(ntcClue('Won the 1996 UEFA European Championship')->sources)->toBe([
            ['url' => 'https://www.wikidata.org/wiki/Q990511', 'note' => 'Wikidata P1346: Q990511$winner, retrieved 2026-12-01'],
            ['url' => 'https://github.com/openfootball/euro/blob/'.str_repeat('a', 40).'/1996/euro.txt#L10', 'note' => "openfootball winner: $ref, retrieved 2026-12-01"],
        ]);
});

it('gives no clue from a winner the sources disagree on, nor an appearance for the team it names', function () {
    ntcSync(
        [ntcEdition('Q990512', 'Q260858', '2000', 1, ['Q990200', 'Q990220'], 'Q990200')],
        [ntcFinal('2000', 'Q990220', 'Q990200', 20)],
    );

    expect(Honour::query()->where('confirmation', Confirmation::Conflicting)->count())->toBe(1)
        ->and(ntcTextsOf('honour'))->toBe(['Won the 1992 UEFA European Championship', 'Won the 1996 UEFA European Championship'])
        ->and(ntcTextsOf('appearance'))->toBe(['Played at the 1994 FIFA World Cup'])
        ->and(ntcTextsOf('honour', 'Q990120'))->toBe([])
        // The other team's part in that edition is not in dispute.
        ->and(ntcTextsOf('appearance', 'Q990120'))->toBe(['Played at the 2000 UEFA European Championship']);
});

it('gives no winner of an edition one of whose winner rows is conflicting', function () {
    ntcSync();
    $edition = ntcId('Q990510');
    $held = EntityWriter::honourRow(Honour::query()->where('edition_id', $edition)->firstOrFail());
    app(EntityWriter::class)->replaceHonours($edition, [
        $held,
        [...$held, 'winner_id' => ntcId('Q990220'), 'confirmation' => Confirmation::Conflicting],
    ]);

    expect(ntcTextsOf('honour'))->toBe(['Won the 1996 UEFA European Championship', 'Won the 1990 FIFA World Cup'])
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

it('gives no appearance from a conflicting edition team', function () {
    ntcSync();
    $edition = ntcId('Q990501');
    $rows = EditionTeam::query()->where('edition_id', $edition)->get()
        ->map(fn (EditionTeam $team) => [...EntityWriter::editionTeamRow($team), 'confirmation' => Confirmation::Conflicting])->all();
    app(EntityWriter::class)->replaceEditionTeams($edition, $rows);

    expect(ntcTextsOf('appearance'))->toBe(['Played at the 1998 FIFA World Cup']);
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
    ntcSync();

    expect(ntcTexts(asOfYear: 1996))->toContain('Played at the 1994 FIFA World Cup', 'Won the 1992 UEFA European Championship', 'Won the 1990 FIFA World Cup')
        ->not->toContain('Played at the 1998 FIFA World Cup', 'Won the 1996 UEFA European Championship')
        ->and(array_filter(ntcTexts(asOfYear: null), fn (string $text) => str_contains($text, 'at the') || str_starts_with($text, 'Won the')))->toBe([])
        ->and(ntcTexts(asOfYear: null))->toContain('Bob Beta scored 1 goal for them', 'Its FIFA code is RUR');
});

it('leaves out what a nation has no value for', function () {
    ntcSync();

    expect(array_map(fn (Clue $clue) => $clue->type, ntcCandidate('Q990120')->clues))->toBe(['appearance', 'club']);
});
