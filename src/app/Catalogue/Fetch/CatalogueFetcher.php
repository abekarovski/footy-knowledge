<?php

namespace App\Catalogue\Fetch;

use App\Catalogue\CatalogueSnapshot;
use App\Content\Drafting\PeopleDrafter;
use App\Content\Drafting\WikidataItems;
use App\Content\Wikidata\WikidataClient;
use App\Enums\Confederation;
use App\Enums\EntityKind;
use App\Enums\Position;
use App\Support\TextNormalizer;
use JsonException;
use RuntimeException;

/**
 * Builds the catalogue snapshot rows from Wikidata: footballers (P106 Q937857) with at least N sitelinks plus the
 * people of the content pack, the clubs of their spells, those clubs' home venues, and the nations all of them name.
 * The QID list comes from SPARQL (one query per sitelink range, so each finishes well inside the query service's
 * 60 s limit), everything else from wbgetentities through WikidataClient::entities(). A nation whose players' P54
 * national teams give no FIFA code or no confederation (none at all included) gets its teams from one more SPARQL
 * query per LOOKUP_BATCH nations (nationalTeamQuery()); the national teams give the FIFA codes and, through their
 * associations' P463, the confederations. Only the
 * properties named below are read: no transfer fees, no market values.
 *
 * @phpstan-type Report array{counts: array<string, int>, skipped: list<string>, classes: list<array{qid: string, label: string|null, count: int}>, positions: list<array{qid: string, label: string|null, count: int}>, codes: list<string>, confederations: list<string>}
 * @phpstan-type Result array{snapshot: array<string, list<array<string, mixed>>>, report: Report}
 */
final class CatalogueFetcher
{
    /**
     * The people queries cover [min, min + 10), [min + 10, min + 30) and [min + 30, ∞) sitelinks. With min 30 they
     * took 10 s, 15 s and 39 s on 2026-11-29, where the single query was cut off at 60 s.
     */
    public const array SHARD_OFFSETS = [0, 10, 30];

    public const string DATE_OF_BIRTH = 'P569';

    public const string CITIZENSHIP = 'P27';

    public const string COUNTRY_FOR_SPORT = 'P1532';

    public const string POSITION = 'P413';

    public const string MEMBER_OF_SPORTS_TEAM = 'P54';

    public const string START_TIME = 'P580';

    public const string END_TIME = 'P582';

    /** acquisition transaction (P1642) loan (Q2914547): a loan spell. */
    public const string ACQUISITION = 'P1642';

    public const string LOAN = 'Q2914547';

    public const string COUNTRY = 'P17';

    public const string HEADQUARTERS = 'P159';

    public const string INCEPTION = 'P571';

    public const string HOME_VENUE = 'P115';

    public const string CAPACITY = 'P1083';

    public const string OPENING = 'P1619';

    public const string LOCATED_IN = 'P131';

    public const string FIFA_CODE = 'P3441';

    /** member of (P463): a national association's membership of its confederation. */
    public const string MEMBER_OF = 'P463';

    /** owned by (P127): a national team's national association (England, Q47762, is owned by The FA, Q9500). */
    public const string OWNED_BY = 'P127';

    /**
     * The confederation items a P463 (member of) statement can point at, checked on Wikidata on 2026-11-29 (English
     * label and description). FIFA (Q253414) is not one: every association is a member of it too.
     *
     * @var array<string, Confederation>
     */
    public const array CONFEDERATIONS = [
        'Q35572' => Confederation::Uefa, // Union of European Football Associations
        'Q58733' => Confederation::Conmebol, // CONMEBOL
        'Q160549' => Confederation::Concacaf, // CONCACAF
        'Q168360' => Confederation::Caf, // Confederation of African Football
        'Q83276' => Confederation::Afc, // Asian Football Confederation
        'Q180344' => Confederation::Ofc, // Oceania Football Confederation
    ];

    /**
     * P3441 (FIFA country code) values that are no FIFA code, never a nation's fifa_code (owner decision on issue
     * #19); checked on Wikidata on 2026-11-29. The code is left out wherever it comes from, and the report lists it.
     */
    public const array NON_FIFA_CODES = [
        // Great Britain women's Olympic association football team (Q918209), P1532 United Kingdom (Q145): FIFA has no
        // British member. The team is a national Olympic football team (TeamClassifier::EXCLUDED_CLASSES), so the
        // national-team lookup does not use it today; the entry keeps GBR out should its classes change.
        'GBR' => 'Great Britain Olympic team (Q918209), no FIFA member',
        // Northern Cyprus national football team (Q603750), P1532 Northern Cyprus (Q23681), owned by the Cyprus
        // Turkish Football Federation (Q2565534), which has no P463 (member of) FIFA.
        'NCY' => 'Northern Cyprus (Q603750, Cyprus Turkish Football Federation), no FIFA member',
        // Monaco national football team (Q877555), P1532 Monaco (Q235), owned by the Monegasque Football Federation
        // (Q15091568), which has no P463 (member of) at all: Monaco is no FIFA member.
        'MCO' => 'Monaco (Q877555, Monegasque Football Federation), no FIFA member',
    ];

    /**
     * Nations per national-team lookup query. The query for the 156 nations of the snapshot of 2026-11-29 took 10.2 s
     * (1,423 rows), well inside the query service's 60 s limit.
     */
    public const int LOOKUP_BATCH = 100;

    public const int MAX_NAME = 150;

    public const int MAX_CITY = 100;

    /**
     * How many P131 (located in) levels above a club's headquarters or a stadium's place the nation walk looks.
     * Checked on Wikidata on 2026-11-29: Manchester United's headquarters reach England on the fifth item
     * (Manchester, Manchester, Greater Manchester, North West England, England), Eastleigh F.C.'s on the seventh
     * (Eastleigh, Eastleigh Town, Eastleigh, Hampshire, Hampshire, South East England, England).
     */
    public const int PLACE_DEPTH = 8;

    /**
     * Items whose Wikidata data is vandalised, reviewed one by one: each is left out of the snapshot like an item
     * without an English label (a pack entity keeps the pack's name), so are the spells and club stadiums that point
     * at it, its label is never a city, and the report lists it. An item comes off the list in a reviewed change once
     * Wikidata is reverted; the fetch never invents a replacement name.
     *
     * Q2333719 (Club Atlético Estudiantes, Caseros, Buenos Aires): English label set to "Club Atlético Gordo pancho
     * Agusneta" by the temporary account ~2026-61250-24 in revision 2572374037 (2026-11-20T01:42:45Z), right after
     * the same account renamed the Spanish label to "Club Atlético La Agusneta" (revision 2572373312). Still the
     * current revision and label on 2026-11-29 (action=query&prop=revisions and wbgetentities, checked live).
     *
     * Q116753805 (Ousmane Diomande, Ivorian defender): statements rewritten by the temporary account ~2026-57432-46 in
     * revisions 2576066784 to 2576068813 (2026-11-29T13:21:28Z to 13:31:32Z): P54 spells replaced, P413 politician
     * (Q82955), P569 2001-09-11, P1532 Ankara (Q3640), P31 donkey (Q3537778), P735 Adolf. The same account's earlier
     * edits to this item were reverted on 2026-10-29 (revision 2562303040). Still the current revision on 2026-11-29
     * (action=query&prop=revisions and wbgetentities, checked live).
     */
    public const array QUARANTINED = [
        'Q2333719' => 'English label vandalised in revision 2572374037 of 2026-11-20, not reverted on 2026-11-29',
        'Q116753805' => 'statements vandalised in revisions 2576066784 to 2576068813 of 2026-11-29, not reverted on 2026-11-29',
    ];

