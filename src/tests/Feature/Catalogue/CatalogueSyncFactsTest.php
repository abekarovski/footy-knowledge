<?php

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\CatalogueSync;
use App\Catalogue\EntityWriter;
use App\Catalogue\Fetch\SnapshotWriter;
use App\Catalogue\Reconciler;
use App\Content\ContentPack;
use App\Content\ContentSync;
use App\Content\SyncReport;
use App\Enums\AliasType;
use App\Enums\CompetitionType;
use App\Enums\Confirmation;
use App\Enums\DatePrecision;
use App\Enums\EntityKind;
use App\Enums\FactSource;
use App\Enums\SpellRole;
use App\Enums\TeamGender;
use App\Models\Competition;
use App\Models\Edition;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\EntityAlias;
use App\Models\FootballMatch;
use App\Models\Goal;
use App\Models\Honour;
use App\Models\NationalTeam;
use App\Models\Person;
use App\Models\Shootout;
use App\Models\Spell;
use App\Models\Squad;
use App\Models\TeamName;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\CatalogueFixture;
use Tests\Fixtures\ContentPackFixture;

// catalogue:sync of the files #24 adds: national teams, competitions, editions and their teams, squads and honours,
// team names, matches, goals and shootouts, from the valid fixture snapshot (tests/Fixtures/catalogue/snapshot/valid):
// the 2022 World Cup semi-final and final in openfootball and martj42, a 2015-16 league of three clubs, a 2008 Champions
// League final in openfootball only, two martj42-only matches (1986 and a 2019 friendly with a shootout).

// The live pack's hand-written files: no test here reads a generated item, and each sync would load them.
beforeEach(function () {
    config(['content.path' => ContentPackFixture::liveWithoutGenerated()]);
});

afterEach(function () {
    CatalogueFixture::cleanup();
    ContentPackFixture::cleanup();
});

/**
 * Syncs a copy of the valid fixture snapshot with $changes applied.
 *
 * @param  array<string, (callable(list<array<string, mixed>>): list<mixed>)|null>  $changes
 */
function snapSync(array $changes = [], bool $dryRun = false): SyncReport
{
    return app(CatalogueSync::class)->run(CatalogueSnapshot::load(CatalogueFixture::make($changes)), $dryRun);
}

function snapId(string $qid): int
{
    return (int) Entity::query()->where('wikidata_qid', $qid)->value('id');
}

/** The match played on $day between two teams (QIDs). */
function snapMatch(string $day, string $home, string $away): FootballMatch
{
    return FootballMatch::query()->where('played_on', $day)->where('home_team_id', snapId($home))->where('away_team_id', snapId($away))->firstOrFail();
}

/**
 * @param  list<array<string, mixed>>  $lines
 * @param  callable(array<string, mixed>): array<string, mixed>  $change
 * @return list<array<string, mixed>>
 */
function snapChange(array $lines, int $index, callable $change): array
{
    $lines[$index] = $change($lines[$index]);

    return $lines;
}

/**
 * @param  list<array<string, mixed>>  $lines
 * @return list<array<string, mixed>>
 */
function snapWithout(array $lines, int $index): array
{
    unset($lines[$index]);

    return array_values($lines);
}

/** The SQL of every insert, update and delete $callback sent. @return list<string> */
function snapWrites(Closure $callback): array
{
    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    $callback();

    return $writes;
}

// The fixture

it('has every fixture file in the committed format of SnapshotWriter', function () {
    foreach (['valid', '../empty'] as $set) {
        foreach (array_keys(SnapshotWriter::KEYS) as $file) {
            $path = CatalogueFixture::DIR."/$set/$file.jsonl";
            expect(is_file($path))->toBeTrue("$set/$file.jsonl");
            $rows = array_map(
                fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
                array_values(array_filter(explode("\n", (string) file_get_contents($path)), fn (string $line) => $line !== '')),
            );
            expect(SnapshotWriter::encode($file, $rows))->toBe((string) file_get_contents($path), "$set/$file.jsonl");
        }
    }
});

it('loads the valid fixture with zero errors and every new file', function () {
    $snapshot = CatalogueSnapshot::load(CatalogueFixture::make());
    $snapshot->checkDatabase();

    expect($snapshot->errors())->toBe([]);
    foreach (['national_teams' => 7, 'competitions' => 4, 'editions' => 3, 'team_names' => 3, 'names' => 6, 'openfootball/matches' => 9,
        'openfootball/goals' => 11, 'openfootball/squads' => 6, 'martj42/matches' => 4, 'martj42/goals' => 8, 'martj42/shootouts' => 2,
        'martj42/team_names' => 2, 'review' => 2, 'identity-overrides' => 1] as $file => $count) {
        expect($snapshot->lines($file))->toHaveCount($count, $file);
    }
});

// National teams, competitions, editions

it('writes the national teams, the competitions and the editions as entities', function () {
    $report = snapSync();

    $argentina = NationalTeam::query()->findOrFail(snapId('Q79800'));
    expect($report->count('national_teams', SyncReport::CREATED))->toBe(7)
        ->and($report->count('competitions', SyncReport::CREATED))->toBe(4)
        ->and($report->count('editions', SyncReport::CREATED))->toBe(3)
        ->and(Entity::query()->where('wikidata_qid', 'Q79800')->firstOrFail()->kind)->toBe(EntityKind::NationalTeam)
        ->and(Entity::query()->where('wikidata_qid', 'Q79800')->firstOrFail()->name)->toBe('Argentina national football team')
        ->and($argentina->gender)->toBe(TeamGender::Men)
        ->and($argentina->nation_id)->toBe(snapId('Q414'))
        ->and(NationalTeam::query()->findOrFail(snapId('Q990402'))->gender)->toBe(TeamGender::Women)
        ->and(Competition::query()->findOrFail(snapId('Q9448'))->type)->toBe(CompetitionType::League)
        ->and(Competition::query()->findOrFail(snapId('Q9448'))->nation_id)->toBe(snapId('Q21'))
        ->and(Competition::query()->findOrFail(snapId('Q19317'))->nation_id)->toBeNull();
});

it('writes an edition with its competition, season, dates with precision and provenance', function () {
    snapSync();

    $worldCup = Edition::query()->findOrFail(snapId('Q284163'));
    $champions = Edition::query()->findOrFail(snapId('Q990502'));
    expect(Entity::query()->findOrFail($worldCup->entity_id)->name)->toBe('2022 FIFA World Cup')
        ->and(Entity::query()->findOrFail($champions->entity_id)->name)->toBe('2007-08 UEFA Champions League')
        ->and($worldCup->competition_id)->toBe(snapId('Q19317'))
        ->and($worldCup->season)->toBe('2022')
        ->and([$worldCup->first_year, $worldCup->last_year])->toBe([2022, 2022])
        ->and([$champions->first_year, $champions->last_year])->toBe([2007, 2008])
        ->and($worldCup->started_on?->format('Y-m-d'))->toBe('2022-11-20')
        ->and([$worldCup->started_year, $worldCup->started_month, $worldCup->started_precision])->toBe([2022, 11, DatePrecision::Day])
        // A month-precision start is never widened to a day.
        ->and($champions->started_on)->toBeNull()
        ->and([$champions->started_year, $champions->started_month, $champions->started_precision])->toBe([2007, 7, DatePrecision::Month])
        ->and($champions->ended_on?->format('Y-m-d'))->toBe('2008-05-21')
        ->and([$worldCup->source, $worldCup->source_ref, $worldCup->retrieved_at?->format('Y-m-d'), $worldCup->confirmation])
        ->toBe([FactSource::Wikidata, 'Q284163$06EE0983-AE23-4B50-8814-83B8BD64D77B', '2026-12-01', Confirmation::Single]);
});

it('keeps the name of a pack competition and takes the snapshot name of another', function () {
    $pack = ContentPack::load(config('content.path'));
    app(ContentSync::class)->run($pack);

    snapSync(['competitions' => fn (array $lines) => array_map(fn (array $l) => [...$l, 'name' => 'Wikidata '.$l['name']], $lines)]);

    expect(Entity::query()->where('wikidata_qid', 'Q19317')->value('name'))->toBe('FIFA World Cup')
        ->and(Entity::query()->where('wikidata_qid', 'Q324867')->value('name'))->toBe('Wikidata La Liga')
        // The edition is named after the pack's competition name.
        ->and(Entity::query()->where('wikidata_qid', 'Q284163')->value('name'))->toBe('2022 FIFA World Cup');
});

