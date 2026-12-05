<?php

use App\Catalogue\EntityWriter;
use App\Content\Generation\ConnectionsGenerator;
use App\Content\Generation\ConnectionsPool;
use App\Content\Generation\Pair;
use App\Content\SyncReport;
use App\Enums\CompetitionType;
use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Enums\FactSource;
use App\Enums\Game;
use App\Enums\PuzzleCategory;
use App\Enums\PuzzleEntityRole;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Enums\RoundSetKind;
use App\Enums\SpellRole;
use App\Enums\TeamGender;
use App\Models\Entity;
use App\Models\Puzzle;
use App\Models\PuzzleEntity;
use App\Models\Round;
use App\Models\RoundPuzzle;
use App\Models\RoundSet;
use App\Support\TextNormalizer;
use Database\Seeders\ConnectionsGeneratorSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\ContentPackFixture;

// The Connections puzzles generated from the catalogue tables (App\Content\Generation). Each test builds its own
// small catalogue through EntityWriter.

afterEach(fn () => ContentPackFixture::cleanup());

beforeEach(function () {
    // Key by key: the shipped exclusion list (content.connections.excluded) stays in force.
    config([
        'content.connections.min_sitelinks' => 30, 'content.connections.per_category' => 3,
        'content.connections.per_competition' => 2, 'content.connections.difficulty' => [100, 70, 50, 35],
    ]);
});

const GEN_CONFLICT = ['confirmation' => Confirmation::Conflicting];

function genWriter(): EntityWriter
{
    return app(EntityWriter::class);
}

/**
 * A catalogue entity with its own QID and a sitelink count (null: none stored).
 *
 * @param  array<string, mixed>  $attributes
 */
