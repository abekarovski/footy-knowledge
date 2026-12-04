<?php

use App\Catalogue\EntityWriter;
use App\Content\Generation\Clue;
use App\Content\Generation\NationClues;
use App\Content\Generation\Sitelinks;
use App\Content\Generation\StepCandidate;
use App\Enums\Confirmation;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\Honour;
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
function ntcSpell(string $person, ?int $caps, string $team = 'Q990200', ?string $end = '2000', string $ref = 'spell'): array
{
    return [
        'team' => $team, 'start' => '1990', 'end' => $end, 'loan' => false, 'league_apps' => $caps, 'league_goals' => null,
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
            ntcPerson('Q990300', 'Bob Beta', 50, [ntcSpell('Q990300', 1)]),
            ntcPerson('Q990301', 'Ann Alpha', 50, [ntcSpell('Q990301', 12)]),
            ntcPerson('Q990302', 'Cy Gamma', 150, [ntcSpell('Q990302', 1234)]),
            ntcPerson('Q990303', 'Dee Delta', 150, [ntcSpell('Q990303', 40)]),
            ntcPerson('Q990305', 'Wilma Women', 500, [ntcSpell('Q990305', 90, 'Q990202')]),
            ntcPerson('Q990306', 'Carl Clubonly', 600, [ntcSpell('Q990306', 300, 'Q990400')]),
        ],
        'openfootball/matches' => $matches,
    ];

    $dir = CatalogueFixture::counted(array_map(fn (array $rows) => fn () => $rows, $lines), from: '../empty');
    config(['content.catalogue_path' => $dir]);
    test()->artisan('catalogue:sync', ['--path' => $dir, '--force' => true])->assertSuccessful();
}

/** @return list<StepCandidate> */
function ntcCandidates(?int $asOfYear = 2026, int $nation = 60, int $player = 50): array
{
    return app(NationClues::class)->candidates(['nation' => $nation, 'player' => $player], $asOfYear, Sitelinks::read((string) config('content.catalogue_path')));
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

    $players = array_filter(ntcCandidate()->clues, fn (Clue $clue) => in_array($clue->type, ['first_player', 'top_player'], true));

    expect(array_values(array_map(fn (Clue $clue) => $clue->text, $players)))->toBe($texts);
})->with([
    '30 years' => [2020, ['Bob Beta won 1 cap for them', 'Cy Gamma won 1,234 caps for them']],
    '31 years' => [2021, ['Ann Alpha won 12 caps for them', 'Dee Delta won 40 caps for them']],
]);

it('words every row of the ladder, with the sitelinks and tags of what a clue names', function () {
    ntcSync();

    expect(array_map(fn (Clue $clue) => [$clue->type, $clue->rank, $clue->text, $clue->sitelinks, $clue->tags], ntcCandidate()->clues))->toBe([
        ['first_player', 1, 'Bob Beta won 1 cap for them', 50, ['Q990200', 'Q990100']],
        // 1994 and 1998 have the fewest sitelinks of the editions not won; 2002 has more.
        ['appearance', 2, 'Played at the 1994 FIFA World Cup', 20, ['Q19317']],
        ['appearance', 2, 'Played at the 1998 FIFA World Cup', 20, ['Q19317']],
        ['honour', 3, 'Won the 1992 UEFA European Championship', 15, ['Q260858']],
        ['honour', 3, 'Won the 1996 UEFA European Championship', 25, ['Q260858']],
        ['confederation', 4, 'A member of UEFA', 0, []],
        ['club', 5, 'Home of Ruritania United', 80, ['Q990401']],
        ['top_player', 6, 'Cy Gamma won 1,234 caps for them', 150, ['Q990200', 'Q990100']],
        ['fifa_code', 7, 'Its FIFA code is RUR', 0, []],
    ]);
});