it('gives a stored edition without a QID its QID instead of creating a second one', function () {
    $writer = app(EntityWriter::class);
    $competition = $writer->syncCatalogue(EntityKind::Competition, 'Q19317', 'FIFA World Cup', ['type' => CompetitionType::International], false);
    $edition = $writer->create(EntityKind::Edition, '2022 FIFA World Cup', ['competition_id' => $competition->id, 'season' => '2022']);

    $report = snapSync();

    // The adopted edition is updated, the other two are created.
    expect(Edition::query()->count())->toBe(3)
        ->and([$report->count('editions', SyncReport::CREATED), $report->count('editions', SyncReport::UPDATED)])->toBe([2, 1])
        ->and(Entity::query()->where('wikidata_qid', 'Q284163')->value('id'))->toBe($edition->id)
        ->and(Edition::query()->findOrFail($edition->id)->started_on?->format('Y-m-d'))->toBe('2022-11-20')
        // The adopted row gets the sitelinks in the same run, so a second run changes nothing.
        ->and(Entity::query()->findOrFail($edition->id)->sitelinks)->toBe(40)
        ->and(snapSync()->changed())->toBeFalse();
});

it('reports the openfootball matches that have no edition, per competition and season, in the report and the command output', function () {
    // The 2015-16 league and the 2007-08 Champions League have no edition in editions.jsonl: 6 and 1 matches.
    $changes = ['editions' => fn (array $lines) => array_values(array_filter($lines, fn (array $l) => $l['qid'] === 'Q284163'))];

    $report = snapSync($changes);

    expect($report->notes())->toBe(['matches without an edition: champions_league 2007-08: 1, premier_league 2015-16: 6'])
        ->and(FootballMatch::query()->whereNull('edition_id')->where('source', FactSource::Openfootball)->count())->toBe(7);
    $this->artisan('catalogue:sync', ['--dry-run' => true, '--path' => CatalogueFixture::make($changes)])
        ->expectsOutputToContain('matches without an edition: champions_league 2007-08: 1, premier_league 2015-16: 6')
        ->assertSuccessful();

    // With every edition there is no note.
    expect(snapSync([], true)->notes())->toBe([]);
});

it('keeps the aliases of a stored edition without a QID when it adopts the QID', function () {
    $writer = app(EntityWriter::class);
    $competition = $writer->syncCatalogue(EntityKind::Competition, 'Q19317', 'FIFA World Cup', ['type' => CompetitionType::International], false);
    $edition = $writer->create(EntityKind::Edition, '2022 FIFA World Cup', ['competition_id' => $competition->id, 'season' => '2022'], [
        ['alias' => 'Qatar 2022', 'type' => AliasType::Nickname], ['alias' => 'WC 2022', 'type' => AliasType::Short],
    ]);

    snapSync();

    expect(Entity::query()->where('wikidata_qid', 'Q284163')->value('id'))->toBe($edition->id)
        ->and(EntityAlias::query()->where('entity_id', $edition->id)->orderBy('alias')->get(['alias', 'type'])->map(fn (EntityAlias $a) => [$a->alias, $a->type])->all())
        ->toBe([['2022 FIFA World Cup', AliasType::Name], ['Qatar 2022', AliasType::Nickname], ['WC 2022', AliasType::Short]]);
});

// People and spells

it('writes born with its precision and the spells with team kind, precision, league apps and goals and provenance', function () {
    snapSync();

    $keeper = Person::query()->findOrFail(snapId('Q990301'));
    $messi = Person::query()->findOrFail(snapId('Q615'));
    expect([$keeper->born_on, $keeper->born_year, $keeper->born_month, $keeper->born_precision])->toBe([null, 1990, null, DatePrecision::Year])
        ->and([$messi->born_on?->format('Y-m-d'), $messi->born_year, $messi->born_month, $messi->born_precision])->toBe(['1987-06-24', 1987, 6, DatePrecision::Day]);

    $paris = Spell::query()->where('person_id', snapId('Q21621995'))->where('team_id', snapId('Q483020'))->firstOrFail();
    expect($paris->team_kind)->toBe(EntityKind::Club)
        ->and($paris->started_on)->toBeNull()
        ->and([$paris->started_year, $paris->started_month, $paris->started_precision])->toBe([2017, 8, DatePrecision::Month])
        ->and([$paris->ended_year, $paris->ended_month, $paris->ended_precision])->toBe([2024, 6, DatePrecision::Month])
        ->and([$paris->league_apps, $paris->league_goals])->toBe([178, 162])
        ->and([$paris->source, $paris->source_ref, $paris->retrieved_at?->format('Y-m-d'), $paris->confirmation])
        ->toBe([FactSource::Wikidata, 'Q21621995$fixture-spell-1', '2026-12-01', Confirmation::Single]);

    $france = Spell::query()->where('person_id', snapId('Q21621995'))->where('team_id', snapId('Q47774'))->firstOrFail();
    expect($france->team_kind)->toBe(EntityKind::NationalTeam)
        ->and([$france->started_year, $france->started_precision, $france->ended_year, $france->ended_precision])->toBe([2017, DatePrecision::Year, null, null])
        ->and([$france->league_apps, $france->league_goals])->toBe([107, 67])
        ->and(Spell::query()->where('role', SpellRole::Player)->count())->toBe(45);
});

it('refuses a spell at a team that is neither a club nor a national team', function () {
    $dir = CatalogueFixture::make(['people' => fn (array $lines) => snapChange($lines, 0, fn (array $l) => [...$l, 'spells' => [
        [...$l['spells'][0], 'team' => 'Q21'],
    ]])]);

    expect(CatalogueSnapshot::load($dir)->errors())->toBe(['people.jsonl line 1 (Q615): spell 1 has unknown team "Q21"']);
});

// Team names

it('writes the team names of both sources, one confirmed when both give the same name and range', function () {
    snapSync();

    $germany = TeamName::query()->where('team_id', snapId('Q43310'))->firstOrFail();
    $madrid = TeamName::query()->where('team_id', snapId('Q8682'))->firstOrFail();
    $land = TeamName::query()->where('team_id', snapId('Q990401'))->firstOrFail();
    expect(TeamName::query()->count())->toBe(4)
        ->and($germany->name)->toBe('West Germany')
        ->and($germany->team_kind)->toBe(EntityKind::NationalTeam)
        ->and([$germany->valid_from_on?->format('Y-m-d'), $germany->valid_from_precision, $germany->valid_to_on?->format('Y-m-d'), $germany->valid_to_precision])
        ->toBe(['1949-05-23', DatePrecision::Day, '1990-10-03', DatePrecision::Day])
        ->and([$germany->source, $germany->source_ref, $germany->second_source, $germany->second_source_ref, $germany->confirmation])
        ->toBe([FactSource::Wikidata, 'Q713750$fixture-founded Q713750$fixture-dissolved', FactSource::Martj42,
            'martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd:former_names.csv#L50', Confirmation::Confirmed])
        ->and($germany->second_retrieved_at?->format('Y-m-d'))->toBe('2026-12-02')
        // Year-precision ends are never widened to a day.
        ->and([$madrid->valid_from_on, $madrid->valid_from_year, $madrid->valid_from_precision, $madrid->valid_to_year, $madrid->valid_to_precision])
        ->toBe([null, 1902, DatePrecision::Year, 1920, DatePrecision::Year])
        ->and([$land->source, $land->confirmation, $land->second_source])->toBe([FactSource::Martj42, Confirmation::Single, null]);
});

// Matches

it('writes a match both sources give with both refs, the score after extra time and the martj42 details', function () {
    snapSync();

    $final = snapMatch('2022-12-18', 'Q79800', 'Q47774');
    expect($final->home_team_kind)->toBe(EntityKind::NationalTeam)
        ->and([$final->home_score, $final->away_score])->toBe([3, 3])
        ->and([$final->home_ht, $final->away_ht])->toBe([2, 0])
        ->and([$final->home_et, $final->away_et])->toBe([3, 3])
        ->and([$final->home_pens, $final->away_pens])->toBe([4, 2])
        ->and([$final->round, $final->tournament, $final->city, $final->country, $final->neutral])->toBe(['Final', 'FIFA World Cup', 'Lusail', 'Qatar', true])
        ->and($final->edition_id)->toBe(snapId('Q284163'))
        ->and([$final->source, $final->second_source, $final->confirmation])->toBe([FactSource::Openfootball, FactSource::Martj42, Confirmation::Confirmed])
        ->and($final->source_ref)->toBe('openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:2022/worldcup-full.json#/matches/63')
        ->and($final->second_source_ref)->toBe('martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd:results.csv#L44001')
        ->and([$final->retrieved_at->format('Y-m-d'), $final->second_retrieved_at?->format('Y-m-d')])->toBe(['2026-12-01', '2026-12-02']);

    $semi = snapMatch('2022-12-13', 'Q79800', 'Q134479');
    expect([$semi->home_score, $semi->away_score, $semi->home_et, $semi->home_pens])->toBe([3, 0, null, null])
        ->and($semi->confirmation)->toBe(Confirmation::Confirmed);
});