function genEntity(EntityKind $kind, string $name, array $attributes = [], ?int $sitelinks = 60): Entity
{
    static $qid = 7000000;
    $qid++;

    return genWriter()->syncCatalogue($kind, "Q$qid", $name, $attributes, false, $sitelinks);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function genProvenance(array $overrides = []): array
{
    return [
        'source' => FactSource::Wikidata, 'source_ref' => 'Q1#P54', 'retrieved_at' => '2026-12-01',
        'confirmation' => Confirmation::Single, ...$overrides,
    ];
}

function genClub(string $name, ?string $city = null, ?int $founded = null, ?int $sitelinks = 60): Entity
{
    return genEntity(EntityKind::Club, $name, ['city' => $city, 'founded_year' => $founded], $sitelinks);
}

function genStadium(string $name, ?string $city = null, ?int $sitelinks = 60): Entity
{
    return genEntity(EntityKind::Stadium, $name, ['city' => $city], $sitelinks);
}

/**
 * A catalogue entity under a given QID, for the facts the shipped config names.
 *
 * @param  array<string, mixed>  $attributes
 */
function genKnown(string $qid, EntityKind $kind, string $name, array $attributes = []): Entity
{
    return genWriter()->syncCatalogue($kind, $qid, $name, $attributes, false, 60);
}

/**
 * The club's home stadium rows, each an open one unless its overrides close it.
 *
 * @param  array{Entity, array<string, mixed>}  ...$homes
 */
function genHomes(Entity $club, array ...$homes): void
{
    genWriter()->replaceClubStadiums($club->id, array_map(
        fn (array $home) => ['stadium_id' => $home[0]->id, 'from_year' => 1950, 'to_year' => null, ...genProvenance($home[1] ?? [])],
        array_values($homes),
    ));
}

function genCompetition(string $name, CompetitionType $type = CompetitionType::League): Entity
{
    return genEntity(EntityKind::Competition, $name, ['type' => $type]);
}

function genEdition(Entity $competition, string $season, ?int $sitelinks = 60): Entity
{
    return genEntity(EntityKind::Edition, "$season {$competition->name}", ['competition_id' => $competition->id, 'season' => $season], $sitelinks);
}

/**
 * Puts the clubs into an edition of a league of their own.
 *
 * @param  list<Entity>  $clubs
 * @param  array<string, mixed>  $overrides
 */
function genPlayedIn(array $clubs, string $season = '2022-23', array $overrides = []): void
{
    $edition = genEdition(genCompetition('League '.uniqid()), $season);
    genWriter()->replaceEditionTeams($edition->id, array_map(
        fn (Entity $club) => ['team_id' => $club->id, 'team_kind' => EntityKind::Club, ...genProvenance($overrides)],
        $clubs,
    ));
}

/** @param  array<string, mixed>  $overrides */
function genMatch(Entity $home, Entity $away, string $day, array $overrides = []): void
{
    genWriter()->replaceMatches([[
        'played_on' => $day, 'home_team_id' => $home->id, 'home_team_kind' => EntityKind::Club,
        'away_team_id' => $away->id, 'away_team_kind' => EntityKind::Club, 'home_score' => 1, 'away_score' => 0,
        ...genProvenance($overrides),
    ]], $day, $day);
}

/** @param  array<string, mixed>  ...$winners  rows of ['winner' => Entity] and honour overrides */
function genHonours(Entity $edition, array ...$winners): void
{
    genWriter()->replaceHonours($edition->id, array_map(function (array $row) {
        $winner = $row['winner'];
        unset($row['winner']);

        return ['winner_id' => $winner->id, ...genProvenance($row)];
    }, array_values($winners)));
}

/**
 * A nation and its national team.
 *
 * @return array{Entity, Entity}
 */
function genNation(string $name, TeamGender $gender = TeamGender::Men, ?int $sitelinks = 60): array
{
    $nation = genEntity(EntityKind::Nation, $name, [], $sitelinks);
    $label = $gender === TeamGender::Men ? "$name men's national association football team" : "$name women's national football team";

    return [$nation, genEntity(EntityKind::NationalTeam, $label, ['nation_id' => $nation->id, 'gender' => $gender], $sitelinks)];
}

/**
 * A spell row at a club or a national team.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function genSpell(Entity $team, array $overrides = []): array
{
    return [
        'team_id' => $team->id, 'team_kind' => $team->kind, 'started_on' => null, 'ended_on' => null,
        'started_year' => 2020, 'ended_year' => null, 'is_loan' => false, 'league_apps' => null, ...genProvenance(), ...$overrides,
    ];
}

/** @param  list<array<string, mixed>>  $spells */
function genPlayer(string $name, array $spells, ?int $sitelinks = 60): Entity
{
    $player = genEntity(EntityKind::Person, $name, [], $sitelinks);
    genWriter()->replaceSpells($player->id, $spells);

    return $player;
}

/**
 * A catalogue that fills every category: ten recent clubs, each with a city, a founding year, a stadium of its own and
 * a capped player of a nation of its own; a cup ten of the clubs won, a trophy nine national teams won and a league
 * with only seven distinct winners.
 *
 * @return array{clubs: list<Entity>, stadiums: list<Entity>, nations: list<array{Entity, Entity}>, players: list<Entity>, cup: Entity, trophy: Entity, league: Entity}
 */
function genCatalogue(): array
{
    $old = genClub('Old Boys');
    $clubs = $stadiums = $nations = $players = [];
    foreach (range(1, 10) as $i) {
        $clubs[] = $club = genClub("Athletic $i", "City $i", 1890 + $i);
        $stadiums[] = $stadium = genStadium("Ground $i", "City $i");
        genHomes($club, [$stadium]);
        $nations[] = $nation = genNation("Nation $i");
        $players[] = genPlayer("Player $i", [
            genSpell($nation[1], ['started_year' => 2012, 'league_apps' => 60]),
            genSpell($old, ['started_year' => 2010, 'ended_year' => 2020]),
            genSpell($club),
        ]);
    }
    genPlayedIn($clubs);

    $cup = genCompetition('Champions Cup', CompetitionType::Continental);
    foreach ($clubs as $i => $club) {
        genHonours(genEdition($cup, sprintf('%d-%02d', 2000 + $i, $i + 1)), ['winner' => $club]);
    }
    $trophy = genCompetition('Nations Trophy', CompetitionType::International);
    foreach (array_slice($nations, 0, 9) as $i => $nation) {
        genHonours(genEdition($trophy, (string) (1970 + 4 * $i)), ['winner' => $nation[1]]);
    }
    $league = genCompetition('Premier League');
    foreach ([...array_slice($clubs, 0, 7), $clubs[0]] as $i => $club) {
        genHonours(genEdition($league, sprintf('%d-%02d', 2010 + $i, 11 + $i)), ['winner' => $club]);
    }

    return compact('clubs', 'stadiums', 'nations', 'players', 'cup', 'trophy', 'league');
}

/**
 * Sixteen recent clubs with a city written twice (the club and a stadium): eight whose name holds the city and eight
 * whose name does not.
 *
 * @return array{named: array<string, string>, clean: array<string, string>, clubs: array<string, Entity>}
 */
function genCityClubs(): array
{
    $named = [
        'Southampton F.C.' => 'Southampton', 'Udinese Calcio' => 'Udine', 'Liverpool' => 'Liverpool',
        'Bayern Munich' => 'Munich', 'A.C. Ajaccio' => 'Ajaccio', 'Hamburger SV' => 'HAMBURG', 'FC Zürich' => 'Zurich',
        'AS Saint-Étienne' => 'Saint Etienne',
    ];
    $clean = [
        '1. FC Köln' => 'Cologne', 'SSC Napoli' => 'Naples', 'Everton F.C.' => 'Liverpool', 'Juventus FC' => 'Turin',
        'AFC Ajax' => 'Amsterdam', 'S.L. Benfica' => 'Lisbon', 'Celtic F.C.' => 'Glasgow', 'Atalanta BC' => 'Bergamo',
    ];
    $clubs = [];
    $i = 0;
    foreach ([...$named, ...$clean] as $name => $city) {
        $clubs[$name] = genClub($name, $city, 1880 + $i);
        genStadium("Ground $i", $city);
        $i++;
    }
    genPlayedIn(array_values($clubs));

    return compact('named', 'clean', 'clubs');
}

function genRun(bool $dryRun = false): SyncReport
{
    return app(ConnectionsGenerator::class)->run($dryRun);
}

/** @return list<Puzzle> */
function genPuzzles(?PuzzleCategory $category = null, ?PuzzleStatus $status = PuzzleStatus::Published): array
{
    return Puzzle::query()->where('game', Game::Connections)->where('source', PuzzleSource::Generated)
        ->when($category !== null, fn ($q) => $q->where('category', $category))
        ->when($status !== null, fn ($q) => $q->where('status', $status))
        ->orderBy('id')->get()->all();
}

/** @return list<string> the left or right texts of a puzzle */
function genTexts(Puzzle $puzzle, string $side): array
{
    return array_map(fn (array $pair) => $pair[$side]['text'], $puzzle->solution['pairs']);
}

/** @return list<int|null> the left or right entity ids of a puzzle */
function genIds(Puzzle $puzzle, string $side): array
{
    return array_map(fn (array $pair) => $pair[$side]['entity_id'], $puzzle->solution['pairs']);
}

/** Puts the puzzle into a round, which freezes its content and solution. */
function genPlay(Puzzle $puzzle): void
{
    $round = Round::query()->create(['round_set_id' => RoundSet::query()->create(['kind' => RoundSetKind::Solo])->id, 'game' => $puzzle->game, 'position' => 1]);
    RoundPuzzle::query()->create(['round_id' => $round->id, 'puzzle_id' => $puzzle->id, 'position' => 1]);
}

/**
 * The SQL of every insert, update and delete $callback sent.
 *
 * @return list<string>
 */
function genWrites(Closure $callback): array
{
    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete|replace)/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    $callback();

    return $writes;
}