    /**
     * Place statements whose value is a wrong item on Wikidata, reviewed one by one, by item, property and value: a
     * P131 (located in) or P159 (headquarters location) that points at a place in another country, often one of the
     * same or a similar name. The statement is dropped as soon as the item arrives, as if Wikidata did not hold it:
     * the item gets no city from it and walks to no nation from it (a club without another headquarters walks up from
     * its home venues, else it takes its P17). The fetch never puts another place in its stead. The report lists
     * every statement dropped, and every one Wikidata no longer holds: that one comes off the list in a reviewed
     * change.
     *
     * Q29347805 (Hill Dickinson Stadium, Everton's ground in Liverpool, England; P17 United Kingdom): P131 set to
     * Liverpool (Q24826) in revision 2461468799 and changed 18 s later by the same account to City of Liverpool
     * (Q1309863, a local government area in New South Wales, Australia) in revision 2461468884 (2026-02-07T11:24:14Z).
     * Before: nation Australia (Q408), city "City of Liverpool".
     *
     * Q955872 (Welling United F.C., English description "association football club in London, England"; P17 United
     * Kingdom): P159 Welling (Q648762, a municipality of Germany), imported by harvesttemplates in revision 740569905
     * (2018-09-05). Before: nation Germany (Q183), city "Welling".
     *
     * Q3384346 (Club Atlético Central Norte, "Argentine sports club"; P17 Argentina): P159 Salta (Q36307) since revision
     * 1044633233 (2019-11-04), changed by IP edits to Bolivia (Q750) in revision 1930106566 (2023-07-06) and to Potosí
     * (Q35045, a city in Bolivia) in revision 2162075331 (2024-05-23). Before: nation Bolivia (Q750), city "Potosí".
     *
     * Q288320 (Al-Khawr Stadium; P17 Qatar): P131 Al Khor (Q311717) since revision 122085148 (2014-04-22), changed by an
     * IP edit to Al Bayt (Q12225231, a village in Ad Dali' Governorate, Yemen) in revision 1776573535 (2022-11-21).
     * Before: nation Qatar (its P17: Yemen is no nation of the snapshot), city "Al Bayt".
     *
     * All four still the current value on 2026-11-29 (wbgetentities and action=query&prop=revisions, checked live).
     *
     * @var array<string, array<string, array<string, string>>>
     */
    public const array WRONG_STATEMENTS = [
        'Q29347805' => [self::LOCATED_IN => ['Q1309863' => 'City of Liverpool in New South Wales, set in revision 2461468884 of 2026-02-07 right after Liverpool (Q24826); the stadium is in Liverpool, England']],
        'Q955872' => [self::HEADQUARTERS => ['Q648762' => 'Welling in Germany, imported in revision 740569905 of 2018-09-05; the club is in London, England']],
        'Q3384346' => [self::HEADQUARTERS => ['Q35045' => 'Potosí in Bolivia, set in revision 2162075331 of 2024-05-23; Salta (Q36307) until 2023, P17 Argentina']],
        'Q288320' => [self::LOCATED_IN => ['Q12225231' => 'Al Bayt in Yemen, set in revision 1776573535 of 2022-11-21; Al Khor (Q311717) until then, P17 Qatar']],
    ];

    /** When two kinds reach the same item and the pack does not say which it is. */
    private const array KIND_PRIORITY = ['person', 'club', 'stadium', 'nation'];

    /** The properties the fetch reads; every other statement is dropped as soon as an entity arrives. */
    private const array READ = [
        TeamClassifier::INSTANCE_OF, self::COUNTRY, self::CITIZENSHIP, self::MEMBER_OF_SPORTS_TEAM, self::HOME_VENUE,
        self::LOCATED_IN, self::HEADQUARTERS, PositionResolver::SUBCLASS_OF, self::POSITION, self::DATE_OF_BIRTH,
        self::INCEPTION, self::CAPACITY, self::COUNTRY_FOR_SPORT, self::OPENING, self::FIFA_CODE, TeamClassifier::SPORT,
        self::MEMBER_OF, self::OWNED_BY,
    ];

    private const array READ_QUALIFIERS = [
        self::START_TIME, self::END_TIME, WikidataItems::POINT_IN_TIME, self::ACQUISITION, self::COUNTRY_FOR_SPORT,
    ];

    /** The parts of a snak's value the fetch reads: an item's id, a time with its precision, a quantity's amount. */
    private const array VALUE_KEYS = ['id' => true, 'time' => true, 'precision' => true, 'amount' => true];

    /**
     * QIDs per WikidataClient::entities() call: one wbgetentities request, so only 50 full entities are decoded at a
     * time (500 ran out of PHP's 512 MB on 2026-11-29).
     */
    private const int LOAD_BATCH = 50;

    /** @var array<string, array<string, mixed>|null> fetched entities by the QID asked for, null when not returned */
    private array $items = [];

    /** @var list<string> */
    private array $skipped = [];

    /** @var array<string, list<array<string, mixed>>> the national teams of each nation QID that players' P54 reach */
    private array $teamsOf = [];

    /** @var array<string, list<array<string, mixed>>> the national teams of each nation QID from the lookup */
    private array $lookupTeamsOf = [];

    /** @var array<string, true> the nations the national-team lookup asked for */
    private array $lookedUp = [];

    /** @var array<string, array<string, array<string, true>>> the WRONG_STATEMENTS dropped, by item, property and value */
    private array $dropped = [];

    /** @var array<string, true> the WRONG_STATEMENTS items fetched */
    private array $wrongFetched = [];

    public function __construct(private readonly WikidataClient $wikidata) {}

    /**
     * The people queries for a sitelink threshold, one per SHARD_OFFSETS range.
     *
     * @return list<string>
     */
    public static function queries(int $minSitelinks): array
    {
        $queries = [];
        foreach (self::SHARD_OFFSETS as $i => $offset) {
            $from = $minSitelinks + $offset;
            $next = self::SHARD_OFFSETS[$i + 1] ?? null;
            $filter = $next === null ? "?sitelinks >= {$from}" : "?sitelinks >= {$from} && ?sitelinks < ".($minSitelinks + $next);
            $queries[] = 'SELECT ?item WHERE { ?item wdt:'.PeopleDrafter::OCCUPATION.' wd:'.PeopleDrafter::FOOTBALLER
                ." ; wikibase:sitelinks ?sitelinks . FILTER({$filter}) }";
        }

        return $queries;
    }

    /**
     * The national-team lookup query for a batch of nations: the teams of a national team class whose P1532 (country
     * for sport) or P17 (country) is one of them.
     *
     * @param  list<string>  $nations
     */
    public static function nationalTeamQuery(array $nations): string
    {
        $values = implode(' ', array_map(fn (string $qid) => "wd:{$qid}", $nations));
        $classes = implode(' ', array_map(fn (string $qid) => "wd:{$qid}", array_keys(TeamClassifier::NATIONAL_CLASSES)));

        return "SELECT DISTINCT ?nation ?team WHERE { VALUES ?nation { {$values} } VALUES ?class { {$classes} } "
            .'{ ?team wdt:'.self::COUNTRY_FOR_SPORT.' ?nation } UNION { ?team wdt:'.self::COUNTRY.' ?nation } '
            .'?team wdt:'.TeamClassifier::INSTANCE_OF.' ?class . }';
    }