it('writes a martj42 international and an openfootball league and Champions League match with one source', function () {
    snapSync();

    $old = snapMatch('1986-06-29', 'Q79800', 'Q43310');
    expect([$old->home_score, $old->away_score, $old->tournament, $old->city, $old->neutral, $old->edition_id])->toBe([3, 2, 'FIFA World Cup', 'Mexico City', false, null])
        ->and([$old->source, $old->second_source, $old->second_source_ref, $old->confirmation])->toBe([FactSource::Martj42, null, null, Confirmation::Single]);

    $league = snapMatch('2015-08-15', 'Q9616', 'Q1130849');
    expect([$league->home_score, $league->away_score, $league->home_ht, $league->round, $league->tournament, $league->city])->toBe([3, 0, 1, 'Matchday 2', null, null])
        ->and($league->edition_id)->toBe(snapId('Q990501'))
        ->and($league->home_team_kind)->toBe(EntityKind::Club)
        ->and([$league->source, $league->confirmation])->toBe([FactSource::Openfootball, Confirmation::Single]);

    // The Champions League final: score after extra time 1-1, shootout 6-5; the match sits in the Champions League edition.
    $final = snapMatch('2008-05-21', 'Q18656', 'Q9616');
    expect([$final->home_score, $final->home_et, $final->home_pens, $final->away_pens])->toBe([1, 1, 6, 5])
        ->and($final->edition_id)->toBe(snapId('Q990502'))
        ->and(FootballMatch::query()->count())->toBe(11);
});

it('takes the score of the pair it stores from the sources whatever the side the second source lists first', function () {
    // martj42 lists the final the other way round: France v Argentina 3-3 is the same match.
    snapSync(['martj42/matches' => fn (array $lines) => snapChange($lines, 3, fn (array $l) => [...$l, 'home' => 'Q47774', 'away' => 'Q79800'])]);

    expect(FootballMatch::query()->count())->toBe(11)
        ->and(snapMatch('2022-12-18', 'Q79800', 'Q47774')->confirmation)->toBe(Confirmation::Confirmed);
});

it('writes a match the sources score differently with the openfootball values, both refs and the conflicting confirmation', function () {
    $report = snapSync(['martj42/matches' => fn (array $lines) => snapChange($lines, 2, fn (array $l) => [...$l, 'score' => [3, 1]])]);

    $semi = snapMatch('2022-12-13', 'Q79800', 'Q134479');
    expect([$semi->home_score, $semi->away_score])->toBe([3, 0])
        ->and([$semi->source, $semi->second_source, $semi->confirmation])->toBe([FactSource::Openfootball, FactSource::Martj42, Confirmation::Conflicting])
        ->and($semi->second_source_ref)->toEndWith('results.csv#L44000')
        ->and($report->count('matches', SyncReport::CREATED))->toBe(11);
});

// Goals

it('writes the goals with person, minute, stoppage, penalty and their confirmation', function () {
    snapSync();

    $final = snapMatch('2022-12-18', 'Q79800', 'Q47774');
    $goals = Goal::query()->where('match_id', $final->id)->orderBy('minute')->get();
    expect($goals)->toHaveCount(6)
        ->and($goals->pluck('minute')->all())->toBe([23, 36, 80, 81, 108, 118])
        ->and($goals->pluck('penalty')->all())->toBe([true, false, true, false, false, true])
        ->and($goals->pluck('confirmation')->unique()->values()->all())->toBe([Confirmation::Confirmed])
        ->and($goals[0]->person_id)->toBe(snapId('Q615'))
        ->and($goals[0]->team_id)->toBe(snapId('Q79800'))
        ->and($goals[0]->team_kind)->toBe(EntityKind::NationalTeam)
        ->and($goals[2]->person_id)->toBe(snapId('Q21621995'))
        ->and($goals[0]->scorer_name)->toBe('Lionel Messi')
        ->and([$goals[0]->source, $goals[0]->second_source, $goals[0]->second_retrieved_at?->format('Y-m-d')])->toBe([FactSource::Openfootball, FactSource::Martj42, '2026-12-02'])
        ->and($goals[0]->source_ref)->toEndWith('worldcup-full.json#/matches/63/goals1/0')
        ->and($goals[0]->second_source_ref)->toEndWith('goalscorers.csv#L9010');
});

it('counts a goal one source gives as single and one the sources give another scorer for as conflicting', function () {
    snapSync();

    $semi = snapMatch('2022-12-13', 'Q79800', 'Q134479');
    $goals = Goal::query()->where('match_id', $semi->id)->orderBy('minute')->get();
    expect($goals->pluck('minute')->all())->toBe([34, 39, 69])
        ->and($goals->pluck('confirmation')->all())->toBe([Confirmation::Confirmed, Confirmation::Single, Confirmation::Conflicting])
        // The conflicting goal is written with the primary source's scorer and both refs; it is never confirmed.
        ->and($goals[2]->person_id)->toBe(snapId('Q990302'))
        ->and($goals[2]->second_source)->toBe(FactSource::Martj42)
        ->and($goals[2]->second_source_ref)->toEndWith('goalscorers.csv#L9001')
        ->and($goals[1]->second_source)->toBeNull();
});

it('keeps the scorer name of a goal with no person and the stoppage time', function () {
    snapSync();

    $goals = Goal::query()->where('match_id', snapMatch('2008-05-21', 'Q18656', 'Q9616')->id)->orderBy('minute')->get();
    expect($goals->pluck('scorer_name')->all())->toBe(['Cristiano Ronaldo', 'Frank Lampard'])
        ->and($goals->pluck('person_id')->all())->toBe([null, null])
        ->and($goals->pluck('stoppage')->all())->toBe([null, 1])
        ->and($goals->pluck('team_kind')->unique()->values()->all())->toBe([EntityKind::Club])
        ->and(Goal::query()->count())->toBe(11);
});

it('never confirms a goal whose scorer is unknown on one side', function () {
    snapSync(['martj42/goals' => fn (array $lines) => snapChange($lines, 2, fn (array $l) => [...$l, 'scorer' => null])]);

    $final = snapMatch('2022-12-18', 'Q79800', 'Q47774');
    $first = Goal::query()->where('match_id', $final->id)->where('minute', 23)->firstOrFail();
    expect($first->confirmation)->not->toBe(Confirmation::Confirmed);
});

// Shootouts

it('writes the shootouts: confirmed with the first shooter, single from martj42 and from openfootball alone', function () {
    snapSync();

    $final = Shootout::query()->where('match_id', snapMatch('2022-12-18', 'Q79800', 'Q47774')->id)->firstOrFail();
    $friendly = Shootout::query()->where('match_id', snapMatch('2019-03-26', 'Q47762', 'Q990401')->id)->firstOrFail();
    $champions = Shootout::query()->where('match_id', snapMatch('2008-05-21', 'Q18656', 'Q9616')->id)->firstOrFail();
    expect(Shootout::query()->count())->toBe(3)
        ->and([$final->winner_team_id, $final->winner_team_kind, $final->first_shooter_team_id, $final->confirmation])
        ->toBe([snapId('Q79800'), EntityKind::NationalTeam, snapId('Q47774'), Confirmation::Confirmed])
        ->and([$final->source, $final->second_source])->toBe([FactSource::Openfootball, FactSource::Martj42])
        ->and([$friendly->winner_team_id, $friendly->first_shooter_team_id, $friendly->source, $friendly->confirmation])
        ->toBe([snapId('Q47762'), snapId('Q990401'), FactSource::Martj42, Confirmation::Single])
        ->and([$champions->winner_team_id, $champions->winner_team_kind, $champions->first_shooter_team_id, $champions->source, $champions->confirmation])
        ->toBe([snapId('Q18656'), EntityKind::Club, null, FactSource::Openfootball, Confirmation::Single]);
});

// Honours and edition teams

it('writes the season winners: confirmed when openfootball and Wikidata agree', function () {
    snapSync();

    $rows = Honour::query()->orderBy('edition_id')->get();
    expect($rows)->toHaveCount(3);
    $worldCup = Honour::query()->where('edition_id', snapId('Q284163'))->firstOrFail();
    $league = Honour::query()->where('edition_id', snapId('Q990501'))->firstOrFail();
    expect($worldCup->winner_id)->toBe(snapId('Q79800'))
        ->and([$worldCup->source, $worldCup->second_source, $worldCup->confirmation])->toBe([FactSource::Wikidata, FactSource::Openfootball, Confirmation::Confirmed])
        ->and($worldCup->source_ref)->toBe('Q284163$fbd3c248-4fbb-0f70-7d3b-adaf95e80999')
        ->and($worldCup->second_source_ref)->toEndWith('worldcup-full.json#/matches/63')
        // A league season has no single line: its second ref is the file the table was computed from.
        ->and($league->winner_id)->toBe(snapId('Q9616'))
        ->and($league->confirmation)->toBe(Confirmation::Confirmed)
        ->and($league->second_source_ref)->toBe('openfootball/football.json@e6744429ee395bc86f247348c6184bb08d4eb361:2015-16/en.1.json')
        ->and(Honour::query()->where('edition_id', snapId('Q990502'))->firstOrFail()->winner_id)->toBe(snapId('Q18656'));
});