/**
 * The left texts of a category's pairs, sorted.
 *
 * @return list<string>
 */
function genPoolLefts(PuzzleCategory $category): array
{
    $lefts = array_map(fn (Pair $pair) => $pair->left['text'], app(ConnectionsPool::class)->pairs($category, 30));
    sort($lefts);

    return $lefts;
}

/**
 * The pairs of a category as "left > right", sorted.
 *
 * @param  list<Pair>  $pairs
 * @return list<string>
 */
function genLines(array $pairs): array
{
    $lines = array_map(fn (Pair $pair) => $pair->left['text'].' > '.$pair->right['text'], $pairs);
    sort($lines);

    return $lines;
}

it('writes published puzzles of every category with its title, eight pairs, a difficulty and its entity links', function () {
    $catalogue = genCatalogue();

    $report = genRun();

    $titles = [
        'club_stadium' => ['Match the stadium to its club'],
        'club_city' => ['Match the club to its city'],
        'club_founded' => ['Match the club to the year it was founded'],
        'player_national_team' => ['Match the player to his country'],
        'player_club' => ['Match the player to his current club'],
        'winner_year' => ['Match the Champions Cup winner to the season', 'Match the Nations Trophy winner to the year'],
    ];
    foreach (PuzzleCategory::cases() as $category) {
        $puzzles = genPuzzles($category);
        expect($puzzles)->toHaveCount($category === PuzzleCategory::WinnerYear ? 4 : 3)
            ->and($report->count($category->value, SyncReport::CREATED))->toBe(count($puzzles));
        $seen = [];
        foreach ($puzzles as $puzzle) {
            $seen[$puzzle->content['title']] = true;
            expect($puzzle->content['title'])->toBeIn($titles[$category->value])
                ->and($puzzle->solution['pairs'])->toHaveCount(8)
                ->and($puzzle->difficulty)->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(5)
                ->and($puzzle->label)->toMatch('/^'.$category->value.':[0-9a-f]{12}$/')
                ->and($puzzle->published_at)->not->toBeNull();

            $context = match ($puzzle->content['title']) {
                'Match the Champions Cup winner to the season' => $catalogue['cup']->id,
                'Match the Nations Trophy winner to the year' => $catalogue['trophy']->id,
                default => null,
            };
            expect($puzzle->context_id)->toBe($context);

            $wanted = [];
            foreach (['left' => PuzzleEntityRole::Left, 'right' => PuzzleEntityRole::Right] as $side => $role) {
                foreach (array_filter(genIds($puzzle, $side)) as $id) {
                    $wanted[] = "$id {$role->value}";
                }
            }
            if ($context !== null) {
                $wanted[] = "$context ".PuzzleEntityRole::Context->value;
            }
            $links = PuzzleEntity::query()->where('puzzle_id', $puzzle->id)->get()
                ->map(fn (PuzzleEntity $link) => "{$link->entity_id} {$link->role->value}")->all();
            sort($links);
            sort($wanted);
            expect($links)->toBe($wanted);

            // City and year texts are no entities; every other side is one.
            $texts = in_array($category, [PuzzleCategory::ClubCity, PuzzleCategory::ClubFounded], true);
            expect(array_filter(genIds($puzzle, 'left')))->toHaveCount(8)
                ->and(array_filter(genIds($puzzle, 'right')))->toHaveCount($texts ? 0 : 8);
        }
        expect(array_keys($seen))->toHaveCount(count($titles[$category->value]));
    }
});

it('gives every left item exactly one right one: no two equal texts on a side and no team twice', function () {
    config(['content.connections.per_category' => 30, 'content.connections.per_competition' => 15]);
    $catalogue = genCatalogue();
    // Two clubs in one city, two founded in one year, two players of one name, and a club that won the cup twice.
    $twin = genClub('Twin United', 'City 1', 1891);
    genPlayedIn([$twin]);
    genPlayer('Player 1', [genSpell(genNation('Nation 11')[1], ['league_apps' => 70])]);
    genHonours(genEdition($catalogue['cup'], '2015-16'), ['winner' => $catalogue['clubs'][0]]);

    genRun();

    $puzzles = genPuzzles();
    expect(count($puzzles))->toBeGreaterThan(30);
    foreach ($puzzles as $puzzle) {
        foreach (['left', 'right'] as $side) {
            expect(array_unique(array_map(TextNormalizer::norm(...), genTexts($puzzle, $side))))->toHaveCount(8);
        }
        expect(array_unique(genIds($puzzle, 'left')))->toHaveCount(8);
    }
});