it('cites the rows and the Wikidata pages the clues stand on', function () {
    ntcSync();

    $item = fn (string $qid) => "https://www.wikidata.org/wiki/$qid";
    $row = fn (string $subject, string $property, string $ref) => [['url' => $item($subject), 'note' => "Wikidata $property: $subject\$$ref, retrieved 2026-12-01"]];
    $column = fn (string $qid, string $property) => [['url' => $item($qid), 'note' => "Wikidata $property: $qid"]];

    expect(ntcClue('Bob Beta won 1 cap for them')->sources)->toBe($row('Q990300', 'P54', 'spell'))
        ->and(ntcClue('Played at the 1994 FIFA World Cup')->sources)->toBe($row('Q990501', 'P1923', 'team-Q990200'))
        ->and(ntcClue('Won the 1992 UEFA European Championship')->sources)->toBe($row('Q990510', 'P1346', 'winner'))
        ->and(ntcClue('A member of UEFA')->sources)->toBe($column('Q990100', 'P463'))
        ->and(ntcClue('Home of Ruritania United')->sources)->toBe($column('Q990401', 'P159, P131, P17'))
        ->and(ntcClue('Its FIFA code is RUR')->sources)->toBe($column('Q990100', 'P3441'));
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
        ->and(ntcTextsOf('appearance'))->toBe(['Played at the 1994 FIFA World Cup', 'Played at the 1998 FIFA World Cup'])
        ->and(ntcTextsOf('honour', 'Q990120'))->toBe([])
        // The other team's part in that edition is not in dispute.
        ->and(ntcTextsOf('appearance', 'Q990120'))->toBe(['Played at the 2000 UEFA European Championship', 'Played at the 1994 FIFA World Cup']);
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
    expect(ntcTextsOf('first_player'))->toBe(['Bob Beta won 1 cap for them']);

    ntcSpellConfirmation('Q990300', null);
    expect(ntcTextsOf('first_player'))->toBe(['Bob Beta won 1 cap for them']);

    ntcSpellConfirmation('Q990300', Confirmation::Confirmed);
    expect(ntcTextsOf('first_player'))->toBe(['Bob Beta won 1 cap for them']);

    ntcSpellConfirmation('Q990300', Confirmation::Conflicting);
    expect(ntcTextsOf('first_player'))->toBe(['Ann Alpha won 12 caps for them']);
});

it('gives no appearance from a conflicting edition team', function () {
    ntcSync();
    $edition = ntcId('Q990501');
    $rows = EditionTeam::query()->where('edition_id', $edition)->get()
        ->map(fn (EditionTeam $team) => [...EntityWriter::editionTeamRow($team), 'confirmation' => Confirmation::Conflicting])->all();
    app(EntityWriter::class)->replaceEditionTeams($edition, $rows);

    expect(ntcTextsOf('appearance'))->toBe(['Played at the 1998 FIFA World Cup', 'Played at the 2002 FIFA World Cup']);
});

it('picks the same person for no two clues', function () {
    ntcSync();

    // With only one person at or above the threshold there is no second player clue.
    $clues = collect(ntcCandidates(player: 150))->firstOrFail()->clues;
    $players = array_values(array_map(fn (Clue $clue) => [$clue->type, $clue->text], array_filter($clues, fn (Clue $clue) => str_ends_with($clue->text, 'for them'))));

    expect($players)->toBe([['first_player', 'Cy Gamma won 1,234 caps for them'], ['top_player', 'Dee Delta won 40 caps for them']])
        ->and(collect(ntcCandidates(player: 151))->firstOrFail()->clues)->each(fn ($clue) => $clue->text->not->toEndWith('for them'));
});

it('takes only editions that ended before the as-of year', function () {
    ntcSync();

    expect(ntcTexts(asOfYear: 1996))->toContain('Played at the 1994 FIFA World Cup', 'Won the 1992 UEFA European Championship', 'Won the 1990 FIFA World Cup')
        ->not->toContain('Played at the 1998 FIFA World Cup', 'Won the 1996 UEFA European Championship')
        ->and(array_filter(ntcTexts(asOfYear: null), fn (string $text) => str_contains($text, 'at the') || str_starts_with($text, 'Won the')))->toBe([])
        ->and(ntcTexts(asOfYear: null))->toContain('Bob Beta won 1 cap for them', 'Its FIFA code is RUR');
});

it('leaves out what a nation has no value for', function () {
    ntcSync();

    expect(array_map(fn (Clue $clue) => $clue->type, ntcCandidate('Q990120')->clues))->toBe(['appearance', 'appearance', 'club']);
});