it('writes a winner the sources disagree on with the Wikidata team and the conflicting confirmation', function () {
    snapSync(['editions' => fn (array $lines) => snapChange($lines, 1, fn (array $l) => [...$l, 'winner' => ['team' => 'Q9617', 'ref' => 'Q990501$other']])]);

    $league = Honour::query()->where('edition_id', snapId('Q990501'))->firstOrFail();
    expect($league->winner_id)->toBe(snapId('Q9617'))
        ->and([$league->source, $league->second_source, $league->confirmation])->toBe([FactSource::Wikidata, FactSource::Openfootball, Confirmation::Conflicting]);
});

/** Edits to the 2015-16 openfootball matches by their number in en.1.json: number => [score, half time]. */
function snapResults(array $results): Closure
{
    $league = 'openfootball/football.json@e6744429ee395bc86f247348c6184bb08d4eb361:2015-16/en.1.json';

    return fn (array $lines) => array_map(function (array $l) use ($results, $league) {
        foreach ($results as $number => [$score, $ht]) {
            if ($l['ref'] === "$league#/matches/$number") {
                return [...$l, 'score' => $score, 'ht' => $ht];
            }
        }

        return $l;
    }, $lines);
}

it('ranks a league table by points, then goal difference, then goals scored: level on points, the better goal difference wins', function () {
    // Chelsea (Q9616) and Arsenal (Q9617) finish on 8 points; Arsenal 6-1 (+5) against Chelsea 5-1 (+4), as City over
    // United in 2011-12 (89 points each, +64 against +56). Wikidata names Arsenal the winner too.
    snapSync([
        'openfootball/matches' => snapResults([0 => [[1, 1], [0, 0]], 2 => [[0, 1], [0, 0]], 3 => [[0, 0], [0, 0]], 4 => [[4, 0], [2, 0]]]),
        'editions' => fn (array $lines) => snapChange($lines, 1, fn (array $l) => [...$l, 'winner' => ['team' => 'Q9617', 'ref' => 'Q990501$fixture-winner']]),
    ]);

    $honour = Honour::query()->where('edition_id', snapId('Q990501'))->firstOrFail();
    $team = fn (string $qid) => EditionTeam::query()->where('edition_id', snapId('Q990501'))->where('team_id', snapId($qid))->firstOrFail();
    expect([$team('Q9616')->points, $team('Q9617')->points, $team('Q1130849')->points])->toBe([8, 8, 0])
        ->and([$team('Q9617')->goals_for, $team('Q9617')->goals_against, $team('Q9616')->goals_for, $team('Q9616')->goals_against])->toBe([6, 1, 5, 1])
        ->and([$team('Q9617')->position, $team('Q9616')->position, $team('Q1130849')->position])->toBe([1, 2, 3])
        ->and($honour->winner_id)->toBe(snapId('Q9617'))
        ->and([$honour->confirmation, $honour->second_source])->toBe([Confirmation::Confirmed, FactSource::Openfootball]);
});

/**
 * The 2015-16 fixture league as another competition, with the results of a 2006-07 La Liga: X (Q9617) and Y (Q9616)
 * finish on 7 points, Z (Q1130849) on 3. Y has the better goal difference (+9 against +1); X took 4 points from
 * their two matches (1-0, 1-1) against Y's 1.
 *
 * @return array<string, Closure>
 */
function snapHeadToHead(string $competition, string $qid): array
{
    $results = snapResults([0 => [[1, 0], [0, 0]], 1 => [[5, 0], [0, 0]], 2 => [[0, 1], [0, 0]], 3 => [[1, 1], [0, 0]], 4 => [[0, 1], [0, 0]], 5 => [[0, 5], [0, 0]]]);

    return [
        'openfootball/matches' => fn (array $lines) => array_map(fn (array $l) => $l['season'] === '2015-16' ? [...$l, 'competition' => $competition] : $l, $results($lines)),
        'editions' => fn (array $lines) => snapChange($lines, 1, fn (array $l) => [...$l, 'competition' => $qid]),
    ];
}

it('ranks a La Liga table by the head-to-head matches before the overall goal difference and reports a winner Wikidata does not name', function () {
    // Real Madrid and Barcelona 2006-07: level on points, Barcelona the better goal difference, Real Madrid ahead
    // head-to-head. Wikidata's winner here is Y (Q9616), the team a goal-difference table would name.
    $sync = app(CatalogueSync::class);
    $sync->run(CatalogueSnapshot::load(CatalogueFixture::make(snapHeadToHead('la_liga', 'Q324867'))));

    $team = fn (string $qid) => EditionTeam::query()->where('edition_id', snapId('Q990501'))->where('team_id', snapId($qid))->firstOrFail();
    expect([$team('Q9617')->points, $team('Q9616')->points, $team('Q1130849')->points])->toBe([7, 7, 3])
        ->and([$team('Q9617')->position, $team('Q9616')->position, $team('Q1130849')->position])->toBe([1, 2, 3]);

    // The conflict is kept and counted, never overwritten: Wikidata's winner with both sources and "conflicting".
    $honour = Honour::query()->where('edition_id', snapId('Q990501'))->firstOrFail();
    expect($honour->winner_id)->toBe(snapId('Q9616'))
        ->and([$honour->source, $honour->second_source, $honour->confirmation])->toBe([FactSource::Wikidata, FactSource::Openfootball, Confirmation::Conflicting])
        ->and($sync->confirmations()['honours'][Reconciler::CONFLICTING] ?? null)->toBeGreaterThanOrEqual(1);
});

it('gives no position and no winner to Serie A teams level on points for first place from 2022-23, and ranks them by head-to-head before', function () {
    // The play-off match between the two is not in the data; before 2022-23 the head-to-head order decides the title.
    $change = function (int $year) {
        $shift = fn (?string $day) => $day === null ? null : str_replace(['2015', '2016'], [(string) $year, (string) ($year + 1)], $day);
        $base = snapHeadToHead('serie_a', 'Q15804');

        return [
            'competitions' => fn (array $lines) => [$lines[0], ['qid' => 'Q15804', 'name' => 'Serie A', 'type' => 'league', 'nation' => 'Q38', 'sitelinks' => 40], ...array_slice($lines, 1)],
            'openfootball/matches' => fn (array $lines) => array_map(fn (array $l) => $l['season'] === '2015-16' ? [...$l, 'season' => sprintf('%d-%02d', $year, ($year + 1) % 100), 'date' => $shift($l['date'])] : $l, $base['openfootball/matches']($lines)),
            'editions' => fn (array $lines) => snapChange($lines, 1, fn (array $l) => [
                ...$l, 'competition' => 'Q15804', 'season' => sprintf('%d-%02d', $year, ($year + 1) % 100), 'start' => $shift($l['start']), 'end' => $shift($l['end']),
            ]),
        ];
    };
    $team = fn (string $qid) => EditionTeam::query()->where('edition_id', snapId('Q990501'))->where('team_id', snapId($qid))->firstOrFail();

    snapSync($change(2022));
    expect([$team('Q9617')->position, $team('Q9616')->position, $team('Q1130849')->position])->toBe([null, null, 3])
        ->and(Honour::query()->where('edition_id', snapId('Q990501'))->firstOrFail()->confirmation)->toBe(Confirmation::Single);

    DB::table('honours')->delete();
    snapSync($change(2021));
    expect([$team('Q9617')->position, $team('Q9616')->position, $team('Q1130849')->position])->toBe([1, 2, 3]);
});

it('ranks the same results of a Premier League table by the overall goal difference', function () {
    snapSync(snapHeadToHead('premier_league', 'Q9448'));

    $team = fn (string $qid) => EditionTeam::query()->where('edition_id', snapId('Q990501'))->where('team_id', snapId($qid))->firstOrFail();
    expect([$team('Q9616')->position, $team('Q9617')->position, $team('Q1130849')->position])->toBe([1, 2, 3])
        ->and(Honour::query()->where('edition_id', snapId('Q990501'))->firstOrFail()->confirmation)->toBe(Confirmation::Confirmed);
});

it('ranks level goal difference by goals scored', function () {
    // Chelsea's 3-0 and 1-0 wins and two 0-0 draws give +4 on 4 goals; Arsenal's two 3-1 wins and two 0-0 draws +4 on 6.
    snapSync(['openfootball/matches' => snapResults([
        0 => [[0, 0], [0, 0]], 1 => [[3, 0], [1, 0]], 2 => [[1, 3], [0, 1]], 3 => [[0, 0], [0, 0]], 4 => [[3, 1], [1, 0]], 5 => [[0, 1], [0, 0]],
    ])]);

    $team = fn (string $qid) => EditionTeam::query()->where('edition_id', snapId('Q990501'))->where('team_id', snapId($qid))->firstOrFail();
    expect([$team('Q9616')->points, $team('Q9617')->points])->toBe([8, 8])
        ->and([$team('Q9616')->goals_for - $team('Q9616')->goals_against, $team('Q9617')->goals_for - $team('Q9617')->goals_against])->toBe([4, 4])
        ->and([$team('Q9617')->position, $team('Q9616')->position])->toBe([1, 2]);
});