it('takes a stadium only when it is the one open home of one recent club', function () {
    [$one, $two, $three, $four, $five, $six, $seven] = array_map(
        fn (int $i) => genClub("Club $i"),
        range(1, 7),
    );
    genPlayedIn([$one, $two, $three, $four, $five, $six]);
    $shared = genStadium('Shared Park');
    genHomes($one, [genStadium('Own Park')]);
    genHomes($two, [$shared]);
    // Not a recent club, yet it shares the ground.
    genHomes($seven, [$shared]);
    genHomes($three, [genStadium('First Park')], [genStadium('Second Park')]);
    genHomes($four, [genStadium('Disputed Park'), GEN_CONFLICT]);
    genHomes($five, [genStadium('Left Park'), ['to_year' => 2001]], [genStadium('New Park')]);
    genHomes($six, [genStadium('Gone Park'), ['to_year' => 2001]]);

    $pairs = app(ConnectionsPool::class)->pairs(PuzzleCategory::ClubStadium, 30);

    expect(genLines($pairs))->toBe(['New Park > Club 5', 'Own Park > Club 1']);
});

it('counts a club as recent from a competition, a title or a match of 2020 or later that is not disputed', function () {
    $club = fn (string $name) => genClub($name, null, 1900);
    genPlayedIn([$club('In an edition')], '2019-20');
    genPlayedIn([$club('Long ago')], '2018-19');
    genPlayedIn([$club('Disputed entry')], '2022-23', GEN_CONFLICT);
    genHonours(genEdition(genCompetition('Cup A'), '2021'), ['winner' => $club('Champion')]);
    genHonours(genEdition(genCompetition('Cup B'), '2021'), ['winner' => $club('Disputed champion'), ...GEN_CONFLICT]);
    genMatch($club('Home side'), $club('Away side'), '2020-07-01');
    genMatch($club('Early home'), $club('Early away'), '2020-06-30');
    genMatch($club('Disputed home'), $club('Disputed away'), '2023-01-01', GEN_CONFLICT);
    $club('Never seen');

    expect(genPoolLefts(PuzzleCategory::ClubFounded))->toBe(['Away side', 'Champion', 'Home side', 'In an edition']);
});

it('takes no player or club below the popularity threshold, without sitelinks or without a QID', function () {
    $clubs = [
        genClub('Popular', 'Town', 1901, 30), genClub('Obscure', 'Town', 1902, 29), genClub('Uncounted', 'Town', 1903, null),
        genWriter()->create(EntityKind::Club, 'Unlinked', ['city' => 'Town', 'founded_year' => 1904]),
    ];
    genPlayedIn($clubs);
    foreach ($clubs as $i => $club) {
        genHomes($club, [genStadium("Park $i", null, 1)]);
    }
    [, $team] = genNation('Land', TeamGender::Men, 1);
    genPlayer('Star', [genSpell($team, ['league_apps' => 80]), genSpell($clubs[0])], 30);
    genPlayer('Unknown', [genSpell($team, ['league_apps' => 80]), genSpell($clubs[0])], 29);
    genPlayer('Blank', [genSpell($team, ['league_apps' => 80]), genSpell($clubs[0])], null);
    genPlayer('Star at a small club', [genSpell($team, ['league_apps' => 80]), genSpell($clubs[1])]);

    // A stadium and a nation need no popularity of their own.
    expect(genPoolLefts(PuzzleCategory::ClubStadium))->toBe(['Park 0'])
        ->and(genPoolLefts(PuzzleCategory::ClubCity))->toBe(['Popular'])
        ->and(genPoolLefts(PuzzleCategory::ClubFounded))->toBe(['Popular'])
        ->and(genPoolLefts(PuzzleCategory::PlayerNationalTeam))->toBe(['Star', 'Star at a small club'])
        ->and(genPoolLefts(PuzzleCategory::PlayerClub))->toBe(['Star']);
});

it('asks for a city only when it is written more than once, and for a founding year when there is one', function () {
    $clubs = [genClub('Paired', 'Porto', 1893), genClub('Housed', 'Łódź'), genClub('Alone', 'Nowhere'), genClub('Homeless')];
    genPlayedIn($clubs);
    genClub('Second', 'porto');
    genStadium('Hall', 'Lodz');

    $pairs = app(ConnectionsPool::class)->pairs(PuzzleCategory::ClubCity, 30);

    expect(genLines($pairs))->toBe(['Housed > Łódź', 'Paired > Porto'])
        ->and(array_map(fn (Pair $p) => $p->right['entity_id'], $pairs))->toBe([null, null])
        ->and(genLines(app(ConnectionsPool::class)->pairs(PuzzleCategory::ClubFounded, 30)))->toBe(['Paired > 1893']);
});

it('drops a club whose name gives its founding year away, from that category only', function () {
    $clubs = [genClub('Como 1907', 'Town', 1907), genClub('TSG 1899 Hoffenheim', 'Town', 1899), genClub('Club 1907', 'Town', 1910)];
    genPlayedIn($clubs);

    expect(genPoolLefts(PuzzleCategory::ClubFounded))->toBe(['Club 1907'])
        ->and(genPoolLefts(PuzzleCategory::ClubCity))->toBe(['Club 1907', 'Como 1907', 'TSG 1899 Hoffenheim']);
});

it('drops a club whose name holds the last two digits of its founding year as a number of their own', function () {
    $clubs = [
        genClub('Schalke 04', 'Town', 1904), genClub('SV Darmstadt 98', 'Town', 1898), genClub('1. FSV Mainz05', 'Town', 1905),
        genClub("Borussia '09", 'Town', 1909),
        // Numbers that are not the year's last two digits, or only part of a longer number, give nothing away.
        genClub('Hannover 96', 'Town', 1900), genClub('1. FC Union', 'Town', 1901), genClub('TSV 1860', 'Town', 1960),
        genClub('Club 104', 'Town', 1904), genClub('Club 040', 'Town', 2004), genClub('Bayer 4', 'Town', 1904),
    ];
    genPlayedIn($clubs);

    expect(genPoolLefts(PuzzleCategory::ClubFounded))->toBe(['1. FC Union', 'Bayer 4', 'Club 040', 'Club 104', 'Hannover 96', 'TSV 1860'])
        ->and(genPoolLefts(PuzzleCategory::ClubCity))->toHaveCount(10);
});