    /**
     * The QID and kind of every content pack entity, with its name.
     *
     * @return array<string, array{kind: string, name: string}>
     */
    public static function packEntities(string $dir): array
    {
        $path = mb_rtrim($dir, '/').'/entities.json';
        try {
            $entities = is_file($path) ? json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) : null;
        } catch (JsonException $e) {
            throw new RuntimeException("{$path}: not valid JSON ({$e->getMessage()})");
        }
        if (! is_array($entities) || ! array_is_list($entities)) {
            throw new RuntimeException("{$path}: missing or not one top-level array");
        }

        $pack = [];
        foreach ($entities as $entity) {
            $qid = is_array($entity) ? ($entity['qid'] ?? null) : null;
            $kind = is_array($entity) ? ($entity['kind'] ?? null) : null;
            if (is_string($qid) && preg_match('/^Q[1-9]\d*$/', $qid) === 1 && is_string($kind)
                && in_array($kind, self::KIND_PRIORITY, true)) {
                $pack[$qid] = ['kind' => $kind, 'name' => is_string($entity['name'] ?? null) ? $entity['name'] : $qid];
            }
        }

        return $pack;
    }

    /**
     * @return Result
     *
     * @throws RuntimeException when the pack's entities.json is unreadable, a pack QID is a redirect or the people
     *                          queries return no row
     */
    public function fetch(int $minSitelinks, string $packDir): array
    {
        $this->items = [];
        $this->skipped = [];
        $this->teamsOf = [];
        $this->lookupTeamsOf = [];
        $this->lookedUp = [];
        $this->dropped = [];
        $this->wrongFetched = [];
        $pack = self::packEntities($packDir);
        $this->refuseRedirects($pack);

        $found = [];
        foreach (self::queries($minSitelinks) as $query) {
            $found = [...$found, ...WikidataItems::qids($this->wikidata->sparql($query), 'item')];
        }
        if ($found === []) {
            throw new RuntimeException("The people queries returned no footballers with at least {$minSitelinks} sitelinks.");
        }

        // People.
        $personQids = $this->sorted([...$found, ...$this->packOf($pack, EntityKind::Person)]);
        $this->load($personQids);
        $people = $this->named($personQids, EntityKind::Person, $pack);

        // Teams of their spells.
        $teamQids = [];
        foreach ($people as $person) {
            foreach (WikidataItems::statements($person['entity'], self::MEMBER_OF_SPORTS_TEAM) as $statement) {
                if (($team = WikidataItems::item($statement)) !== null) {
                    $teamQids[] = $team;
                }
            }
        }
        // A multi-sports club on TeamClassifier::SECTIONS brings its football club.
        foreach ($teamQids as $team) {
            if (isset(TeamClassifier::SECTIONS[$team])) {
                $teamQids[] = TeamClassifier::SECTIONS[$team];
            }
        }
        $packClubs = $this->packOf($pack, EntityKind::Club);
        $this->load([...$teamQids, ...$packClubs]);
        [$clubs, $nationalTeams, $unknown] = $this->teams($this->sorted($teamQids), $packClubs, $pack);

        // Home venues of the clubs.
        $stadiumQids = $this->packOf($pack, EntityKind::Stadium);
        foreach ($clubs as $club) {
            foreach (WikidataItems::statements($club['entity'], self::HOME_VENUE) as $statement) {
                if (($stadium = WikidataItems::item($statement)) !== null) {
                    $stadiumQids[] = $stadium;
                }
            }
        }
        $this->load($stadiumQids);
        $stadiums = $this->named($this->sorted($stadiumQids), EntityKind::Stadium, $pack);

        // Places for the cities, the positions, the P31 classes of unknown teams.
        $places = [];
        foreach ($clubs as $club) {
            $places[] = $this->firstBestItem($club['entity'], self::HEADQUARTERS);
        }
        foreach ($stadiums as $stadium) {
            $places[] = $this->firstBestItem($stadium['entity'], self::LOCATED_IN);
        }
        $positionQids = [];
        foreach ($people as $person) {
            foreach (WikidataItems::best($person['entity'], self::POSITION) as $statement) {
                if (($position = WikidataItems::item($statement)) !== null) {
                    $positionQids[] = $position;
                }
            }
        }
        $classes = [];
        foreach ($unknown as $team) {
            foreach (TeamClassifier::classes($team) as $class) {
                $classes[$class] = ($classes[$class] ?? 0) + 1;
            }
        }
        $this->load([...array_filter($places), ...$positionQids, ...array_keys($classes)]);
        $resolver = new PositionResolver(function (array $qids): array {
            $this->load($qids);

            return array_filter(array_intersect_key($this->items, array_flip($qids)));
        });
        $groups = $resolver->resolve(array_values(array_unique($positionQids)));

        // The nations of the people and the national teams, fetched so that a redirected QID (merged items) stands
        // for its target: named() keeps a nation under its target's id.
        $personNations = array_map(fn (array $person) => $this->nationOfPerson($person['entity']), $people);
        $teamNations = array_map(TeamClassifier::nationOf(...), $nationalTeams);
        $this->load([...array_values($personNations), ...$teamNations]);

        // People, then the nations a club or stadium can be placed in: those of the people and the pack that have a
        // FIFA code (England, Scotland, Wales, Northern Ireland, the Faroe Islands...), never Catalonia or the
        // Basque Country.
        $personRows = [];
        $nationQids = $this->packOf($pack, EntityKind::Nation);
        foreach ($people as $qid => $person) {
            $nation = $this->canonical($personNations[$qid]);
            $position = null;
            foreach (WikidataItems::best($person['entity'], self::POSITION) as $statement) {
                $position = $groups[WikidataItems::item($statement) ?? ''] ?? null;
                if ($position !== null) {
                    break;
                }
            }
            $born = WikidataItems::best($person['entity'], self::DATE_OF_BIRTH);
            $personRows[$qid] = [
                'qid' => $qid,
                'name' => $person['name'],
                'born' => $this->date($qid, $born === [] ? null : WikidataItems::time($born[0])),
                'nation' => $nation,
                'position' => $position?->value,
                'spells' => $this->spells($qid, $person['entity'], $clubs),
            ];
            $nationQids[] = $nation;
        }
        foreach ($nationalTeams as $i => $team) {
            if (($nation = $this->canonical($teamNations[$i])) !== null) {
                $this->teamsOf[$nation][] = $team;
            }
        }
        // Nations no player's P54 reaches a national team of (Malta, Bahrain, Kuwait...), or whose national teams give
        // no code or no confederation, get theirs from the lookup.
        $this->lookUpNationalTeams($nationQids);
        $this->load($nationQids);
        $footballNations = [];
        foreach ($this->sorted($nationQids) as $qid) {
            if ($this->codes($this->items[$qid] ?? [], $qid) !== []) {
                $footballNations[$qid] = true;
            }
        }
        $starts = [];
        foreach ($stadiums as $qid => $stadium) {
            $starts["stadium {$qid}"] = $this->bestItems($stadium['entity'], self::LOCATED_IN);
        }
        foreach ($clubs as $qid => $club) {
            // A club without headquarters walks up from the places of its home venues.
            $places = $this->bestItems($club['entity'], self::HEADQUARTERS);
            if ($places === []) {
                foreach ($this->homes($club['entity'], $stadiums) as $home) {
                    $places = [...$places, ...$starts["stadium {$home['stadium']}"] ?? []];
                }
            }
            $starts["club {$qid}"] = array_values(array_unique($places));
        }
        $placed = $this->placeNations($starts, $footballNations);

        $clubRows = [];
        foreach ($clubs as $qid => $club) {
            $nation = $placed["club {$qid}"] ?? $this->firstBestItem($club['entity'], self::COUNTRY);
            $clubRows[$qid] = [
                'qid' => $qid,
                'name' => $club['name'],
                'nation' => $nation,
                'city' => $this->city($qid, $club['entity'], self::HEADQUARTERS),
                'founded_year' => $this->year("founded_year of {$qid}", $this->firstBestYear($club['entity'], self::INCEPTION)),
                'stadiums' => array_map(fn (array $home) => [
                    'stadium' => $home['stadium'],
                    'from_year' => $this->year("from_year of {$qid} at {$home['stadium']}", $home['from_year']),
                    'to_year' => $this->year("to_year of {$qid} at {$home['stadium']}", $home['to_year']),
                ], $this->homes($club['entity'], $stadiums)),
            ];
            $nationQids[] = $nation;
        }
        $stadiumRows = [];
        foreach ($stadiums as $qid => $stadium) {
            $nation = $placed["stadium {$qid}"] ?? $this->firstBestItem($stadium['entity'], self::COUNTRY);
            $stadiumRows[$qid] = [
                'qid' => $qid,
                'name' => $stadium['name'],
                'nation' => $nation,
                'city' => $this->city($qid, $stadium['entity'], self::LOCATED_IN),
                'capacity' => $this->inRange("capacity of {$qid}", WikidataItems::quantity($stadium['entity'], self::CAPACITY), 0, CatalogueSnapshot::CAPACITY_MAX),
                'opened_year' => $this->year("opened_year of {$qid}", $this->firstBestYear($stadium['entity'], self::OPENING)),
            ];
            $nationQids[] = $nation;
        }
        $nationQids = array_values(array_filter($nationQids, fn (?string $qid) => $qid !== null));
        $this->load($nationQids);
        $nations = $this->named($this->sorted($nationQids), EntityKind::Nation, $pack);
        $taken = fn (string $qid): bool => isset($personRows[$qid]) || isset($clubRows[$qid]) || isset($stadiumRows[$qid]);
        $tried = array_fill_keys($nationQids, true);
        $clubRows = $this->countryFallback($clubRows, $clubs, $nations, $tried, $taken, $pack);
        $stadiumRows = $this->countryFallback($stadiumRows, $stadiums, $nations, $tried, $taken, $pack);
        // The nations of clubs and stadiums and those countryFallback() added.
        $this->lookUpNationalTeams(array_keys($nations));
        [$nationRows, $codes, $confederations] = $this->nationRows($nations);

        $snapshot = $this->resolveKinds([
            'people' => $personRows,
            'clubs' => $clubRows,
            'stadiums' => $stadiumRows,
            'nations' => $nationRows,
        ], $pack);
        $this->reportWrongStatements();

        return [
            'snapshot' => array_map(array_values(...), $snapshot),
            'report' => [
                'counts' => array_map(count(...), $snapshot),
                'skipped' => $this->skipped,
                'classes' => $this->histogram($classes),
                'positions' => $this->unmappedPositions($people, $groups),
                'codes' => $codes,
                'confederations' => $confederations,
            ],
        ];
    }

    /**
     * An entity reduced to what the fetch reads: its id, English label and the READ statements with their rank,
     * main value and READ_QUALIFIERS, each snak cut down to its snaktype and the VALUE_KEYS of its value, so tens of
     * thousands of items fit in memory.
     *
     * @param  array<string, mixed>  $entity
     * @return array<string, mixed>
     */
    private static function trim(array $entity): array
    {
        $claims = [];
        foreach (self::READ as $property) {
            foreach ((array) ($entity['claims'][$property] ?? []) as $statement) {
                if (! is_array($statement)) {
                    continue;
                }
                $kept = ['mainsnak' => self::snak((array) ($statement['mainsnak'] ?? [])), 'rank' => $statement['rank'] ?? 'normal'];
                foreach (self::READ_QUALIFIERS as $qualifier) {
                    foreach ((array) ($statement['qualifiers'][$qualifier] ?? []) as $snak) {
                        $kept['qualifiers'][$qualifier][] = self::snak((array) $snak);
                    }
                }
                $claims[$property][] = $kept;
            }
        }

        return [
            'id' => $entity['id'] ?? null,
            'labels' => isset($entity['labels']['en']) ? ['en' => $entity['labels']['en']] : [],
            'claims' => $claims,
        ];
    }

    /**
     * @param  array<mixed>  $snak
     * @return array<string, mixed>
     */
    private static function snak(array $snak): array
    {
        $kept = ['snaktype' => $snak['snaktype'] ?? null];
        if (isset($snak['datavalue']) && is_array($snak['datavalue'])) {
            $value = $snak['datavalue']['value'] ?? null;
            $kept['datavalue'] = ['value' => is_array($value) ? array_intersect_key($value, self::VALUE_KEYS) : $value];
        }

        return $kept;
    }

    /**
     * The three-letter values of the best P3441 statements of an item.
     *
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    private static function fifaCodes(array $item): array
    {
        $codes = [];
        foreach (WikidataItems::best($item, self::FIFA_CODE) as $statement) {
            $code = $statement['mainsnak']['datavalue']['value'] ?? null;
            if (is_string($code) && preg_match('/^[A-Z]{3}$/', $code) === 1) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * @param  array<string, array{kind: string, name: string}>  $pack
     * @return list<string>
     */
    private function packOf(array $pack, EntityKind $kind): array
    {
        return array_keys(array_filter($pack, fn (array $entity) => $entity['kind'] === $kind->value));
    }

    /**
     * Fetches the entities not fetched yet.
     *
     * @param  array<int, string|null>  $qids
     */
    private function load(array $qids): void
    {
        $missing = [];
        foreach ($qids as $qid) {
            if ($qid !== null && ! array_key_exists($qid, $this->items)) {
                $missing[$qid] = true;
            }
        }
        if ($missing === []) {
            return;
        }
        foreach (array_chunk($this->sorted(array_keys($missing)), self::LOAD_BATCH) as $batch) {
            $entities = $this->wikidata->entities($batch);
            foreach ($batch as $qid) {
                $this->items[$qid] = isset($entities[$qid]) ? $this->withoutWrongStatements(self::trim($entities[$qid])) : null;
            }
        }
    }

    /**
     * The entity without its statements on WRONG_STATEMENTS, each dropped one noted for the report.
     *
     * @param  array<string, mixed>  $entity
     * @return array<string, mixed>
     */
    private function withoutWrongStatements(array $entity): array
    {
        $id = is_string($entity['id'] ?? null) ? $entity['id'] : '';
        if (! isset(self::WRONG_STATEMENTS[$id])) {
            return $entity;
        }
        $this->wrongFetched[$id] = true;
        foreach (self::WRONG_STATEMENTS[$id] as $property => $values) {
            $kept = [];
            foreach ((array) ($entity['claims'][$property] ?? []) as $statement) {
                $value = is_array($statement) ? WikidataItems::item($statement) : null;
                if ($value !== null && isset($values[$value])) {
                    $this->dropped[$id][$property][$value] = true;
                } else {
                    $kept[] = $statement;
                }
            }
            if ($kept === []) {
                unset($entity['claims'][$property]);
            } else {
                $entity['claims'][$property] = $kept;
            }
        }

        return $entity;
    }

    /** Reports every WRONG_STATEMENTS statement of a fetched item: dropped, or no longer on Wikidata. */
    private function reportWrongStatements(): void
    {
        foreach (self::WRONG_STATEMENTS as $qid => $properties) {
            if (! isset($this->wrongFetched[$qid])) {
                continue;
            }
            foreach ($properties as $property => $values) {
                foreach ($values as $value => $reason) {
                    $this->skipped[] = isset($this->dropped[$qid][$property][$value])
                        ? "statement {$property} {$value} of {$qid}: on CatalogueFetcher::WRONG_STATEMENTS ({$reason}), left out"
                        : "statement {$property} {$value} of {$qid}: on CatalogueFetcher::WRONG_STATEMENTS but no longer on Wikidata, take it off the list";
                }
            }
        }
    }

    /**
     * Refuses a pack whose QIDs Wikidata redirects to another item (merged items). The pack owns its QIDs and their
     * names and aliases, so the fetch never swaps one for its target, and keeping both would put the target in the
     * snapshot as a second entity next to the pack's. The pack is fixed in a reviewed change, then fetched again.
     *
     * @param  array<string, array{kind: string, name: string}>  $pack
     *
     * @throws RuntimeException naming every redirected pack QID and its target
     */
    private function refuseRedirects(array $pack): void
    {
        $this->load(array_keys($pack));
        $redirects = [];
        foreach ($pack as $qid => $entity) {
            $id = $this->items[$qid]['id'] ?? null;
            if (is_string($id) && $id !== $qid) {
                $redirects[] = "entities.json: \"{$qid}\" ({$entity['name']}) redirects to \"{$id}\" on Wikidata (merged items)";
            }
        }
        if ($redirects !== []) {
            throw new RuntimeException(implode('; ', $redirects).'. Change the pack to the target QID in a reviewed pull request, then fetch again.');
        }
    }

    /**
     * Unique QIDs sorted by their number.
     *
     * @param  array<int, string|null>  $qids
     * @return list<string>
     */
    private function sorted(array $qids): array
    {
        $qids = array_values(array_unique(array_filter($qids, fn (?string $qid) => $qid !== null)));
        usort($qids, fn (string $a, string $b) => SnapshotWriter::number($a) <=> SnapshotWriter::number($b));

        return $qids;
    }

    /**
     * The entity and English label of each item kept, keyed by its own id (a redirect is followed; no pack QID is
     * one, refuseRedirects() made sure). An item without an English label, with one over MAX_NAME characters or
     * over CatalogueSnapshot::NAME_NORM_MAX after TextNormalizer::norm() (the length of entity_aliases.alias_norm:
     * "ß" becomes "ss", "æ" "ae"), with no letter or digit left after norm() (an empty alias_norm), or on
     * QUARANTINED is skipped, unless it is a pack entity of this kind: it then keeps the pack's name.
     *
     * @param  list<string>  $qids
     * @param  array<string, array{kind: string, name: string}>  $pack
     * @return array<string, array{entity: array<string, mixed>, name: string}>
     */
    private function named(array $qids, EntityKind $kind, array $pack): array
    {
        $kept = [];
        foreach ($qids as $qid) {
            $entity = $this->items[$qid] ?? null;
            $packed = ($pack[$qid]['kind'] ?? null) === $kind->value;
            $label = $entity === null ? null : WikidataItems::label($entity);
            $quarantine = self::QUARANTINED[$qid] ?? self::QUARANTINED[$this->canonical($qid) ?? $qid] ?? null;
            if ($quarantine !== null) {
                $label = null;
                $why = "quarantined ({$quarantine})";
            } elseif ($label !== null && mb_strlen($label) > self::MAX_NAME) {
                $label = null;
                $why = 'English label longer than '.self::MAX_NAME.' characters';
            } elseif ($label !== null && mb_strlen(TextNormalizer::norm($label)) > CatalogueSnapshot::NAME_NORM_MAX) {
                $label = null;
                $why = 'English label longer than '.CatalogueSnapshot::NAME_NORM_MAX.' characters after TextNormalizer::norm()';
            } elseif ($label !== null && TextNormalizer::norm($label) === '') {
                $label = null;
                $why = 'English label with no letter or digit left after TextNormalizer::norm()';
            } else {
                $why = $entity === null ? 'not returned by wbgetentities' : 'no English label';
            }
            if ($label === null && ! $packed) {
                $this->skipped[] = "{$kind->value} {$qid}: {$why}";

                continue;
            }
            $id = $packed ? $qid : (is_string($entity['id'] ?? null) ? $entity['id'] : $qid);
            $kept[$id] ??= ['entity' => $entity ?? [], 'name' => $label ?? $pack[$qid]['name']];
        }

        return $kept;
    }

    /**
     * Splits the teams into the clubs kept (with the pack clubs), the national teams and the unknown ones.
     *
     * @param  list<string>  $teams
     * @param  list<string>  $packClubs
     * @param  array<string, array{kind: string, name: string}>  $pack
     * @return array{0: array<string, array{entity: array<string, mixed>, name: string}>, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>}
     */
    private function teams(array $teams, array $packClubs, array $pack): array
    {
        $clubQids = $packClubs;
        $national = [];
        $unknown = [];
        foreach ($teams as $qid) {
            $entity = $this->items[$qid] ?? null;
            if ($entity === null || in_array($qid, $packClubs, true)) {
                $clubQids[] = $qid;

                continue;
            }
            $label = WikidataItems::label($entity) ?? 'no English label';
            if (isset(TeamClassifier::SECTIONS[$qid])) {
                $this->skipped[] = "team {$qid} ({$label}): its spells go to its football club ".TeamClassifier::SECTIONS[$qid];

                continue;
            }
            switch (TeamClassifier::classify($qid, $entity)) {
                case TeamClassifier::CLUB:
                    $clubQids[] = $qid;
                    break;
                case TeamClassifier::NATIONAL:
                    $national[] = $entity;
                    break;
                case TeamClassifier::EXCLUDED:
                    $this->skipped[] = "team {$qid} ({$label}): excluded (youth, reserve, academy or other non-senior team)";
                    break;
                default:
                    $classes = implode(', ', TeamClassifier::classes($entity)) ?: 'none';
                    $this->skipped[] = "team {$qid} ({$label}): P31 class not recognised ({$classes})";
                    $unknown[] = $entity;
            }
        }

        return [$this->named($this->sorted($clubQids), EntityKind::Club, $pack), $national, $unknown];
    }

    /**
     * nation of a person: P1532 (country for sport) when it has any (of several best, the only one without an end
     * time, else none), else P27 (citizenship) when it has exactly one best value, else none. The QID as the
     * statement holds it: the caller follows a redirect with canonical() once the item is fetched.
     *
     * @param  array<string, mixed>  $person
     */
    private function nationOfPerson(array $person): ?string
    {
        $sport = WikidataItems::best($person, self::COUNTRY_FOR_SPORT);
        if ($sport !== []) {
            if (count($sport) > 1) {
                $sport = array_values(array_filter($sport, fn (array $s) => ($s['qualifiers'][self::END_TIME] ?? []) === []));
            }
            $nations = array_values(array_unique(array_filter(array_map(WikidataItems::item(...), $sport))));

            return count($nations) === 1 ? $nations[0] : null;
        }

        $citizenship = array_values(array_unique(array_filter(array_map(
            WikidataItems::item(...),
            WikidataItems::best($person, self::CITIZENSHIP),
        ))));

        return count($citizenship) === 1 ? $citizenship[0] : null;
    }

    /**
     * One spell per non-deprecated P54 statement whose team is a kept club; a multi-sports club on
     * TeamClassifier::SECTIONS stands for its football club, and a spell that is then the same as another is kept once.
     *
     * @param  array<string, mixed>  $person
     * @param  array<string, array{entity: array<string, mixed>, name: string}>  $clubs
     * @return list<array{club: string, start: string|null, end: string|null, loan: bool}>
     */
    private function spells(string $qid, array $person, array $clubs): array
    {
        $spells = [];
        foreach (WikidataItems::statements($person, self::MEMBER_OF_SPORTS_TEAM) as $statement) {
            $club = $this->canonical(WikidataItems::item($statement));
            $club = TeamClassifier::SECTIONS[$club ?? ''] ?? $club;
            if ($club === null || ! isset($clubs[$club])) {
                continue;
            }
            $loan = false;
            foreach ((array) ($statement['qualifiers'][self::ACQUISITION] ?? []) as $snak) {
                $loan = $loan || (is_array($snak) && WikidataItems::item($snak) === self::LOAN);
            }
            $spell = [
                'club' => $club,
                'start' => $this->date($qid, WikidataItems::qualifierTime($statement, self::START_TIME)),
                'end' => $this->date($qid, WikidataItems::qualifierTime($statement, self::END_TIME)),
                'loan' => $loan,
            ];
            if (! in_array($spell, $spells, true)) {
                $spells[] = $spell;
            }
        }

        return $spells;
    }

    /**
     * One entry per non-deprecated P115 statement whose venue is a kept stadium.
     *
     * @param  array<string, mixed>  $club
     * @param  array<string, array{entity: array<string, mixed>, name: string}>  $stadiums
     * @return list<array{stadium: string, from_year: int|null, to_year: int|null}>
     */
    private function homes(array $club, array $stadiums): array
    {
        $homes = [];
        foreach (WikidataItems::statements($club, self::HOME_VENUE) as $statement) {
            $stadium = $this->canonical(WikidataItems::item($statement));
            if ($stadium === null || ! isset($stadiums[$stadium])) {
                continue;
            }
            $homes[] = [
                'stadium' => $stadium,
                'from_year' => WikidataItems::year(WikidataItems::qualifierTime($statement, self::START_TIME)['date'] ?? null),
                'to_year' => WikidataItems::year(WikidataItems::qualifierTime($statement, self::END_TIME)['date'] ?? null),
            ];
        }

        return $homes;
    }

    /**
     * The date of a time as WikidataItems::time() cuts it, as CatalogueSnapshot accepts it (DATE, a real month and
     * day), each cut reported: a negative or five-digit year is left out, a month outside 01 to 12 is cut to the
     * year, a day that is not in the calendar (Wikidata holds "2014-02-29" and "2016-06-31") to its month.
     *
     * @param  array{date: string, precision: int}|null  $time
     */
    private function date(string $qid, ?array $time): ?string
    {
        $date = $time['date'] ?? null;
        if ($date === null) {
            return null;
        }
        if (preg_match(CatalogueSnapshot::DATE, $date, $m) !== 1) {
            $this->skipped[] = "date of {$qid}: {$date} is not a YYYY-MM-DD, YYYY-MM or YYYY date, left out";

            return null;
        }
        if (isset($m[2]) && ((int) $m[2] < 1 || (int) $m[2] > 12)) {
            $this->skipped[] = "month of {$qid}: {$date} has month {$m[2]}, not 01 to 12, {$m[1]} kept";

            return $m[1];
        }
        if (isset($m[3]) && ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $this->skipped[] = "day of {$qid}: {$date} is not a calendar date, {$m[1]}-{$m[2]} kept";

            return "{$m[1]}-{$m[2]}";
        }

        return $date;
    }

    /** A year in the range of CatalogueSnapshot's year columns, else null and reported under $what. */
    private function year(string $what, ?int $year): ?int
    {
        return $this->inRange($what, $year, CatalogueSnapshot::YEAR_MIN, CatalogueSnapshot::YEAR_MAX);
    }

    /** $value when it is from $min to $max, else null and reported under $what. */
    private function inRange(string $what, ?int $value, int $min, int $max): ?int
    {
        if ($value !== null && ($value < $min || $value > $max)) {
            $this->skipped[] = "{$what}: {$value} is not from {$min} to {$max}, left out";

            return null;
        }

        return $value;
    }

    /** The id a fetched QID stands for: the target of a redirect, else the QID itself. */
    private function canonical(?string $qid): ?string
    {
        if ($qid === null) {
            return null;
        }
        $id = $this->items[$qid]['id'] ?? null;

        return is_string($id) ? $id : $qid;
    }

    /** @param  array<string, mixed>  $entity */
    private function firstBestItem(array $entity, string $property): ?string
    {
        foreach (WikidataItems::best($entity, $property) as $statement) {
            if (($qid = WikidataItems::item($statement)) !== null) {
                return $this->canonical($qid);
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $entity */
    private function firstBestYear(array $entity, string $property): ?int
    {
        foreach (WikidataItems::best($entity, $property) as $statement) {
            if (($time = WikidataItems::time($statement)) !== null) {
                return WikidataItems::year($time['date']);
            }
        }

        return null;
    }

    /**
     * The English label of the place the first best $property statement points to; null over MAX_CITY characters.
     *
     * @param  array<string, mixed>  $entity
     */
    private function city(string $qid, array $entity, string $property): ?string
    {
        $place = null;
        foreach (WikidataItems::best($entity, $property) as $statement) {
            if (($place = WikidataItems::item($statement)) !== null) {
                break;
            }
        }
        $label = $place === null || ($this->items[$place] ?? null) === null || isset(self::QUARANTINED[$place])
            ? null : WikidataItems::label($this->items[$place]);
        if ($label !== null && mb_strlen($label) > self::MAX_CITY) {
            $this->skipped[] = "city of {$qid}: {$place} has an English label longer than ".self::MAX_CITY.' characters';

            return null;
        }

        return $label;
    }

    /**
     * The FIFA codes of a nation, sorted, from the first of these that gives one: its own P3441, the P3441 of its
     * national teams that players' P54 reach, the P3441 of its national teams from the lookup. A code on
     * NON_FIFA_CODES never counts, so a nation whose own code is one falls back to its teams' codes.
     *
     * @param  array<string, mixed>  $nation
     * @param  list<string>  $excluded  the NON_FIFA_CODES left out on the way, set for the report
     * @return list<string>
     */
    private function codes(array $nation, string $qid, array &$excluded = []): array
    {
        $excluded = [];
        foreach ([[$nation], $this->teamsOf[$qid] ?? [], $this->lookupTeamsOf[$qid] ?? []] as $items) {
            $found = [];
            $codes = $this->teamCodes($items, $found);
            $excluded = array_values(array_unique([...$excluded, ...$found]));
            if ($codes !== []) {
                return $codes;
            }
        }

        return [];
    }

    /**
     * The P3441 values of the items that are not on NON_FIFA_CODES, unique and sorted.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<string>  $excluded  the NON_FIFA_CODES among them, set
     * @return list<string>
     */
    private function teamCodes(array $items, array &$excluded = []): array
    {
        $codes = [];
        foreach ($items as $item) {
            $codes = [...$codes, ...self::fifaCodes($item)];
        }
        $codes = array_values(array_unique($codes));
        $excluded = array_values(array_intersect($codes, array_keys(self::NON_FIFA_CODES)));
        $codes = array_values(array_diff($codes, $excluded));
        sort($codes);

        return $codes;
    }

    /**
     * Finds the national teams of the nations whose national teams from players' P54 give no FIFA code (none on
     * NON_FIFA_CODES) or no confederation, none at all included, and that were not looked up before: one SPARQL
     * query per LOOKUP_BATCH nations for the teams of a national team class whose P1532 or P17 is the nation, then
     * each team fetched; a team counts for a nation only when TeamClassifier::classify() makes it a national team and
     * TeamClassifier::nationOf() gives that nation (Zanzibar's team, whose P17 is Tanzania and P1532 Zanzibar, is not
     * Tanzania's). The lookup's teams only fill in what the P54 teams lack (codes(), nationConfederations()).
     *
     * @param  array<int, string|null>  $nations
     */
    private function lookUpNationalTeams(array $nations): void
    {
        $nations = array_values(array_filter($this->sorted($nations), fn (string $qid) => ! isset($this->lookedUp[$qid])));
        $owners = [];
        foreach ($nations as $qid) {
            foreach ($this->teamsOf[$qid] ?? [] as $team) {
                $owners = [...$owners, ...$this->bestItems($team, self::OWNED_BY)];
            }
        }
        $this->load($owners);
        $wanted = array_values(array_filter(
            $nations,
            fn (string $qid) => $this->teamCodes($this->teamsOf[$qid] ?? []) === []
                || $this->confederations($this->teamsOf[$qid] ?? []) === [],
        ));
        foreach (array_chunk($wanted, self::LOOKUP_BATCH) as $batch) {
            $asked = array_fill_keys($batch, true);
            $this->lookedUp += $asked;
            $teamQids = WikidataItems::qids($this->wikidata->sparql(self::nationalTeamQuery($batch)), 'team');
            $this->load($teamQids);
            $teams = [];
            foreach ($teamQids as $qid) {
                $team = $this->items[$qid] ?? null;
                if ($team !== null && TeamClassifier::classify($qid, $team) === TeamClassifier::NATIONAL) {
                    $teams[] = $team;
                }
            }
            $this->load(array_map(TeamClassifier::nationOf(...), $teams));
            foreach ($teams as $team) {
                $nation = $this->canonical(TeamClassifier::nationOf($team));
                if ($nation !== null && isset($asked[$nation])) {
                    $this->lookupTeamsOf[$nation][] = $team;
                }
            }
        }
    }

    /**
     * The confederations of a nation: those of its national teams that players' P54 reach, else those of its national
     * teams from the lookup.
     *
     * @return list<Confederation>
     */
    private function nationConfederations(string $nation): array
    {
        $found = $this->confederations($this->teamsOf[$nation] ?? []);

        return $found !== [] ? $found : $this->confederations($this->lookupTeamsOf[$nation] ?? []);
    }

    /**
     * The confederations of national teams: the CONFEDERATIONS that the non-deprecated P463 (member of) statements
     * without a P582 (end time) of each team or of its best P127 (owned by) owners point at, whatever their rank (a
     * preferred FIFA membership does not hide a normal-rank confederation one; Football Australia's OFC membership
     * ended in 2006).
     *
     * @param  list<array<string, mixed>>  $teams
     * @return list<Confederation>
     */
    private function confederations(array $teams): array
    {
        $found = [];
        foreach ($teams as $team) {
            foreach ([$team, ...array_map(fn (string $owner) => $this->items[$owner] ?? [], $this->bestItems($team, self::OWNED_BY))] as $member) {
                foreach (WikidataItems::statements($member, self::MEMBER_OF) as $statement) {
                    $confederation = self::CONFEDERATIONS[WikidataItems::item($statement) ?? ''] ?? null;
                    if ($confederation !== null && ($statement['qualifiers'][self::END_TIME] ?? []) === []) {
                        $found[$confederation->value] = $confederation;
                    }
                }
            }
        }
        ksort($found);

        return array_values($found);
    }

    /**
     * The nation of each club or stadium found by walking P131 (located in) up from its places (a club's
     * headquarters, else the places of its home venues; a stadium's P131), breadth first over
     * the best statements, at most PLACE_DEPTH levels: the one nation of $nations reached at the smallest depth.
     * A club or stadium that reaches none, or two at the same depth, is left out (the caller then takes its P17):
     * a club in the United Kingdom gets England, Scotland, Wales or Northern Ireland, where its P17 is the United
     * Kingdom and its P1532 the country of the league it plays in (England for Cardiff City). One fetch per level
     * for all of them together.
     *
     * @param  array<string, list<string>>  $starts  the places of each club or stadium, by a key of the caller's
     * @param  array<string, true>  $nations
     * @return array<string, string> the nation by the caller's key
     */
    private function placeNations(array $starts, array $nations): array
    {
        $found = [];
        /** @var array<string, array<string, true>> $frontier */
        $frontier = [];
        /** @var array<string, array<string, true>> $seen */
        $seen = [];
        foreach ($starts as $key => $places) {
            if ($places !== []) {
                $frontier[$key] = $seen[$key] = array_fill_keys($places, true);
            }
        }

        for ($depth = 0; $frontier !== []; $depth++) {
            foreach ($frontier as $key => $places) {
                $reached = array_keys(array_intersect_key($places, $nations));
                if ($reached !== []) {
                    if (count($reached) === 1) {
                        $found[$key] = $reached[0];
                    } else {
                        $this->skipped[] = "nation of {$key}: its places reach ".implode(', ', $reached).' at the same level, P17 taken';
                    }
                    unset($frontier[$key]);
                }
            }
            if ($depth === self::PLACE_DEPTH || $frontier === []) {
                break;
            }

            $this->load(array_keys(array_merge(...array_values($frontier))));
            foreach ($frontier as $key => $places) {
                $next = [];
                foreach (array_keys($places) as $place) {
                    foreach ($this->bestItems($this->items[$place] ?? [], self::LOCATED_IN) as $parent) {
                        if (! isset($seen[$key][$parent])) {
                            $seen[$key][$parent] = $next[$parent] = true;
                        }
                    }
                }
                if ($next === []) {
                    unset($frontier[$key]);
                } else {
                    $frontier[$key] = $next;
                }
            }
        }

        return $found;
    }

    /**
     * A club or stadium whose nation is not kept in the nations (no English label, over MAX_NAME characters,
     * quarantined, or the QID kept as a person, club or stadium) takes its first best P17 that is kept, reported;
     * without one its nation stays for resolveKinds() to leave out. A P17 not tried as a nation yet is named here, in
     * the order of the statements, and added to $nations only when it is kept, so no nation enters unreferenced.
     *
     * @param  array<string, array<string, mixed>>  $rows  club or stadium rows by QID, with their nation
     * @param  array<string, array{entity: array<string, mixed>, name: string}>  $items  the same clubs or stadiums
     * @param  array<string, array{entity: array<string, mixed>, name: string}>  $nations  the nations named so far
     * @param  array<string, true>  $tried  the QIDs named as nations so far
     * @param  callable(string): bool  $taken  whether a QID is a person, club or stadium row
     * @param  array<string, array{kind: string, name: string}>  $pack
     * @return array<string, array<string, mixed>>
     */
    private function countryFallback(array $rows, array $items, array &$nations, array &$tried, callable $taken, array $pack): array
    {
        // By reference: the P17 nations named below count as kept at once.
        $kept = function (string $qid) use (&$nations, $taken, $pack): bool {
            return isset($nations[$qid])
                && (isset($pack[$qid]) ? $pack[$qid]['kind'] === EntityKind::Nation->value : ! $taken($qid));
        };

        $lost = [];
        $raw = [];
        foreach ($rows as $qid => $row) {
            if (is_string($row['nation']) && ! $kept($row['nation'])) {
                $lost[] = $qid;
                foreach (WikidataItems::best($items[$qid]['entity'], self::COUNTRY) as $statement) {
                    $raw[] = WikidataItems::item($statement);
                }
            }
        }
        $this->load($raw);

        foreach ($lost as $qid) {
            $nation = $rows[$qid]['nation'];
            foreach ($this->bestItems($items[$qid]['entity'], self::COUNTRY) as $country) {
                if (! isset($tried[$country])) {
                    $tried[$country] = true;
                    $nations += $this->named([$country], EntityKind::Nation, $pack);
                }
                if ($country !== $nation && $kept($country)) {
                    $this->skipped[] = "nation {$nation} of {$qid}: not in the nations, P17 {$country} taken";
                    $rows[$qid]['nation'] = $country;
                    break;
                }
            }
        }

        return $rows;
    }

    /**
     * The items of the best $property statements, redirects followed.
     *
     * @param  array<string, mixed>  $entity
     * @return list<string>
     */
    private function bestItems(array $entity, string $property): array
    {
        $items = [];
        foreach (WikidataItems::best($entity, $property) as $statement) {
            if (($qid = $this->canonical(WikidataItems::item($statement))) !== null) {
                $items[] = $qid;
            }
        }

        return array_values(array_unique($items));
    }

    /**
     * The nation rows with their FIFA codes and confederations. fifa_code: the one code of codes() (the nation's own
     * P3441, else its P54 national teams', else its lookup teams'; never one on NON_FIFA_CODES); a code two nations
     * claim is dropped from both. confederation: the one confederation of nationConfederations(), else null, reported.
     *
     * @param  array<string, array{entity: array<string, mixed>, name: string}>  $nations
     * @return array{0: array<string, array{qid: string, name: string, fifa_code: string|null, confederation: string|null}>, 1: list<string>, 2: list<string>}
     */
    private function nationRows(array $nations): array
    {
        $owners = [];
        foreach (array_keys($nations) as $qid) {
            foreach ([...$this->teamsOf[$qid] ?? [], ...$this->lookupTeamsOf[$qid] ?? []] as $team) {
                $owners = [...$owners, ...$this->bestItems($team, self::OWNED_BY)];
            }
        }
        $this->load($owners);

        $rows = [];
        $report = [];
        $unconfederated = [];
        foreach ($nations as $qid => $nation) {
            $excluded = [];
            $codes = $this->codes($nation['entity'], $qid, $excluded);
            foreach ($excluded as $code) {
                $report[] = "{$code} of {$qid} ({$nation['name']}): not a FIFA code (".self::NON_FIFA_CODES[$code].'), left out';
            }
            if (count($codes) > 1) {
                $report[] = "{$qid} ({$nation['name']}): several codes ".implode(', ', $codes).', none kept';
            }
            $confederations = $this->nationConfederations($qid);
            if (count($confederations) !== 1) {
                $unconfederated[] = $confederations === []
                    ? "{$qid} ({$nation['name']}): no national team with a current confederation membership"
                    : "{$qid} ({$nation['name']}): several confederations ".implode(', ', array_map(fn (Confederation $c) => $c->value, $confederations)).', none kept';
            }
            $rows[$qid] = [
                'qid' => $qid,
                'name' => $nation['name'],
                'fifa_code' => count($codes) === 1 ? $codes[0] : null,
                'confederation' => count($confederations) === 1 ? $confederations[0]->value : null,
            ];
        }

        $holders = [];
        foreach ($rows as $qid => $row) {
            if ($row['fifa_code'] !== null) {
                $holders[$row['fifa_code']][] = $qid;
            }
        }
        foreach ($holders as $code => $qids) {
            if (count($qids) > 1) {
                $report[] = "{$code}: claimed by ".implode(', ', $qids).', dropped from all of them';
                foreach ($qids as $qid) {
                    $rows[$qid]['fifa_code'] = null;
                }
            }
        }

        return [$rows, $report, $unconfederated];
    }

    /**
     * Keeps every QID in one file only: its pack kind, else person, club, stadium, nation. References to an item
     * dropped from a file are removed and reported.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $files
     * @param  array<string, array{kind: string, name: string}>  $pack
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function resolveKinds(array $files, array $pack): array
    {
        $kinds = ['person' => 'people', 'club' => 'clubs', 'stadium' => 'stadiums', 'nation' => 'nations'];
        $owner = [];
        foreach ($pack as $qid => $entity) {
            $owner[$qid] = $kinds[$entity['kind']];
        }
        foreach (self::KIND_PRIORITY as $kind) {
            foreach (array_keys($files[$kinds[$kind]]) as $qid) {
                $owner[$qid] ??= $kinds[$kind];
            }
        }
        foreach ($files as $file => $rows) {
            foreach (array_keys($rows) as $qid) {
                if ($owner[$qid] !== $file) {
                    $this->skipped[] = "{$file} {$qid}: also reached as {$owner[$qid]}, kept there";
                    unset($files[$file][$qid]);
                }
            }
        }

        $has = fn (string $file, ?string $qid): bool => $qid !== null && isset($files[$file][$qid]);
        foreach (['people', 'clubs', 'stadiums'] as $file) {
            foreach ($files[$file] as $qid => $row) {
                if ($row['nation'] !== null && ! $has('nations', $row['nation'])) {
                    $this->skipped[] = "nation {$row['nation']} of {$qid}: not in the nations, left out";
                    $files[$file][$qid]['nation'] = null;
                }
            }
        }
        foreach ($files['people'] as $qid => $row) {
            $files['people'][$qid]['spells'] = array_values(array_filter($row['spells'], fn (array $s) => $has('clubs', $s['club'])));
        }
        foreach ($files['clubs'] as $qid => $row) {
            $files['clubs'][$qid]['stadiums'] = array_values(array_filter($row['stadiums'], fn (array $h) => $has('stadiums', $h['stadium'])));
        }

        return $files;
    }

    /**
     * @param  array<string, int>  $classes  count of unknown teams per P31 class
     * @return list<array{qid: string, label: string|null, count: int}>
     */
    private function histogram(array $classes): array
    {
        $rows = [];
        foreach ($classes as $qid => $count) {
            $entity = $this->items[$qid] ?? null;
            $rows[] = ['qid' => $qid, 'label' => $entity === null ? null : WikidataItems::label($entity), 'count' => $count];
        }
        usort($rows, fn (array $a, array $b) => $b['count'] <=> $a['count'] ?: SnapshotWriter::number($a['qid']) <=> SnapshotWriter::number($b['qid']));

        return $rows;
    }

    /**
     * The best P413 values that map to no group, with how many people have them.
     *
     * @param  array<string, array{entity: array<string, mixed>, name: string}>  $people
     * @param  array<string, Position|null>  $groups
     * @return list<array{qid: string, label: string|null, count: int}>
     */
    private function unmappedPositions(array $people, array $groups): array
    {
        $counts = [];
        foreach ($people as $person) {
            $values = [];
            foreach (WikidataItems::best($person['entity'], self::POSITION) as $statement) {
                if (($qid = WikidataItems::item($statement)) !== null && ($groups[$qid] ?? null) === null) {
                    $values[$qid] = true;
                }
            }
            foreach (array_keys($values) as $qid) {
                $counts[$qid] = ($counts[$qid] ?? 0) + 1;
            }
        }

        return $this->histogram($counts);
    }
}