it('takes no winner and no position from teams level on points, goal difference and goals scored, nor a winner from a table that is not complete', function () {
    // Chelsea and Arsenal finish on 8 points, +4 and 5 goals each, Liverpool on 0.
    snapSync(['openfootball/matches' => snapResults([0 => [[1, 1], [0, 0]], 2 => [[0, 1], [0, 0]], 3 => [[0, 0], [0, 0]], 4 => [[3, 0], [1, 0]]])]);

    $honour = Honour::query()->where('edition_id', snapId('Q990501'))->firstOrFail();
    $team = fn (string $qid) => EditionTeam::query()->where('edition_id', snapId('Q990501'))->where('team_id', snapId($qid))->firstOrFail();
    expect($honour->winner_id)->toBe(snapId('Q9616'))
        ->and([$honour->confirmation, $honour->second_source])->toBe([Confirmation::Single, null])
        // The table is complete: the stats are written, a position only where nothing separates the teams.
        ->and([$team('Q9616')->points, $team('Q9617')->points, $team('Q1130849')->points])->toBe([8, 8, 0])
        ->and([$team('Q9616')->position, $team('Q9617')->position, $team('Q1130849')->position])->toBe([null, null, 3]);

    // A season with a match missing has no table: Wikidata's winner stays single, no team has stats.
    DB::table('honours')->delete();
    snapSync(['openfootball/matches' => fn (array $lines) => snapWithout($lines, 6)]);
    expect(Honour::query()->where('edition_id', snapId('Q990501'))->firstOrFail()->confirmation)->toBe(Confirmation::Single)
        ->and([$team('Q9616')->played, $team('Q9616')->position])->toBe([null, null]);
});

it('writes the edition teams of both sources, the table of a complete league season and one winner per position', function () {
    snapSync();

    $teams = fn (string $edition) => EditionTeam::query()->where('edition_id', snapId($edition))->get()
        ->mapWithKeys(fn (EditionTeam $t) => [Entity::query()->findOrFail($t->team_id)->wikidata_qid => $t]);

    $worldCup = $teams('Q284163');
    expect($worldCup->keys()->sort()->values()->all())->toBe(['Q134479', 'Q43310', 'Q47762', 'Q47774', 'Q79800'])
        // Germany only on Wikidata, England only in the openfootball squads, the others in both.
        ->and([$worldCup['Q43310']->source, $worldCup['Q43310']->second_source, $worldCup['Q43310']->confirmation])->toBe([FactSource::Wikidata, null, Confirmation::Single])
        ->and([$worldCup['Q47762']->source, $worldCup['Q47762']->second_source, $worldCup['Q47762']->confirmation])->toBe([FactSource::Openfootball, null, Confirmation::Single])
        ->and([$worldCup['Q79800']->source, $worldCup['Q79800']->second_source, $worldCup['Q79800']->confirmation])->toBe([FactSource::Wikidata, FactSource::Openfootball, Confirmation::Confirmed])
        ->and($worldCup['Q79800']->team_kind)->toBe(EntityKind::NationalTeam)
        ->and($worldCup['Q79800']->position)->toBeNull();

    $league = $teams('Q990501');
    expect($league)->toHaveCount(3)
        ->and([$league['Q9616']->position, $league['Q9616']->played, $league['Q9616']->won, $league['Q9616']->drawn, $league['Q9616']->lost,
            $league['Q9616']->goals_for, $league['Q9616']->goals_against, $league['Q9616']->points])->toBe([1, 4, 4, 0, 0, 7, 1, 12])
        ->and([$league['Q9617']->position, $league['Q9617']->played, $league['Q9617']->won, $league['Q9617']->drawn, $league['Q9617']->lost,
            $league['Q9617']->goals_for, $league['Q9617']->goals_against, $league['Q9617']->points])->toBe([2, 4, 1, 1, 2, 4, 4, 4])
        ->and([$league['Q1130849']->position, $league['Q1130849']->points])->toBe([3, 1])
        ->and($league['Q9616']->confirmation)->toBe(Confirmation::Confirmed)
        ->and($league['Q9616']->source_ref)->toBe('Q990501$fixture-team-1')
        ->and($league['Q9616']->second_source_ref)->toBe('openfootball/football.json@e6744429ee395bc86f247348c6184bb08d4eb361:2015-16/en.1.json#/matches/0');
});

it('writes the squads of an edition for the people they name and skips a line without a person', function () {
    snapSync();

    $rows = Squad::query()->where('edition_id', snapId('Q284163'))->get()
        ->mapWithKeys(fn (Squad $s) => [Entity::query()->findOrFail($s->person_id)->wikidata_qid => $s]);
    expect($rows->keys()->sort()->values()->all())->toBe(['Q21621995', 'Q251683', 'Q483837', 'Q615', 'Q969725'])
        ->and($rows['Q615']->shirt_number)->toBe(10)
        ->and($rows['Q615']->team_id)->toBe(snapId('Q79800'))
        ->and($rows['Q615']->team_kind)->toBe(EntityKind::NationalTeam)
        ->and([$rows['Q615']->source, $rows['Q615']->confirmation])->toBe([FactSource::Openfootball, Confirmation::Single])
        ->and($rows['Q969725']->team_id)->toBe(snapId('Q47762'));
});

// Idempotence, replacement, dry run

it('sends no INSERT, UPDATE or DELETE on a second sync of the same snapshot and reports every table unchanged', function () {
    Http::fake();
    $dir = CatalogueFixture::make();
    app(CatalogueSync::class)->run(CatalogueSnapshot::load($dir));

    $report = null;
    $writes = snapWrites(function () use ($dir, &$report) {
        $report = app(CatalogueSync::class)->run(CatalogueSnapshot::load($dir));
    });

    expect($writes)->toBe([])
        ->and($report->changed())->toBeFalse()
        ->and($report->lines())->toBe([
            'nations: 17 unchanged',
            'stadiums: 12 unchanged',
            'clubs: 15 unchanged',
            'national_teams: 7 unchanged',
            'competitions: 4 unchanged',
            'editions: 3 unchanged',
            'people: 22 unchanged',
            'spells: 45 unchanged',
            'club_stadiums: 12 unchanged',
            'team_names: 4 unchanged',
            'edition_teams: 10 unchanged',
            'squads: 5 unchanged',
            'honours: 3 unchanged',
            'matches: 11 unchanged',
            'goals: 11 unchanged',
            'shootouts: 3 unchanged',
        ]);
    Http::assertNothingSent();
});

it('writes every imported fact with its source, ref and retrieval date and confirmation', function () {
    snapSync();

    foreach (['spells', 'editions', 'edition_teams', 'squads', 'honours', 'team_names', 'matches', 'goals', 'shootouts'] as $table) {
        expect(DB::table($table)->count())->toBeGreaterThan(0, $table);
        foreach (['source', 'source_ref', 'retrieved_at', 'confirmation'] as $column) {
            expect(DB::table($table)->whereNull($column)->count())->toBe(0, "$table.$column");
        }
    }
});

it('changes only the match whose source row changed', function () {
    snapSync();

    $report = snapSync(['openfootball/matches' => fn (array $lines) => snapChange($lines, 1, fn (array $l) => [...$l, 'score' => [2, 2], 'ht' => [1, 1]])]);

    expect($report->count('matches', SyncReport::UPDATED))->toBe(1)
        ->and($report->count('matches', SyncReport::UNCHANGED))->toBe(10)
        ->and($report->count('goals', SyncReport::CREATED))->toBe(0)
        ->and(snapMatch('2015-08-08', 'Q9617', 'Q9616')->home_score)->toBe(2);
});

it('replaces the goals of a match whose goals changed and leaves the others alone', function () {
    snapSync();

    $report = snapSync(['openfootball/goals' => fn (array $lines) => snapChange($lines, 3, fn (array $l) => [...$l, 'minute' => 40])]);

    expect($report->count('goals', SyncReport::CREATED))->toBe(1)
        ->and($report->count('goals', SyncReport::DELETED))->toBe(1)
        ->and($report->count('goals', SyncReport::UNCHANGED))->toBe(10)
        ->and(Goal::query()->where('minute', 40)->count())->toBe(1);
});