it('drops a club whose name holds its city, in any letter case, accent or punctuation, from that category only', function () {
    $city = genCityClubs();
    $clean = array_map(fn (string $name, string $town) => "$name > $town", array_keys($city['clean']), array_values($city['clean']));
    sort($clean);

    expect(genLines(app(ConnectionsPool::class)->pairs(PuzzleCategory::ClubCity, 30)))->toBe($clean)
        ->and(genPoolLefts(PuzzleCategory::ClubFounded))->toHaveCount(16);
});

it('makes no club to city puzzle with a city inside a club name', function () {
    $city = genCityClubs();

    $report = genRun();

    $puzzles = genPuzzles(PuzzleCategory::ClubCity);
    expect($puzzles)->toHaveCount(1);
    $lefts = genTexts($puzzles[0], 'left');
    sort($lefts);
    $clean = array_keys($city['clean']);
    sort($clean);
    expect($lefts)->toBe($clean);
    foreach ($puzzles[0]->solution['pairs'] as $pair) {
        expect(str_contains(mb_strtolower($pair['left']['text']), mb_strtolower($pair['right']['text'])))->toBeFalse();
    }
    expect($report->notes())->toContain('club_city: 1 of 3 puzzles');
});

it('retires a published club to city puzzle that holds a city inside a club name, and keeps its played solution', function () {
    $city = genCityClubs();
    $pairs = array_map(fn (string $name, string $town) => [
        'left' => ['text' => $name, 'entity_id' => $city['clubs'][$name]->id], 'right' => ['text' => $town, 'entity_id' => null],
    ], array_keys($city['named']), array_values($city['named']));
    $legacy = Puzzle::query()->create([
        'game' => Game::Connections, 'source' => PuzzleSource::Generated, 'status' => PuzzleStatus::Published,
        'label' => 'club_city:legacy', 'category' => PuzzleCategory::ClubCity,
        'content' => ['title' => PuzzleCategory::ClubCity->title()], 'solution' => ['pairs' => $pairs], 'published_at' => now(),
    ]);
    genPlay($legacy);
    $solution = $legacy->fresh()->solution;

    $report = genRun();

    expect($legacy->fresh()->status)->toBe(PuzzleStatus::Retired)
        ->and($legacy->fresh()->solution)->toEqual($solution)
        ->and(RoundPuzzle::query()->where('puzzle_id', $legacy->id)->count())->toBe(1)
        ->and($report->count('club_city', SyncReport::RETIRED))->toBe(1)
        ->and(Puzzle::query()->where('supersedes_id', $legacy->id)->count())->toBe(0);
    $published = genPuzzles(PuzzleCategory::ClubCity);
    expect($published)->not->toBe([]);
    foreach ($published as $puzzle) {
        expect(array_intersect(genTexts($puzzle, 'left'), array_keys($city['named'])))->toBe([]);
    }
});

it('leaves out the wrong founding year the config names, and nothing else about the club', function () {
    $torino = genKnown('Q2768', EntityKind::Club, 'Torino FC', ['city' => 'Turin', 'founded_year' => 2005]);
    genPlayedIn([$torino, genClub('Other', 'Turin', 2005)]);
    genHomes($torino, [genStadium('Stadio Grande', 'Turin')]);

    expect(genPoolLefts(PuzzleCategory::ClubFounded))->toBe(['Other'])
        ->and(genPoolLefts(PuzzleCategory::ClubCity))->toBe(['Other', 'Torino FC'])
        ->and(genPoolLefts(PuzzleCategory::ClubStadium))->toBe(['Stadio Grande']);

    // Only the wrong year is excluded: once the catalogue is corrected, the club is asked about again.
    genKnown('Q2768', EntityKind::Club, 'Torino FC', ['city' => 'Turin', 'founded_year' => 1906]);

    expect(genPoolLefts(PuzzleCategory::ClubFounded))->toBe(['Other', 'Torino FC']);
});

it('leaves out the title the config names, and none of the club\'s other titles', function () {
    $league = genKnown('Q13394', EntityKind::Competition, 'Ligue 1', ['type' => CompetitionType::League]);
    $stripped = genKnown('Q1231072', EntityKind::Edition, '1992-93 Ligue 1', ['competition_id' => $league->id, 'season' => '1992-93']);
    $marseille = genKnown('Q132885', EntityKind::Club, 'Olympique de Marseille', ['founded_year' => 1899]);
    genHonours($stripped, ['winner' => $marseille]);
    genHonours(genEdition($league, '1991-92'), ['winner' => $marseille]);
    genHonours(genEdition($league, '1993-94'), ['winner' => genClub('Paris')]);
    genPlayedIn([$marseille]);
    $titles = fn () => genLines(app(ConnectionsPool::class)->winners(30)[0]['pairs']);

    expect($titles())->toBe(['Olympique de Marseille > 1991-92', 'Paris > 1993-94'])
        ->and(genPoolLefts(PuzzleCategory::ClubFounded))->toBe(['Olympique de Marseille']);

    // The excluded row still counts: a second title row for that season does not become its only winner.
    genHonours($stripped, ['winner' => $marseille], ['winner' => genClub('Runner-up')]);

    expect($titles())->toBe(['Olympique de Marseille > 1991-92', 'Paris > 1993-94']);
});