it('deletes a match that left the snapshot with its goals and shootout, also when it was the only one of its year', function () {
    snapSync();
    $before = FootballMatch::query()->count();

    // The 1986 match is the only one of 1986.
    $report = snapSync(['martj42/matches' => fn (array $lines) => snapWithout($lines, 0)]);

    expect($report->count('matches', SyncReport::DELETED))->toBe(1)
        ->and(FootballMatch::query()->count())->toBe($before - 1)
        ->and(FootballMatch::query()->where('played_on', '1986-06-29')->count())->toBe(0);

    // The semi-final goes: its goals go with it, and so does the 2019 friendly's shootout with its match.
    snapSync([
        'openfootball/matches' => fn (array $lines) => snapWithout($lines, 7),
        'openfootball/goals' => fn (array $lines) => array_values(array_filter($lines, fn (array $l) => ! str_contains((string) $l['match'], '/matches/61'))),
        'martj42/matches' => fn (array $lines) => snapWithout(snapWithout($lines, 2), 1),
        'martj42/goals' => fn (array $lines) => array_values(array_filter($lines, fn (array $l) => ! str_contains((string) $l['match'], '#L44000'))),
        'martj42/shootouts' => fn (array $lines) => snapWithout($lines, 0),
    ]);
    expect(FootballMatch::query()->where('played_on', '2022-12-13')->count())->toBe(0)
        ->and(FootballMatch::query()->where('played_on', '2019-03-26')->count())->toBe(0)
        ->and(Goal::query()->count())->toBe(8)
        ->and(Shootout::query()->count())->toBe(2);
});

it('leaves the matches alone when the snapshot has no match file, and replaces them when the files are there but empty', function () {
    snapSync();
    $matches = FootballMatch::query()->count();

    $report = snapSync(['openfootball/matches' => null, 'openfootball/goals' => null, 'openfootball/squads' => null, 'martj42/matches' => null,
        'martj42/goals' => null, 'martj42/shootouts' => null]);
    expect(FootballMatch::query()->count())->toBe($matches)
        ->and($report->count('matches', SyncReport::DELETED))->toBe(0);

    $report = snapSync(['openfootball/matches' => fn () => [], 'openfootball/goals' => fn () => [], 'openfootball/squads' => fn () => [],
        'martj42/matches' => fn () => [], 'martj42/goals' => fn () => [], 'martj42/shootouts' => fn () => []]);
    expect($report->count('matches', SyncReport::DELETED))->toBe($matches)
        ->and(FootballMatch::query()->count())->toBe(0)
        ->and(Goal::query()->count())->toBe(0)
        ->and(Shootout::query()->count())->toBe(0);
});

it('leaves the matches, goals and shootouts of a source alone when the snapshot has none of its files', function () {
    snapSync();
    $matches = FootballMatch::query()->count();
    $goals = Goal::query()->count();
    $shootouts = Shootout::query()->count();

    // Only openfootball's files: the matches only martj42 gives (1986, the 2019 friendly with its shootout) stay with their goals.
    $report = snapSync(['martj42/matches' => null, 'martj42/goals' => null, 'martj42/shootouts' => null, 'martj42/team_names' => null]);
    $friendly = snapMatch('2019-03-26', 'Q47762', 'Q990401');
    expect($report->count('matches', SyncReport::DELETED))->toBe(0)
        ->and(FootballMatch::query()->where('played_on', '1986-06-29')->count())->toBe(1)
        ->and($friendly->source)->toBe(FactSource::Martj42)
        ->and(Shootout::query()->where('match_id', $friendly->id)->count())->toBe(1)
        ->and(FootballMatch::query()->count())->toBe($matches)
        ->and(Goal::query()->count())->toBe($goals)
        ->and(Shootout::query()->count())->toBe($shootouts);

    // Only martj42's files: the league and Champions League matches only openfootball gives stay with their goals and
    // shootout. A match both sources gave is read from martj42 alone then (its goals too).
    snapSync();
    $final = snapMatch('2008-05-21', 'Q18656', 'Q9616');
    $finalGoals = Goal::query()->where('match_id', $final->id)->count();
    $report = snapSync(['openfootball/matches' => null, 'openfootball/goals' => null, 'openfootball/squads' => null]);
    expect($report->count('matches', SyncReport::DELETED))->toBe(0)
        ->and(FootballMatch::query()->where('source', FactSource::Openfootball)->count())->toBe(7)
        ->and(FootballMatch::query()->count())->toBe($matches)
        ->and($finalGoals)->toBeGreaterThan(0)
        ->and(Goal::query()->where('match_id', $final->id)->count())->toBe($finalGoals)
        ->and(Shootout::query()->where('match_id', $final->id)->count())->toBe(1);
});

it('syncs an older snapshot without the new files as before', function () {
    $old = array_fill_keys(['national_teams', 'competitions', 'editions', 'team_names', 'names', 'review', 'identity-overrides',
        'openfootball/matches', 'openfootball/goals', 'openfootball/squads', 'martj42/matches', 'martj42/goals', 'martj42/shootouts',
        'martj42/team_names'], null);
    // The people reference national teams: keep only the club spells.
    $old['people'] = fn (array $lines) => array_map(fn (array $l) => [...$l, 'spells' => array_values(array_filter($l['spells'], fn (array $s) => ! in_array($s['team'], ['Q79800', 'Q47774'], true)))], $lines);
    $dir = CatalogueFixture::make($old);

    $snapshot = CatalogueSnapshot::load($dir);
    $report = app(CatalogueSync::class)->run($snapshot);

    expect($snapshot->errors())->toBe([])
        ->and($report->count('people', SyncReport::CREATED))->toBe(22)
        ->and($report->count('spells', SyncReport::CREATED))->toBe(43)
        ->and($report->count('matches', SyncReport::CREATED))->toBe(0)
        ->and(FootballMatch::query()->count())->toBe(0)
        ->and(Edition::query()->count())->toBe(0);
});

it('--dry-run writes nothing, prints the counts per table and the confirmations, and the second sync agrees', function () {
    $dir = CatalogueFixture::make();

    $this->artisan('catalogue:sync', ['--dry-run' => true, '--path' => $dir])
        ->expectsOutputToContain('Dry run: nothing was written. The sync would do:')
        ->expectsOutputToContain('national_teams: 7 created')
        ->expectsOutputToContain('editions: 3 created')
        ->expectsOutputToContain('team_names: 4 created')
        ->expectsOutputToContain('matches: 11 created')
        ->expectsOutputToContain('goals: 11 created')
        ->expectsOutputToContain('shootouts: 3 created')
        ->expectsOutputToContain('matches: 2 confirmed, 9 single, 0 conflicting')
        ->expectsOutputToContain('goals: 7 confirmed, 3 single, 1 conflicting')
        ->expectsOutputToContain('shootouts: 1 confirmed, 2 single, 0 conflicting')
        ->expectsOutputToContain('honours: 3 confirmed, 0 single, 0 conflicting')
        ->assertSuccessful();

    foreach (['entities', 'matches', 'goals', 'shootouts', 'team_names', 'edition_teams', 'squads', 'honours', 'spells'] as $table) {
        expect(DB::table($table)->count())->toBe(0, $table);
    }
});

it('the confirmations of a sync are the counts of the Reconciler', function () {
    $sync = app(CatalogueSync::class);
    $sync->run(CatalogueSnapshot::load(CatalogueFixture::make()));

    expect($sync->confirmations())->toBe([
        'matches' => ['confirmed' => 2, 'single' => 9, 'conflicting' => 0],
        'goals' => ['confirmed' => 7, 'single' => 3, 'conflicting' => 1],
        'shootouts' => ['confirmed' => 1, 'single' => 2, 'conflicting' => 0],
        'honours' => ['confirmed' => 3, 'single' => 0, 'conflicting' => 0],
    ]);
});

it('catalogue:sync prints the World Cup 2022 check once the snapshot has the whole tournament', function () {
    $dir = CatalogueFixture::make(['openfootball/matches' => function (array $lines) {
        $day = new DateTimeImmutable('2022-10-31');
        $extra = [];
        for ($i = 0; $i < 62; $i++) {
            $extra[] = ['competition' => 'world_cup', 'season' => '2022', 'round' => 'Group', 'date' => $day->modify('+'.$i.' days')->format('Y-m-d'),
                'home' => 'Q47762', 'away' => 'Q43310', 'score' => [1, 0], 'ht' => null, 'et' => null, 'pens' => null,
                'ref' => 'openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:2022/worldcup-full.json#/matches/'.($i + 100), 'retrieved' => '2026-12-01'];
        }

        return [...$lines, ...$extra];
    }]);

    $this->artisan('catalogue:sync', ['--dry-run' => true, '--path' => $dir])
        ->expectsOutputToContain('World Cup 2022 goals: FAILED')
        ->expectsOutputToContain('openfootball: 9 goals (expected 172)')
        ->assertSuccessful();
    $this->artisan('catalogue:sync', ['--dry-run' => true, '--path' => CatalogueFixture::make()])
        ->doesntExpectOutputToContain('World Cup 2022 goals')
        ->assertSuccessful();
});

// What the snapshot refuses

/**
 * @return array<string, array{string, callable(list<array<string, mixed>>): list<array<string, mixed>>, string}>
 */