it('does not take an excluded title as a sign that a club is recent', function () {
    $edition = genEdition(genCompetition('Cup'), '2021');
    $champion = genClub('Champion', null, 1900);
    genHonours($edition, ['winner' => $champion]);

    expect(genPoolLefts(PuzzleCategory::ClubFounded))->toBe(['Champion']);

    config(['content.connections.excluded.honours' => [['edition' => $edition->wikidata_qid, 'winner' => $champion->wikidata_qid]]]);

    expect(genPoolLefts(PuzzleCategory::ClubFounded))->toBe([]);
});

it('takes a player to his country on fifty or more undisputed caps for one nation, shown by the nation name', function () {
    [$france, $french] = genNation('France');
    [, $other] = genNation('Elsewhere');
    [, $women] = genNation('Distaff', TeamGender::Women);
    genPlayer('Fifty', [genSpell($french, ['started_year' => 2010, 'ended_year' => 2014, 'league_apps' => 20]), genSpell($french, ['league_apps' => 30])]);
    genPlayer('Forty-nine', [genSpell($french, ['league_apps' => 49])]);
    genPlayer('Disputed', [genSpell($french, ['started_year' => 2010, 'league_apps' => 20]), genSpell($french, ['league_apps' => 30, ...GEN_CONFLICT])]);
    genPlayer('Two nations', [genSpell($french, ['league_apps' => 60]), genSpell($other, ['started_year' => 2005, 'league_apps' => 2])]);
    genPlayer('Youth elsewhere', [genSpell($french, ['league_apps' => 60]), genSpell($other, ['started_year' => 2005, 'league_apps' => 0])]);
    genPlayer('Women only', [genSpell($women, ['league_apps' => 90])]);
    $coach = genEntity(EntityKind::Person, 'Coach');
    DB::table('spells')->insert(['person_id' => $coach->id, 'team_id' => $french->id, 'team_kind' => 'national_team', 'role' => SpellRole::Coach->value, 'is_loan' => false, 'league_apps' => 90]);

    $pairs = app(ConnectionsPool::class)->pairs(PuzzleCategory::PlayerNationalTeam, 30);

    expect(genLines($pairs))->toBe(['Fifty > France', 'Youth elsewhere > France'])
        ->and($pairs[0]->right['entity_id'])->toBe($france->id);
});

it('takes a player to a current club only when one undisputed open spell since 2018 is at a recent club', function () {
    [$now, $before] = [genClub('Now FC'), genClub('Before FC')];
    $past = genClub('Dormant FC');
    genPlayedIn([$now, $before]);
    [, $team] = genNation('Land');
    $caps = genSpell($team, ['league_apps' => 80]);
    genPlayer('Moved', [$caps, genSpell($before, ['started_year' => 2012, 'ended_year' => 2018]), genSpell($now, ['started_year' => 2018])]);
    genPlayer('Too long', [$caps, genSpell($now, ['started_year' => 2017])]);
    genPlayer('Two open', [$caps, genSpell($now, ['started_year' => 2021]), genSpell($before, ['started_year' => 2015])]);
    genPlayer('Retired', [$caps, genSpell($now, ['ended_year' => 2023])]);
    genPlayer('Disputed move', [$caps, genSpell($now, GEN_CONFLICT)]);
    genPlayer('Dormant', [$caps, genSpell($past)]);
    genPlayer('Uncapped', [genSpell($now)]);

    $pairs = app(ConnectionsPool::class)->pairs(PuzzleCategory::PlayerClub, 30);

    expect(genLines($pairs))->toBe(['Moved > Now FC'])
        ->and($pairs[0]->avoids)->toBe(['e:'.$before->wikidata_qid])
        ->and($pairs[0]->uses)->toContain('e:'.$now->wikidata_qid);
});

it('never puts a player into a puzzle with another of his clubs', function () {
    config(['content.connections.per_category' => 20]);
    $clubs = array_map(fn (int $i) => genClub("Club $i"), range(1, 9));
    genPlayedIn($clubs);
    foreach ($clubs as $i => $club) {
        [, $team] = genNation("Nation $i");
        $former = $i === 0 ? [genSpell($clubs[1], ['started_year' => 2012, 'ended_year' => 2019])] : [];
        genPlayer("Player $i", [genSpell($team, ['league_apps' => 80]), genSpell($club), ...$former]);
    }

    genRun();

    $puzzles = genPuzzles(PuzzleCategory::PlayerClub);
    expect($puzzles)->toHaveCount(2);
    foreach ($puzzles as $puzzle) {
        $lefts = genTexts($puzzle, 'left');
        expect(in_array('Player 0', $lefts, true) && in_array('Club 2', genTexts($puzzle, 'right'), true))->toBeFalse();
    }
});