function snapshotErrors(): array
{
    $ref = 'openfootball/football.json@e6744429ee395bc86f247348c6184bb08d4eb361:2015-16/en.1.json';
    $friendly = 'martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd:results.csv#L42000';

    return [
        'a spell with the old club key' => ['people', fn (array $l) => snapChange($l, 0, fn (array $p) => [...$p, 'spells' => [['club' => 'Q7156', 'start' => null, 'end' => null, 'loan' => false]]]),
            'people.jsonl line 1 (Q615): spell 1 must be an object with exactly the keys team, start, end, loan, league_apps, league_goals, ref, retrieved'],
        'a spell with negative league apps' => ['people', fn (array $l) => snapChange($l, 0, fn (array $p) => [...$p, 'spells' => [[...$p['spells'][0], 'league_apps' => -1]]]),
            'people.jsonl line 1 (Q615): spell 1 league_apps must be a whole number from 0 to 65535 or null, got -1'],
        'a spell with no ref' => ['people', fn (array $l) => snapChange($l, 0, fn (array $p) => [...$p, 'spells' => [[...$p['spells'][0], 'ref' => '']]]),
            'people.jsonl line 1 (Q615): spell 1 ref must be text of 1 to 255 characters'],
        'a spell retrieved on no date' => ['people', fn (array $l) => snapChange($l, 0, fn (array $p) => [...$p, 'spells' => [[...$p['spells'][0], 'retrieved' => '2026-02-30']]]),
            'people.jsonl line 1 (Q615): spell 1 retrieved must be a YYYY-MM-DD date, got "2026-02-30"'],
        'a national team with another gender' => ['national_teams', fn (array $l) => snapChange($l, 0, fn (array $t) => [...$t, 'gender' => 'mixed']),
            'national_teams.jsonl line 1 (Q43310): gender must be men or women, got "mixed"'],
        'a national team of an unknown nation' => ['national_teams', fn (array $l) => snapChange($l, 0, fn (array $t) => [...$t, 'nation' => 'Q1']),
            'national_teams.jsonl line 1 (Q43310): unknown nation "Q1"'],
        'a competition of another type' => ['competitions', fn (array $l) => snapChange($l, 0, fn (array $c) => [...$c, 'type' => 'friendly']),
            'competitions.jsonl line 1 (Q9448): type must be league, cup, continental, international or award, got "friendly"'],
        'an edition of an unknown competition' => ['editions', fn (array $l) => snapChange($l, 0, fn (array $e) => [...$e, 'competition' => 'Q1']),
            'editions.jsonl line 1 (Q284163): unknown competition "Q1"'],
        'an edition with a season that is not one' => ['editions', fn (array $l) => snapChange($l, 0, fn (array $e) => [...$e, 'season' => '2022-24']),
            'editions.jsonl line 1 (Q284163): season must be YYYY or YYYY-YY (the second year follows the first), got "2022-24"'],
        'an edition with a date out of its precision' => ['editions', fn (array $l) => snapChange($l, 0, fn (array $e) => [...$e, 'start' => '2022-13']),
            'editions.jsonl line 1 (Q284163): start must be a YYYY-MM-DD, YYYY-MM or YYYY date or null, got "2022-13"'],
        'an edition winner that is not a team' => ['editions', fn (array $l) => snapChange($l, 0, fn (array $e) => [...$e, 'winner' => ['team' => 'Q21', 'ref' => 'x']]),
            'editions.jsonl line 1 (Q284163): winner has unknown team "Q21"'],
        'an edition winner with another shape' => ['editions', fn (array $l) => snapChange($l, 0, fn (array $e) => [...$e, 'winner' => ['team' => 'Q79800']]),
            'editions.jsonl line 1 (Q284163): winner must be null or an object with exactly the keys team, ref'],
        'an edition team twice' => ['editions', fn (array $l) => snapChange($l, 0, fn (array $e) => [...$e, 'teams' => [$e['teams'][0], $e['teams'][0]]]),
            'editions.jsonl line 1 (Q284163): team 2 "Q43310" is listed twice'],
        'an edition team with no ref' => ['editions', fn (array $l) => snapChange($l, 0, fn (array $e) => [...$e, 'teams' => [['team' => 'Q43310', 'ref' => '']]]),
            'editions.jsonl line 1 (Q284163): team 1 ref must be text of 1 to 255 characters'],
        'the same season of a competition twice' => ['editions', fn (array $l) => snapChange($l, 2, fn (array $e) => [...$e, 'competition' => 'Q19317', 'season' => '2022']),
            'editions.jsonl line 3 (Q990502): the season "2022" of "Q19317" is also the season of Q284163'],
        'a team name of an unknown team' => ['team_names', fn (array $l) => snapChange($l, 0, fn (array $n) => [...$n, 'team' => 'Q21']),
            'team_names.jsonl line 1: unknown team "Q21"'],
        'a team name with a bad date' => ['team_names', fn (array $l) => snapChange($l, 0, fn (array $n) => [...$n, 'from' => '1899-11-31']),
            'team_names.jsonl line 1: from must be a YYYY-MM-DD, YYYY-MM or YYYY date or null, got "1899-11-31"'],
        'a name list for an unknown QID' => ['names', fn (array $l) => snapChange($l, 0, fn (array $n) => [...$n, 'qid' => 'Q1']),
            'names.jsonl line 1: unknown qid "Q1" (a person, club or national team is expected)'],
        'an empty name list' => ['names', fn (array $l) => snapChange($l, 0, fn (array $n) => [...$n, 'names' => []]),
            'names.jsonl line 1 (Q615): names must be a list of 1 or more texts of 1 to 150 characters'],
        'a match with an unknown competition' => ['openfootball/matches', fn (array $l) => snapChange($l, 1, fn (array $m) => [...$m, 'competition' => 'bundesliga2']),
            'openfootball/matches.jsonl line 2: competition must be premier_league, bundesliga, la_liga, serie_a, ligue_1, champions_league, world_cup or euro, got "bundesliga2"'],
        'a match with a bad season' => ['openfootball/matches', fn (array $l) => snapChange($l, 1, fn (array $m) => [...$m, 'season' => '2015-17']),
            'openfootball/matches.jsonl line 2: season must be YYYY or YYYY-YY (the second year follows the first), got "2015-17"'],
        'a match on a month' => ['openfootball/matches', fn (array $l) => snapChange($l, 1, fn (array $m) => [...$m, 'date' => '2015-08']),
            'openfootball/matches.jsonl line 2: date must be a YYYY-MM-DD date, got "2015-08"'],
        'a match dated before the years of its season' => ['openfootball/matches', fn (array $l) => snapChange($l, 1, fn (array $m) => [...$m, 'date' => '2014-12-13']),
            'openfootball/matches.jsonl line 2: date 2014-12-13 is outside the years 2015 to 2016 of the season 2015-16'],
        'a match dated after the years of its season' => ['openfootball/matches', fn (array $l) => snapChange($l, 7, fn (array $m) => [...$m, 'date' => '2023-01-01']),
            'openfootball/matches.jsonl line 8: date 2023-01-01 is outside the years 2022 to 2022 of the season 2022'],
        'a match with an unknown team' => ['openfootball/matches', fn (array $l) => snapChange($l, 1, fn (array $m) => [...$m, 'home' => 'Q1']),
            'openfootball/matches.jsonl line 2: unknown home team "Q1"'],
        'a match of a team against itself' => ['openfootball/matches', fn (array $l) => snapChange($l, 1, fn (array $m) => [...$m, 'away' => $m['home']]),
            'openfootball/matches.jsonl line 2: home and away are the same team "Q9617"'],
        'a match with no score' => ['openfootball/matches', fn (array $l) => snapChange($l, 1, fn (array $m) => [...$m, 'score' => null]),
            'openfootball/matches.jsonl line 2: score must be a [home, away] pair of whole numbers from 0 to 65535 (null only with et), got null'],
        'a match with a bad half-time score' => ['openfootball/matches', fn (array $l) => snapChange($l, 1, fn (array $m) => [...$m, 'ht' => [1]]),
            'openfootball/matches.jsonl line 2: ht must be a [home, away] pair of whole numbers from 0 to 65535 or null, got [1]'],
        'a match with no ref' => ['openfootball/matches', fn (array $l) => snapChange($l, 1, fn (array $m) => [...$m, 'ref' => '']),
            'openfootball/matches.jsonl line 2: ref must be text of 1 to 255 characters'],
        'a match retrieved on no date' => ['openfootball/matches', fn (array $l) => snapChange($l, 1, fn (array $m) => [...$m, 'retrieved' => 'yesterday']),
            'openfootball/matches.jsonl line 2: retrieved must be a YYYY-MM-DD date, got "yesterday"'],
        'a match ref twice' => ['openfootball/matches', fn (array $l) => snapChange($l, 2, fn (array $m) => [...$m, 'ref' => $l[1]['ref']]),
            'openfootball/matches.jsonl line 3: duplicate ref "'.$ref.'#/matches/0"'],
        'the same two teams on a day twice' => ['openfootball/matches', fn (array $l) => snapChange($l, 2, fn (array $m) => [...$m, 'date' => '2015-08-08', 'home' => 'Q9617', 'away' => 'Q9616']),
            'openfootball/matches.jsonl line 3: the match on 2015-08-08 of Q9617 and Q9616 is also on line 2'],
        'a goal of an unknown match' => ['openfootball/goals', fn (array $l) => snapChange($l, 0, fn (array $g) => [...$g, 'match' => 'nowhere']),
            'openfootball/goals.jsonl line 1: unknown match "nowhere"'],
        'a goal of a team not in the match' => ['openfootball/goals', fn (array $l) => snapChange($l, 0, fn (array $g) => [...$g, 'team' => 'Q47774']),
            'openfootball/goals.jsonl line 1: team "Q47774" is not one of the match\'s teams'],
        'a goal of an unknown scorer' => ['openfootball/goals', fn (array $l) => snapChange($l, 0, fn (array $g) => [...$g, 'scorer' => 'Q1']),
            'openfootball/goals.jsonl line 1: unknown scorer "Q1"'],
        'a goal with no scorer name' => ['openfootball/goals', fn (array $l) => snapChange($l, 0, fn (array $g) => [...$g, 'scorer_name' => '']),
            'openfootball/goals.jsonl line 1: scorer_name must be text of 1 to 150 characters'],
        'a goal at a negative minute' => ['openfootball/goals', fn (array $l) => snapChange($l, 0, fn (array $g) => [...$g, 'minute' => -1]),
            'openfootball/goals.jsonl line 1: minute must be a whole number from 0 to 255 or null, got -1'],
        'a goal with a penalty that is not a boolean' => ['openfootball/goals', fn (array $l) => snapChange($l, 0, fn (array $g) => [...$g, 'penalty' => 'yes']),
            'openfootball/goals.jsonl line 1: penalty must be true or false'],
        'a squad line of an unknown person' => ['openfootball/squads', fn (array $l) => snapChange($l, 0, fn (array $s) => [...$s, 'person' => 'Q1']),
            'openfootball/squads.jsonl line 1: unknown person "Q1"'],
        'a squad line of an unknown competition' => ['openfootball/squads', fn (array $l) => snapChange($l, 0, fn (array $s) => [...$s, 'competition' => 'cup']),
            'openfootball/squads.jsonl line 1: competition must be premier_league, bundesliga, la_liga, serie_a, ligue_1, champions_league, world_cup or euro, got "cup"'],
        'a squad line with a shirt above 255' => ['openfootball/squads', fn (array $l) => snapChange($l, 0, fn (array $s) => [...$s, 'shirt' => 300]),
            'openfootball/squads.jsonl line 1: shirt must be a whole number from 0 to 255 or null, got 300'],
        'a person twice in one squad' => ['openfootball/squads', fn (array $l) => snapChange($l, 3, fn (array $s) => [...$s, 'person' => 'Q615']),
            'openfootball/squads.jsonl line 4: Q615 is also in the squad of Q79800 on line 3'],
        'a martj42 match with a bad score' => ['martj42/matches', fn (array $l) => snapChange($l, 0, fn (array $m) => [...$m, 'score' => [3]]),
            'martj42/matches.jsonl line 1: score must be a [home, away] pair of whole numbers from 0 to 65535, got [3]'],
        'a martj42 match with neutral as text' => ['martj42/matches', fn (array $l) => snapChange($l, 0, fn (array $m) => [...$m, 'neutral' => 'TRUE']),
            'martj42/matches.jsonl line 1: neutral must be true, false or null'],
        'a martj42 match with no tournament' => ['martj42/matches', fn (array $l) => snapChange($l, 0, fn (array $m) => [...$m, 'tournament' => null]),
            'martj42/matches.jsonl line 1: tournament must be text of 1 to 100 characters'],
        'a martj42 goal of an unknown match' => ['martj42/goals', fn (array $l) => snapChange($l, 0, fn (array $g) => [...$g, 'match' => 'nowhere']),
            'martj42/goals.jsonl line 1: unknown match "nowhere"'],
        'a shootout won by a team not in the match' => ['martj42/shootouts', fn (array $l) => snapChange($l, 0, fn (array $s) => [...$s, 'winner' => 'Q79800']),
            'martj42/shootouts.jsonl line 1: winner "Q79800" is not one of the match\'s teams'],
        'a first shooter not in the match' => ['martj42/shootouts', fn (array $l) => snapChange($l, 0, fn (array $s) => [...$s, 'first_shooter' => 'Q79800']),
            'martj42/shootouts.jsonl line 1: first_shooter "Q79800" is not one of the match\'s teams'],
        'two shootouts for one match' => ['martj42/shootouts', fn (array $l) => snapChange($l, 1, fn (array $s) => [...$s, 'match' => $l[0]['match'], 'winner' => 'Q47762', 'first_shooter' => 'Q990401']),
            'martj42/shootouts.jsonl line 2: the match "'.$friendly.'" has a shootout on line 1 already'],
        'a martj42 team name of an unknown team' => ['martj42/team_names', fn (array $l) => snapChange($l, 0, fn (array $n) => [...$n, 'team' => 'Q21']),
            'martj42/team_names.jsonl line 1: unknown team "Q21"'],
        'a review row of another kind' => ['review', fn (array $l) => snapChange($l, 0, fn (array $r) => [...$r, 'kind' => 'referee']),
            'review.jsonl line 1: kind must be person, club, national_team, match, goal or winner, got "referee"'],
        'a review row with another reason' => ['review', fn (array $l) => snapChange($l, 0, fn (array $r) => [...$r, 'reason' => 'boring']),
            'review.jsonl line 1: reason must be unresolved, ambiguous, conflicting, unresolved_team, duplicate, undated or unreadable, got "boring"'],
        'a review row of an unknown source' => ['review', fn (array $l) => snapChange($l, 0, fn (array $r) => [...$r, 'source' => 'transfermarkt']),
            'review.jsonl line 1: source must be wikidata, openfootball or martj42, got "transfermarkt"'],
        'a review row with candidates that are not QIDs' => ['review', fn (array $l) => snapChange($l, 0, fn (array $r) => [...$r, 'candidates' => ['Messi']]),
            'review.jsonl line 1: candidates must be a list of QIDs'],
        'an override with evidence that is not an https URL' => ['identity-overrides', fn (array $l) => snapChange($l, 0, fn (array $o) => [...$o, 'evidence' => 'http://example.com']),
            'identity-overrides.jsonl line 1: evidence must be an https URL, got "http://example.com"'],
        'an override for a QID outside the snapshot' => ['identity-overrides', fn (array $l) => snapChange($l, 0, fn (array $o) => [...$o, 'qid' => 'Q1']),
            'identity-overrides.jsonl line 1: unknown qid "Q1"'],
    ];
}