it('takes a winner from an edition with one undisputed title, a popular club or a national team of a nation', function () {
    $cup = genCompetition('World Cup', CompetitionType::International);
    [$france, $french] = genNation('France', TeamGender::Men, 5);
    $stateless = genEntity(EntityKind::NationalTeam, 'Stateless team', ['gender' => TeamGender::Men]);
    $club = genClub('Winners');
    genHonours(genEdition($cup, '1998', 40), ['winner' => $french]);
    genHonours(genEdition($cup, '2002'), ['winner' => $club, ...GEN_CONFLICT]);
    genHonours(genEdition($cup, '2006'), ['winner' => $club], ['winner' => $french]);
    genHonours(genEdition($cup, '2010'), ['winner' => genClub('Minnows', null, null, 29)]);
    genHonours(genEdition($cup, '2014'), ['winner' => $stateless]);
    genHonours(genEdition($cup, '2018'), ['winner' => genEntity(EntityKind::Person, 'A person')]);
    genHonours(genEdition($cup, '2022'), ['winner' => $club]);
    genCompetition('Never played');

    $winners = app(ConnectionsPool::class)->winners(30);

    expect($winners)->toHaveCount(1)
        ->and($winners[0]['qid'])->toBe($cup->wikidata_qid)
        ->and($winners[0]['id'])->toBe($cup->id)
        ->and($winners[0]['name'])->toBe('World Cup')
        ->and($winners[0]['international'])->toBeTrue()
        ->and(genLines($winners[0]['pairs']))->toBe(['France > 1998', 'Winners > 2022']);
    $byRight = collect($winners[0]['pairs'])->keyBy(fn (Pair $p) => $p->right['text']);
    // The national team is linked, not its nation; the score is the lower count of the winner and the edition.
    expect($byRight['1998']->left)->toBe(['text' => 'France', 'entity_id' => $french->id])
        ->and($byRight['1998']->score)->toBe(5)
        ->and($byRight['2022']->score)->toBe(60)
        ->and($byRight['1998']->uses)->not->toContain('e:'.$france->wikidata_qid);
    expect(fn () => app(ConnectionsPool::class)->pairs(PuzzleCategory::WinnerYear, 30))->toThrow(LogicException::class);
});

it('makes no puzzle of a competition with seven distinct winners, and says so', function () {
    $catalogue = genCatalogue();

    $report = genRun();

    expect(Puzzle::query()->where('context_id', $catalogue['league']->id)->count())->toBe(0)
        ->and($report->notes())->toContain('winner_year: Premier League has 7 distinct winners, 8 needed: no puzzle');
});

it('notes a category that falls short of its target', function () {
    config(['content.connections.per_category' => 100]);
    genCatalogue();

    $report = genRun();

    $made = count(genPuzzles(PuzzleCategory::ClubStadium));
    expect($made)->toBeGreaterThan(0)->toBeLessThanOrEqual(45)
        ->and($report->notes())->toContain("club_stadium: $made of 100 puzzles");
});

it('dates the puzzles of facts that change with the latest fetched spell, and only those', function () {
    $catalogue = genCatalogue();
    DB::table('spells')->where('person_id', $catalogue['players'][3]->id)->update(['retrieved_at' => '2026-12-02']);

    genRun();

    foreach (genPuzzles() as $puzzle) {
        $dated = in_array($puzzle->category, [PuzzleCategory::ClubStadium, PuzzleCategory::PlayerClub], true);
        expect($puzzle->facts_as_of?->format('Y-m-d'))->toBe($dated ? '2026-12-02' : null);
    }
});

it('makes no dated puzzle while no spell says when it was fetched', function () {
    genCatalogue();
    DB::table('spells')->update(['retrieved_at' => null]);

    $report = genRun();

    expect(genPuzzles(PuzzleCategory::ClubStadium))->toBe([])
        ->and(genPuzzles(PuzzleCategory::PlayerClub))->toBe([])
        ->and(genPuzzles(PuzzleCategory::ClubCity))->toHaveCount(3)
        ->and($report->notes())->toContain('club_stadium, player_club: no spell has a retrieved_at, so facts_as_of is unknown: no puzzle');
});

it('changes, creates and retires nothing the second time, and asks no server', function () {
    genCatalogue();
    $first = genRun();
    $made = count(genPuzzles());
    $this->travel(5)->minutes();

    $writes = genWrites(function () use (&$second) {
        $second = genRun();
    });

    expect($writes)->toBe([])
        ->and($first->changed())->toBeTrue()
        ->and($second->changed())->toBeFalse()
        ->and(array_sum(array_map(fn (PuzzleCategory $c) => $second->count($c->value, SyncReport::UNCHANGED), PuzzleCategory::cases())))->toBe($made)
        ->and(count(genPuzzles(null, null)))->toBe($made);
    Http::assertNothingSent();
});

it('supersedes a played puzzle whose text changed and updates an unplayed one in place', function () {
    $catalogue = genCatalogue();
    genRun();
    $holding = fn (Entity $club) => array_values(array_filter(genPuzzles(PuzzleCategory::ClubStadium), fn (Puzzle $p) => in_array($club->id, genIds($p, 'right'), true)));
    // Three puzzles of eight pairs from ten clubs: some club is in two of them.
    $renamed = collect($catalogue['clubs'])->firstOrFail(fn (Entity $club) => count($holding($club)) >= 2);
    $affected = $holding($renamed);
    [$played, $unplayed] = $affected;
    genPlay($played);
    $solution = $played->fresh()->solution;
    genWriter()->syncCatalogue(EntityKind::Club, $renamed->wikidata_qid, 'Renamed Athletic', [], false);

    $report = genRun();

    expect($played->fresh()->status)->toBe(PuzzleStatus::Retired)
        ->and($played->fresh()->solution)->toEqual($solution);
    $successor = Puzzle::query()->where('supersedes_id', $played->id)->sole();
    expect($successor->status)->toBe(PuzzleStatus::Published)
        ->and($successor->label)->toBe($played->label)
        ->and(genTexts($successor, 'right'))->toContain('Renamed Athletic')
        ->and($unplayed->fresh()->status)->toBe(PuzzleStatus::Published)
        ->and(genTexts($unplayed->fresh(), 'right'))->toContain('Renamed Athletic')
        ->and(Puzzle::query()->where('supersedes_id', $unplayed->id)->count())->toBe(0)
        ->and($report->count('club_stadium', SyncReport::SUPERSEDED))->toBe(1)
        ->and($report->count('club_stadium', SyncReport::UPDATED))->toBe(count($affected) - 1);
});

it('changes the difficulty of a played puzzle in place', function () {
    $catalogue = genCatalogue();
    genRun();
    $puzzle = genPuzzles(PuzzleCategory::ClubCity)[0];
    expect($puzzle->difficulty)->toBe(3);
    genPlay($puzzle);
    foreach ($catalogue['clubs'] as $club) {
        genWriter()->syncCatalogue(EntityKind::Club, $club->wikidata_qid, $club->name, [], false, 120);
    }

    $report = genRun();

    expect($puzzle->fresh()->difficulty)->toBe(1)
        ->and($puzzle->fresh()->status)->toBe(PuzzleStatus::Published)
        ->and($report->count('club_city', SyncReport::UPDATED))->toBe(3)
        ->and($report->count('club_city', SyncReport::SUPERSEDED))->toBe(0);
});

it('retires a puzzle the catalogue no longer gives, and keeps the solution of a played one', function () {
    genCatalogue();
    genRun();
    $old = genPuzzles(PuzzleCategory::ClubStadium);
    genPlay($old[0]);
    $solution = $old[0]->fresh()->solution;
    // Three of the ten homes go: seven pairs make no puzzle.
    DB::table('club_stadiums')->orderBy('id')->limit(3)->delete();

    $report = genRun();

    expect(genPuzzles(PuzzleCategory::ClubStadium))->toBe([])
        ->and($report->count('club_stadium', SyncReport::RETIRED))->toBe(3)
        ->and($old[0]->fresh()->status)->toBe(PuzzleStatus::Retired)
        ->and($old[0]->fresh()->solution)->toEqual($solution);
});

it('never touches a puzzle of another source', function () {
    genCatalogue();
    genRun();
    $copy = genPuzzles(PuzzleCategory::ClubCity)[0];
    $others = array_map(fn (PuzzleSource $source) => Puzzle::query()->create([
        'game' => Game::Connections, 'source' => $source, 'status' => PuzzleStatus::Published, 'label' => $copy->label,
        'category' => PuzzleCategory::ClubCity, 'content' => ['title' => 'Mine'], 'solution' => $copy->solution,
    ]), [PuzzleSource::Seed, PuzzleSource::Authored]);
    $before = DB::table('puzzles')->whereIn('id', array_column($others, 'id'))->orderBy('id')->get()->all();
    DB::table('club_stadiums')->delete();
    DB::table('edition_teams')->delete();
    DB::table('honours')->delete();
    $this->travel(5)->minutes();

    genRun();

    expect(DB::table('puzzles')->whereIn('id', array_column($others, 'id'))->orderBy('id')->get()->all())->toEqual($before)
        ->and(genPuzzles(PuzzleCategory::ClubCity))->toBe([]);
});

it('writes nothing on a dry run and reports what a run would do', function () {
    genCatalogue();

    $dry = genRun(true);

    expect(Puzzle::query()->count())->toBe(0)
        ->and(PuzzleEntity::query()->count())->toBe(0);
    $real = genRun();
    expect($dry->lines())->toBe($real->lines())
        ->and($dry->notes())->toBe($real->notes())
        ->and($real->count('club_stadium', SyncReport::CREATED))->toBe(3);
});

it('content:generate-connections reports what it does and how many puzzles are published', function () {
    genCatalogue();
    $run = function (array $options = []): array {
        expect(Artisan::call('content:generate-connections', $options))->toBe(0);

        return explode("\n", mb_rtrim(Artisan::output()));
    };

    $dry = $run(['--dry-run' => true]);
    expect($dry[0])->toBe('Dry run: nothing was written. The generator would do:')
        ->and($dry)->toContain('  club_stadium: 3 created', '  winner_year: 4 created')
        ->and(end($dry))->toBe('Published Connections puzzles: 0')
        ->and(implode("\n", $dry))->not->toContain('puzzle_scopes: ')
        ->and(Puzzle::query()->count())->toBe(0);

    $real = $run();
    expect($real[0])->toBe('Connections puzzles generated:')
        ->and($real)->toContain('  club_stadium: 3 created', '  winner_year: Premier League has 7 distinct winners, 8 needed: no puzzle')
        ->and(implode("\n", $real))->toContain('puzzle_scopes: ')
        ->and(end($real))->toBe('Published Connections puzzles: 19');
});

it('ConnectionsGeneratorSeeder generates and prints, and db:seed runs it before the scopes', function () {
    // db:seed also syncs the content pack: the live one's hand-written files are enough here.
    config(['content.path' => ContentPackFixture::liveWithoutGenerated()]);
    genCatalogue();

    $this->artisan('db:seed', ['--class' => ConnectionsGeneratorSeeder::class, '--force' => true])
        ->expectsOutputToContain('club_stadium: 3 created')
        ->doesntExpectOutputToContain('puzzle_scopes: ')
        ->assertSuccessful();
    expect(genPuzzles())->toHaveCount(19);

    expect(Artisan::call('db:seed', ['--force' => true]))->toBe(0);
    $output = Artisan::output();
    expect($output)->toContain('club_stadium: ')->toContain('puzzle_scopes: ')
        ->and(mb_strpos($output, 'club_stadium: '))->toBeLessThan(mb_strpos($output, 'puzzle_scopes: '));
});