it('refuses a snapshot file that breaks a rule and names the file, the line and the rule', function (string $file, Closure $change, string $error) {
    $dir = CatalogueFixture::make([$file => $change]);

    expect(CatalogueSnapshot::load($dir)->errors())->toBe([$error]);
})->with(snapshotErrors());

it('accepts a club in names.jsonl and a team name as the ref of an identity override', function () {
    $dir = CatalogueFixture::make([
        'names' => fn (array $l) => [...$l, ['qid' => 'Q9616', 'names' => ['Chelsea FC']]],
        'identity-overrides' => fn (array $l) => [...$l, [...$l[0], 'ref' => 'team:Chelsea FC']],
    ]);

    expect(CatalogueSnapshot::load($dir)->errors())->toBe([]);
});

it('refuses a pack competition whose type differs from the snapshot', function () {
    $dir = CatalogueFixture::make(['competitions' => fn (array $l) => snapChange($l, 0, fn (array $c) => [...$c, 'type' => 'cup'])]);

    $snapshot = CatalogueSnapshot::load($dir);
    $snapshot->checkDatabase();

    expect($snapshot->errors())->toBe(['competitions.jsonl: "Q9448" is a cup in the snapshot but a league in the content pack (entities.json)']);
});

it('lists the errors of every new file at once and syncs nothing', function () {
    $dir = CatalogueFixture::make([
        'national_teams' => fn (array $l) => snapChange($l, 0, fn (array $t) => [...$t, 'gender' => 'x']),
        'openfootball/matches' => fn (array $l) => snapChange($l, 1, fn (array $m) => [...$m, 'home' => 'Q1']),
        'martj42/goals' => fn (array $l) => snapChange($l, 0, fn (array $g) => [...$g, 'match' => 'nowhere']),
        'review' => fn (array $l) => snapChange($l, 1, fn (array $r) => [...$r, 'reason' => 'boring']),
    ]);

    $snapshot = CatalogueSnapshot::load($dir);
    expect($snapshot->errors())->toHaveCount(4);
    expect(fn () => app(CatalogueSync::class)->run($snapshot))->toThrow(InvalidArgumentException::class, 'unknown home team "Q1"');
    $this->artisan('catalogue:sync', ['--path' => $dir])
        ->expectsOutputToContain('has 4 error(s); nothing was written')
        ->assertFailed();
    expect(DB::table('entities')->count())->toBe(0);
});
