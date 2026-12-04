<?php

namespace App\Catalogue\Fetch;

use App\Catalogue\CatalogueSnapshot;
use App\Content\Drafting\PeopleDrafter;
use App\Content\Drafting\WikidataItems;
use App\Content\Wikidata\WikidataClient;
use App\Enums\CompetitionType;
use App\Enums\Confederation;
use App\Enums\EntityKind;
use App\Enums\Position;
use App\Enums\TeamGender;
use App\Support\TextNormalizer;
use Illuminate\Support\Carbon;
use JsonException;
use RuntimeException;

/**
 * Builds the Wikidata part of the catalogue snapshot (database/catalogue): footballers (P106 Q937857) with at least N
 * sitelinks plus the people of the content pack plus every person with a P54 at a club of a kept league edition (and
 * the candidates of the national teams of kept World Cup and Euro editions, kept only when a committed openfootball or
 * martj42 file references them), the clubs and senior national teams of their spells, the clubs' home venues, the
 * nations all of them name, the competitions of Competitions with their editions, and the team names.
 *
 * The QID lists come from SPARQL (one query per sitelink range, so each finishes well inside the query service's 60 s
 * limit; one per competition for its editions, one per team for its members), everything else from wbgetentities
 * through WikidataClient::entities(). A nation whose players' P54 national teams give no FIFA code or no confederation
 * (none at all included) gets its teams from one more SPARQL query per LOOKUP_BATCH nations (nationalTeamQuery()); the
 * national teams give the FIFA codes and, through their associations' P463, the confederations. Only the properties
 * named below are read: no transfer fees, no market values. The sitelink count (wikibase:sitelinks) of every item of the
 * entity files, of the candidates and of the pack comes from one SPARQL query per LOOKUP_BATCH items (sitelinksQuery(),
 * SitelinkCounts), asked once for both outputs: the `sitelinks` key, the last of every entity line (an item the answers
 * lack gets 0 and is reported), and sitelinks.jsonl, the popularity signal of the Quickfire difficulty (an item the
 * answers lack gets no row).
 *
 * What a fetch writes and keeps:
 * - A P54 statement is a spell when its team is a kept club or a senior national team (TeamClassifier::genderOf():
 *   P31 a national team class and P2094 "men's association football" or "women's association football"); a P54 at
 *   another national team (Italy under-21, Q922698) gives no spell and is counted in the report. A spell carries the
 *   statement id as ref, P1350 (appearances) and P1351 (goals) as league_apps and league_goals, and `retrieved`.
 *   On a club spell they are league-only totals; on a national team spell, caps and international goals.
 * - An edition item (P3450 of a competition) is kept when its P31 is in the competition's edition classes, it has a
 *   P1923 or a P1346 and it has a P580/P582 or a P585 (editions()); the others are listed in the report with their QID
 *   and the rule they fail. An edition's teams are its P1923 teams that are kept clubs or senior national teams (the
 *   2022 World Cup's from its group items, Competitions::GROUP_EDITIONS; a World Cup before 2022 lists "<Country> at the
 *   FIFA World Cup" items, read as the national team their P31 class is a subclass of, editionTeams()); its winner is
 *   its only P1346 team that is kept. team-name-links.json of the catalogue directory dates a team's other names.
 * - Raw data of the run: every answer of Wikidata is saved by WikidataClient under the FetchRun's directory as it
 *   arrives (RawAnswers), so a run that fails keeps what it fetched and a run started again on that directory
 *   (--resume) asks Wikidata only for what is missing. The items read and the national-team player candidates are
 *   returned under `raw`; the command writes them next to the answers under storage/app/catalogue-runs, never into
 *   the catalogue directory.
 * - Memory: the items are kept compressed (ItemStore) and a person's entity is read from there when needed, never held
 *   in the lists of people: 2026-12-02 the first real fetch ran out of 3 GB after 70 minutes holding every trimmed
 *   item as a PHP array (about 25 KB each).
 *
 * @phpstan-type Report array{counts: array<string, int>, skipped: list<string>, classes: list<array{qid: string, label: string|null, count: int}>, positions: list<array{qid: string, label: string|null, count: int}>, codes: list<string>, confederations: list<string>, editions: list<array{qid: string, label: string|null, reason: string}>, non_senior: list<array{qid: string, label: string|null, spells: int}>, candidates: int, sitelinks_missing: int}
 * @phpstan-type SitelinkRow array{qid: string, sitelinks: int}
 * @phpstan-type Raw array{queries: list<string>, items: ItemStore, candidates: list<array<string, mixed>>}
 * @phpstan-type Result array{snapshot: array<string, list<array<string, mixed>>>, report: Report, raw: Raw}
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

    /** dissolved, abolished or demolished date (P576): the end of a state such as West Germany. */
    public const string DISSOLVED = 'P576';

    /** official name (P1448), a monolingual text, dated with P580/P582 on a team that was renamed. */
    public const string OFFICIAL_NAME = 'P1448';

    /** winner (P1346) and participating team (P1923) of an edition. */
    public const string WINNER = 'P1346';

    public const string PARTICIPANT = 'P1923';

    /** sports season of league or competition (P3450): an edition's competition. */
    public const string SEASON_OF = 'P3450';

    /** has part(s) (P527): the group items of an edition. */
    public const string HAS_PART = 'P527';

    /** number of matches played (P1350) and number of goals scored (P1351): the qualifiers of a P54 statement. */
    public const string APPEARANCES = 'P1350';

    public const string GOALS = 'P1351';

    /** The largest league_apps and league_goals (smallint unsigned). */
    public const int COUNT_MAX = 65535;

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
     * Items per sitelinks query, and nations per national-team lookup query (and items per query of countries()). The
     * national-team query for the 156 nations of the snapshot of 2026-11-29 took 10.2 s (1,423 rows), well inside the
     * query service's 60 s limit.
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

    /** The longest text a names.jsonl entry may have (CatalogueSnapshot checks 1 to 150 characters). */
    private const int NAME_MAX = 150;

    /** When two kinds reach the same item and the pack does not say which it is. */
    private const array KIND_PRIORITY = ['person', 'club', 'national_team', 'stadium', 'nation', 'competition'];

    /** The properties the fetch reads; every other statement is dropped as soon as an entity arrives. */
    private const array READ = [
        TeamClassifier::INSTANCE_OF, self::COUNTRY, self::CITIZENSHIP, self::MEMBER_OF_SPORTS_TEAM, self::HOME_VENUE,
        self::LOCATED_IN, self::HEADQUARTERS, PositionResolver::SUBCLASS_OF, self::POSITION, self::DATE_OF_BIRTH,
        self::INCEPTION, self::CAPACITY, self::COUNTRY_FOR_SPORT, self::OPENING, self::FIFA_CODE, TeamClassifier::SPORT,
        self::MEMBER_OF, self::OWNED_BY, TeamClassifier::COMPETITION_CLASS, self::DISSOLVED, self::OFFICIAL_NAME,
        self::WINNER, self::PARTICIPANT, self::SEASON_OF, self::HAS_PART, self::START_TIME, self::END_TIME,
        WikidataItems::POINT_IN_TIME, TeamClassifier::PART_OF, TeamClassifier::PARENT_ORGANIZATION,
    ];

    private const array READ_QUALIFIERS = [
        self::START_TIME, self::END_TIME, WikidataItems::POINT_IN_TIME, self::ACQUISITION, self::COUNTRY_FOR_SPORT,
        self::APPEARANCES, self::GOALS,
    ];

    /**
     * The parts of a snak's value the fetch reads: an item's id, a time with its precision, a quantity's amount, a
     * monolingual text with its language.
     */
    private const array VALUE_KEYS = ['id' => true, 'time' => true, 'precision' => true, 'amount' => true, 'text' => true, 'language' => true];

    /**
     * QIDs per WikidataClient::entities() call: one wbgetentities request, so only 50 full entities are decoded at a
     * time (500 ran out of PHP's 512 MB on 2026-11-29).
     */
    private const int LOAD_BATCH = 50;

    /** The trimmed entities fetched, by the QID asked for (null when not returned). */
    private ItemStore $items;

    /** The items of the saved answers of a resumed run, read when the first item is missing. */
    private ?SavedItems $saved = null;

    /** @var list<string> */
    private array $skipped = [];

    /** @var array<string, string> the club each first-team item stands for, by the item's QID */
    private array $firstTeams = [];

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

    /** @var list<string> every SPARQL query of the run (its rows are in the run's saved answers) */
    private array $queries = [];

    /** The run this fetch belongs to: where its answers are saved and its progress goes; null in a plain fetch(). */
    private ?FetchRun $run = null;

    /** The phase the progress lines name. */
    private string $phase = '';

    /** The HTTP requests of the run so far, for the progress lines (answers read from a resumed run count too). */
    private int $requests = 0;

    /** @var array<string, string> the label of each national team that is no senior team, by QID */
    private array $nonSenior = [];

    /** @var array<string, int> the P54 statements at each of them */
    private array $nonSeniorSpells = [];

    /** @var list<array{qid: string, label: string|null, reason: string}> */
    private array $excludedEditions = [];

    /** The date `retrieved` of every fact the run writes (Y-m-d). */
    private string $today = '';

    /** The client of the catalogue fetch: a copy that waits the Retry-After the query service asks for (forCatalogueFetch()). */
    private readonly WikidataClient $plain;

    /** The client of this fetch: $plain, saving its answers to the run's directory when there is a run. */
    private WikidataClient $wikidata;

    public function __construct(WikidataClient $wikidata)
    {
        $this->plain = $wikidata->forCatalogueFetch();
        $this->wikidata = $this->plain;
        $this->items = new ItemStore;
    }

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
     * The SPARQL query for the national teams that carry a FIFA code (P3441): the senior men's and women's teams of
     * every FIFA member, which no kept player's P54 need reach (Singapore, Lesotho and Mongolia have none). Youth
     * teams that carry a code too are dropped by the senior test (TeamClassifier::genderOf()).
     */
    public static function fifaNationalTeamsQuery(): string
    {
        $classes = implode(' ', array_map(fn (string $qid) => "wd:{$qid}", array_keys(TeamClassifier::NATIONAL_CLASSES)));

        return "SELECT DISTINCT ?team WHERE { VALUES ?class { {$classes} } ?team wdt:".TeamClassifier::INSTANCE_OF.' ?class ; wdt:'.self::FIFA_CODE.' ?code . }';
    }

    /**
     * The SPARQL query for the sitelink counts of items: how many Wikimedia pages each has (wikibase:sitelinks).
     *
     * @param  list<string>  $qids
     */
    public static function sitelinksQuery(array $qids): string
    {
        return SitelinkCounts::query($qids);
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
     * The SPARQL query for the edition items of a competition: the items whose P3450 (sports season of league or
     * competition) is the competition.
     */
    public static function editionsQuery(string $competition): string
    {
        return 'SELECT ?edition WHERE { ?edition wdt:'.self::SEASON_OF." wd:{$competition} }";
    }

    /**
     * The SPARQL query for the people with a (non-deprecated) P54 statement at a team. p:/ps: rather than wdt:, which
     * hides every normal-rank statement of a person that has a preferred P54 statement anywhere.
     */
    public static function membersQuery(string $team): string
    {
        return 'SELECT DISTINCT ?person WHERE { ?person p:'.self::MEMBER_OF_SPORTS_TEAM.' ?statement . ?statement ps:'
            .self::MEMBER_OF_SPORTS_TEAM." wd:{$team} ; wikibase:rank ?rank . FILTER(?rank != wikibase:DeprecatedRank) }";
    }

    /**
     * @param  string|null  $catalogueDir  the catalogue directory the snapshot is written to: read for team-name-links.json
     *                                     and for the persons its openfootball/ and martj42/ files reference, which
     *                                     stay in people.jsonl whatever the sets say (null: none)
     * @param  FetchRun|null  $run  the run: its directory takes every Wikidata answer as it arrives and gives the answers
     *                              saved before back (a resumed run), its progress sink gets a line per phase and batch,
     *                              and its day is the `retrieved` of every fact (null: nothing saved, no lines, today)
     * @return Result
     *
     * @throws RuntimeException when the pack's entities.json is unreadable, a pack QID is a redirect, the people
     *                          queries return no row or team-name-links.json is not what it should be
     */
    public function fetch(int $minSitelinks, string $packDir, ?string $catalogueDir = null, ?FetchRun $run = null): array
    {
        $this->begin($run);
        $this->items = new ItemStore;
        $this->saved = null;
        $this->skipped = [];
        $this->firstTeams = [];
        $this->teamsOf = [];
        $this->lookupTeamsOf = [];
        $this->lookedUp = [];
        $this->dropped = [];
        $this->wrongFetched = [];
        $this->nonSenior = [];
        $this->nonSeniorSpells = [];
        $this->excludedEditions = [];
        $this->today = $run?->retrieved() ?? Carbon::now()->toDateString();
        $pack = self::packEntities($packDir);
        $this->phase('content pack entities');
        $this->refuseRedirects($pack);
        $links = self::teamNameLinks($catalogueDir);
        $this->phase('team name links');
        $this->load(array_column($links, 'state'));

        // Competitions, their editions, and the teams of the editions: clubs, whose members become people, and national
        // teams, whose members become candidates.
        $this->phase('competitions');
        $this->load(Competitions::qids());
        $competitions = $this->named(Competitions::qids(), EntityKind::Competition, $pack);
        $this->phase('editions');
        $editions = $this->editions($competitions);
        $this->phase('edition teams');
        $editionTeams = $this->editionTeams($editions);
        $memberQids = [];
        $candidateQids = [];
        foreach ($editions as $edition) {
            $spec = Competitions::ALL[$edition['key']];
            foreach ($edition['teams'] as $entry) {
                $kind = $editionTeams[$entry['team']] ?? null;
                if ($kind === 'club' && $spec['members']) {
                    $memberQids[$entry['team']] = true;
                } elseif ($kind === 'national' && $spec['type'] === CompetitionType::International) {
                    $candidateQids[$entry['team']] = true;
                }
            }
        }
        $members = $this->membersOf(array_keys($memberQids), 'members of the clubs of the league editions');
        $candidates = $this->membersOf(array_keys($candidateQids), 'members of the national teams of the editions');

        // People: the sitelink set, the pack, the members of the clubs, the persons a committed file references.
        $this->phase('people by sitelinks');
        $found = [];
        foreach (self::queries($minSitelinks) as $i => $query) {
            $found = [...$found, ...WikidataItems::qids($this->sparql($query, 'range '.($i + 1).'/'.count(self::SHARD_OFFSETS)), 'item')];
        }
        if ($found === []) {
            throw new RuntimeException("The people queries returned no footballers with at least {$minSitelinks} sitelinks.");
        }
        $personQids = $this->sorted([...$found, ...$this->packOf($pack, EntityKind::Person), ...$members, ...self::referenced($catalogueDir)]);
        $this->phase('people');
        $this->load($personQids);
        $people = $this->named($personQids, EntityKind::Person, $pack, true, false);

        // Candidates: the people of the national teams of the editions, written to people.jsonl only when a committed
        // file references them (above) and otherwise to the run's candidates.jsonl.
        $candidateQids = $this->sorted($candidates);
        $this->phase('national team player candidates');
        $this->load($candidateQids);
        $candidatePeople = $this->named($candidateQids, EntityKind::Person, $pack, false, false);

        // Teams of their spells, and of the editions.
        $teamQids = [];
        foreach ($people as $person) {
            foreach (WikidataItems::statements($this->entityOf($person), self::MEMBER_OF_SPORTS_TEAM) as $statement) {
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
        $this->phase('teams');
        $this->phase('national teams with a FIFA code');
        $fifaTeams = WikidataItems::qids($this->sparql(self::fifaNationalTeamsQuery()), 'team');
        $listed = [...array_keys($editionTeams), ...array_column($links, 'team'), ...$this->packOf($pack, EntityKind::NationalTeam), ...$fifaTeams];
        $this->load([...$teamQids, ...$listed, ...$packClubs]);
        // A club's first-team item (Q97905919 for FC Bayern Munich) stands for the club, which is a team of its own here.
        $teamQids = [...$teamQids, ...$this->findFirstTeams([...$teamQids, ...$listed], $packClubs)];
        [$clubs, $nationalTeams, $unknown] = $this->teams($this->sorted([...$teamQids, ...$listed]), $packClubs, $pack);
        $seniors = $this->seniors($nationalTeams, $pack);

        // Home venues of the clubs.
        $this->phase('stadiums');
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
        $this->phase('places, positions and team classes');
        $places = [];
        foreach ($clubs as $club) {
            $places[] = $this->firstBestItem($club['entity'], self::HEADQUARTERS);
        }
        foreach ($stadiums as $stadium) {
            $places[] = $this->firstBestItem($stadium['entity'], self::LOCATED_IN);
        }
        $positionQids = [];
        foreach ([$people, $candidatePeople] as $set) {
            foreach ($set as $person) {
                foreach (WikidataItems::best($this->entityOf($person), self::POSITION) as $statement) {
                    if (($position = WikidataItems::item($statement)) !== null) {
                        $positionQids[] = $position;
                    }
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
            $entities = [];
            foreach ($qids as $qid) {
                if (($entity = $this->items->get($qid)) !== null) {
                    $entities[$qid] = $entity;
                }
            }

            return $entities;
        });
        $groups = $resolver->resolve(array_values(array_unique($positionQids)));

        // The nations of the people, the candidates and the national teams, fetched so that a redirected QID (merged
        // items) stands for its target: named() keeps a nation under its target's id.
        $this->phase('nations');
        $personNations = array_map(fn (array $person) => $this->nationOfPerson($this->entityOf($person)), $people);
        $candidateNations = array_map(fn (array $person) => $this->nationOfPerson($this->entityOf($person)), $candidatePeople);
        $teamNations = array_map(TeamClassifier::nationOf(...), $nationalTeams);
        $seniorNationQids = array_map(fn (array $team) => TeamClassifier::nationOf($team['entity']), $seniors);
        $this->load([...array_values($personNations), ...array_values($candidateNations), ...$teamNations, ...array_values($seniorNationQids)]);

        // People, then the nations a club or stadium can be placed in: those of the people and the pack that have a
        // FIFA code (England, Scotland, Wales, Northern Ireland, the Faroe Islands...), never Catalonia or the
        // Basque Country.
        $nationQids = $this->packOf($pack, EntityKind::Nation);
        $personRows = $this->personRows($people, $personNations, $groups, $clubs, $seniors, $nationQids);
        $candidateRows = $this->personRows($candidatePeople, $candidateNations, $groups, $clubs, $seniors, $nationQids);
        $competitionRows = [];
        foreach ($competitions as $qid => $competition) {
            $key = Competitions::keyOf($qid);
            if ($key === null) {
                $this->skipped[] = "competition {$qid}: redirects, the QID of Competitions::ALL must be changed";

                continue;
            }
            $spec = Competitions::ALL[$key];
            $competitionRows[$qid] = ['qid' => $qid, 'name' => $competition['name'], 'type' => $spec['type']->value, 'nation' => $spec['nation']];
            $nationQids[] = $spec['nation'];
        }
        foreach ($nationalTeams as $i => $team) {
            if (($nation = $this->canonical($teamNations[$i])) !== null) {
                $this->teamsOf[$nation][] = $team;
            }
        }
        // Nations no player's P54 reaches a national team of (Malta, Bahrain, Kuwait...), or whose national teams give
        // no code or no confederation, get theirs from the lookup. The nation of a senior national team is a nation of
        // the snapshot only when it has a FIFA code.
        $seniorNations = array_map(fn (?string $qid) => $this->canonical($qid), $seniorNationQids);
        $allNations = [...$nationQids, ...array_values(array_filter($seniorNations))];
        $this->phase('national teams of the nations');
        $this->lookUpNationalTeams($allNations);
        $this->load($allNations);
        $footballNations = [];
        foreach ($this->sorted($allNations) as $qid) {
            if ($this->codes($this->items[$qid] ?? [], $qid) !== []) {
                $footballNations[$qid] = true;
            }
        }
        foreach ($seniorNations as $nation) {
            if ($nation !== null && isset($footballNations[$nation])) {
                $nationQids[] = $nation;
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
        $nationalTeamRows = [];
        foreach ($seniors as $qid => $team) {
            $nation = $seniorNations[$qid] ?? null;
            $nationalTeamRows[$qid] = [
                'qid' => $qid,
                'name' => $team['name'],
                'nation' => $nation !== null && isset($footballNations[$nation]) ? $nation : null,
                'gender' => TeamClassifier::genderOf($team['entity'])?->value,
            ];
        }
        $nationQids = array_values(array_filter($nationQids, fn (?string $qid) => $qid !== null));
        $this->phase('nations of clubs and stadiums');
        $this->load($nationQids);
        $nations = $this->named($this->sorted($nationQids), EntityKind::Nation, $pack);
        $taken = fn (string $qid): bool => isset($personRows[$qid]) || isset($clubRows[$qid]) || isset($stadiumRows[$qid]);
        $tried = array_fill_keys($nationQids, true);
        $clubRows = $this->countryFallback($clubRows, $clubs, $nations, $tried, $taken, $pack);
        $stadiumRows = $this->countryFallback($stadiumRows, $stadiums, $nations, $tried, $taken, $pack);
        // The nations of clubs and stadiums and those countryFallback() added.
        $this->phase('national teams of the nations of clubs and stadiums');
        $this->lookUpNationalTeams(array_keys($nations));
        [$nationRows, $codes, $confederations] = $this->nationRows($nations, $pack);

        $snapshot = $this->resolveKinds([
            'people' => $personRows,
            'clubs' => $clubRows,
            'stadiums' => $stadiumRows,
            'nations' => $nationRows,
            'national_teams' => $nationalTeamRows,
            'competitions' => $competitionRows,
            'editions' => $this->editionRows($editions, $clubs, $seniors),
            'team_names' => $this->teamNames($clubs, $seniors, $links),
        ], $pack);
        $names = $this->namesRows($snapshot['people'], $snapshot['national_teams'], $snapshot['clubs'], $snapshot['nations']);
        $candidateRows = $this->restrict($candidateRows, $snapshot);
        $counted = array_keys($pack);
        foreach (array_keys(CatalogueSnapshot::FILES) as $file) {
            $counted = [...$counted, ...array_column($snapshot[$file], 'qid')];
        }
        $counted = $this->sorted($counted);
        // One query run for every item of both outputs: the entity lines and the candidates, and sitelinks.jsonl.
        $found = $this->sitelinkCounts($this->sorted([...$counted, ...array_map(strval(...), array_keys($candidateRows))]));
        $counts = $this->zeroFilled($snapshot, array_keys($candidateRows), $found);
        foreach (array_keys(CatalogueSnapshot::FILES) as $file) {
            $snapshot[$file] = $this->withSitelinks($snapshot[$file], $counts);
        }
        $candidateRows = $this->withSitelinks($candidateRows, $counts);
        $this->reportWrongStatements();

        $candidateOut = [];
        foreach ($candidateRows as $qid => $row) {
            $candidateOut[] = [...$row, 'names' => $this->namesOf($qid, $row['name'])];
        }
        $snapshot['names'] = $names;
        $snapshot['sitelinks'] = $this->rowsOf($counted, $found);

        return [
            'snapshot' => array_map(array_values(...), $snapshot),
            'report' => [
                'counts' => array_map(count(...), $snapshot),
                'skipped' => $this->skipped,
                'classes' => $this->histogram($classes),
                'positions' => $this->unmappedPositions([...$people, ...$candidatePeople], $groups),
                'codes' => $codes,
                'confederations' => $confederations,
                'editions' => $this->excludedEditions,
                'non_senior' => $this->nonSeniorReport(),
                'candidates' => count($candidateOut),
                'sitelinks_missing' => count($counted) - count($snapshot['sitelinks']),
            ],
            'raw' => [
                'queries' => $this->queries,
                'items' => $this->items,
                'candidates' => $candidateOut,
            ],
        ];
    }

    /**
     * The sitelinks.jsonl rows of the items, alone (catalogue:fetch --sitelinks-only): one query per LOOKUP_BATCH
     * items, each item asked once. An item Wikidata gives no count (merged or deleted) gets no row.
     *
     * @param  list<string>  $qids
     * @param  FetchRun|null  $run  as in fetch()
     * @return list<SitelinkRow> sorted by QID number
     *
     * @throws RuntimeException every failure of Wikidata (WikidataException)
     */
    public function fetchSitelinks(array $qids, ?FetchRun $run = null): array
    {
        $this->begin($run);

        return $this->sitelinkRows($this->sorted($qids));
    }

    /**
     * The reviewed links of a state item to a team (database/catalogue/team-name-links.json): the state's P571 and
     * P576 date a name of the team that Wikidata dates nowhere else (West Germany: Q713750 -> Q43310).
     *
     * @return list<array{state: string, team: string, name: string}>
     *
     * @throws RuntimeException when the file is not a list of {state, team, name} with QIDs and a name
     */
    private static function teamNameLinks(?string $dir): array
    {
        $path = $dir === null ? null : mb_rtrim($dir, '/').'/team-name-links.json';
        if ($path === null || ! is_file($path)) {
            return [];
        }
        try {
            $links = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("{$path}: not valid JSON ({$e->getMessage()})");
        }
        if (! is_array($links) || ! array_is_list($links)) {
            throw new RuntimeException("{$path}: not one top-level array");
        }
        $kept = [];
        foreach ($links as $i => $link) {
            $state = is_array($link) ? ($link['state'] ?? null) : null;
            $team = is_array($link) ? ($link['team'] ?? null) : null;
            $name = is_array($link) ? ($link['name'] ?? null) : null;
            if (! is_string($state) || preg_match('/^Q[1-9]\d*$/', $state) !== 1 || ! is_string($team) || preg_match('/^Q[1-9]\d*$/', $team) !== 1
                || ! is_string($name) || mb_trim($name) === '') {
                throw new RuntimeException("{$path}: entry {$i} needs a \"state\" and a \"team\" QID and a \"name\"");
            }
            $kept[] = ['state' => $state, 'team' => $team, 'name' => $name];
        }

        return $kept;
    }

    /**
     * The persons the committed openfootball/ and martj42/ files of the catalogue directory reference (scorer, person):
     * they stay in people.jsonl, so a rerun after those files were written changes no byte.
     *
     * @return list<string>
     */
    private static function referenced(?string $dir): array
    {
        $qids = [];
        foreach ([['openfootball/goals', 'scorer'], ['openfootball/squads', 'person'], ['martj42/goals', 'scorer']] as [$file, $key]) {
            $path = $dir === null ? null : mb_rtrim($dir, '/')."/{$file}.jsonl";
            if ($path === null || ! is_file($path)) {
                continue;
            }
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $row = json_decode($line, true);
                $qid = is_array($row) ? ($row[$key] ?? null) : null;
                if (is_string($qid) && preg_match('/^Q[1-9]\d*$/', $qid) === 1) {
                    $qids[$qid] = true;
                }
            }
        }

        return array_keys($qids);
    }

    /**
     * The English label of an item, else its mul label.
     *
     * @param  array<string, mixed>  $entity
     */
    private static function labelOrMul(array $entity): ?string
    {
        $label = WikidataItems::label($entity) ?? ($entity['labels']['mul']['value'] ?? null);

        return is_string($label) && mb_trim($label) !== '' ? $label : null;
    }

    /**
     * The split season a label begins with ("2025–26 La Liga", "2025-26 Serie A", "2025–2026 ...") when it starts in
     * $startYear, else null.
     */
    private static function seasonOfLabel(?string $label, ?int $startYear): ?string
    {
        if ($label === null || $startYear === null || preg_match('/^(\d{4})\s*[–-]\s*(\d{4}|\d{2})(?!\d)/u', $label, $match) !== 1) {
            return null;
        }
        $first = (int) $match[1];
        $second = (int) mb_substr($match[2], -2);
        if ($first !== $startYear || $second !== ($first + 1) % 100) {
            return null;
        }

        return sprintf('%04d-%02d', $first, $second);
    }

    /**
     * "YYYY" when both dates fall in one year, "YYYY-YY" when the end is in the year after the start, else null.
     */
    private static function season(?string $start, ?string $end): ?string
    {
        $from = WikidataItems::year($start);
        $to = WikidataItems::year($end);
        if ($from === null || $to === null || $from < 1000 || $from > 9999) {
            return null;
        }
        if ($to === $from) {
            return sprintf('%04d', $from);
        }

        return $to === $from + 1 ? sprintf('%04d-%02d', $from, $to % 100) : null;
    }

    /**
     * An entity reduced to what the fetch reads: its id, revision, English and mul labels, English aliases and the READ
     * statements with their id, rank, main value and READ_QUALIFIERS, each snak cut down to its snaktype and the
     * VALUE_KEYS of its value, so tens of thousands of items fit in memory. The result is shaped like a
     * wbgetentities entity, so trim() of a trimmed entity is the same entity (the recorded fixtures are trimmed).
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
                if (is_string($statement['id'] ?? null)) {
                    $kept['id'] = $statement['id'];
                }
                foreach (self::READ_QUALIFIERS as $qualifier) {
                    foreach ((array) ($statement['qualifiers'][$qualifier] ?? []) as $snak) {
                        $kept['qualifiers'][$qualifier][] = self::snak((array) $snak);
                    }
                }
                $claims[$property][] = $kept;
            }
        }

        $labels = [];
        foreach (['en', 'mul'] as $language) {
            if (isset($entity['labels'][$language])) {
                $labels[$language] = $entity['labels'][$language];
            }
        }
        $aliases = [];
        foreach ((array) ($entity['aliases']['en'] ?? []) as $alias) {
            if (is_array($alias) && is_string($alias['value'] ?? null)) {
                $aliases['en'][] = ['language' => 'en', 'value' => $alias['value']];
            }
        }

        return [
            'id' => $entity['id'] ?? null,
            'lastrevid' => $entity['lastrevid'] ?? null,
            'labels' => $labels,
            'aliases' => $aliases,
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

    /** Starts a fetch of $run: its client, an empty request count and query list. */
    private function begin(?FetchRun $run): void
    {
        $this->run = $run;
        $this->wikidata = $run === null ? $this->plain : $this->plain->recordingTo($run->answers);
        $this->requests = 0;
        $this->queries = [];
        $this->phase = '';
    }

    /**
     * The sitelink counts of the items (unique, sorted, so a resumed run asks the same queries), one query per
     * LOOKUP_BATCH items, each item asked once.
     *
     * @param  list<string>  $qids
     * @return array<string, int> by QID, only the items with a count
     */
    private function sitelinkCounts(array $qids): array
    {
        $this->phase('sitelinks');
        $batches = array_chunk($qids, self::LOOKUP_BATCH);
        $counts = [];
        foreach ($batches as $i => $batch) {
            $counts += SitelinkCounts::counts($this->sparql(self::sitelinksQuery($batch), ($i + 1).'/'.count($batches)));
        }

        return $counts;
    }

    /**
     * The sitelinks.jsonl rows of the items: the ones with a count, in the order of $qids.
     *
     * @param  list<string>  $qids
     * @param  array<string, int>  $counts  by QID
     * @return list<SitelinkRow>
     */
    private function rowsOf(array $qids, array $counts): array
    {
        $rows = [];
        foreach ($qids as $qid) {
            if (isset($counts[$qid])) {
                $rows[] = ['qid' => $qid, 'sitelinks' => $counts[$qid]];
            }
        }

        return $rows;
    }

    /**
     * The sitelinks.jsonl rows of the items.
     *
     * @param  list<string>  $qids  sorted, unique
     * @return list<SitelinkRow> in the order of $qids, only the items with a count
     */
    private function sitelinkRows(array $qids): array
    {
        return $this->rowsOf($qids, $this->sitelinkCounts($qids));
    }

    /**
     * The result rows of a SPARQL query. The query is noted for the run's raw data; the rows are in the run's saved
     * answers, never kept here (a hundred thousand rows of members are 100 MB as arrays).
     *
     * @return list<array<string, mixed>>
     */
    private function sparql(string $query, string $label = ''): array
    {
        $bindings = $this->wikidata->sparql($query);
        $this->queries[] = $query;
        $this->requests++;
        $this->run?->say(mb_trim("{$this->phase}: SPARQL query {$label}").' ('.count($bindings).' rows, request '.$this->requests.')');

        return $bindings;
    }

    /**
     * The QIDs of the people with a P54 at any of the teams, one query per team.
     *
     * @param  list<string>  $teams
     * @return list<string>
     */
    private function membersOf(array $teams, string $phase): array
    {
        $this->phase($phase);
        $teams = $this->sorted($teams);
        $members = [];
        foreach ($teams as $i => $team) {
            foreach (WikidataItems::qids($this->sparql(self::membersQuery($team), ($i + 1).'/'.count($teams)." ({$team})"), 'person') as $qid) {
                $members[$qid] = true;
            }
        }

        return array_map(strval(...), array_keys($members));
    }

    /** Names the phase the progress lines belong to and prints its first line. */
    private function phase(string $name): void
    {
        $this->phase = $name;
        $this->run?->say("phase: {$name}");
    }

    /**
     * The entity of a person of named(): read from the item store, never held in the list of people.
     *
     * @param  array{entity: array<string, mixed>, name: string, key: string}  $person
     * @return array<string, mixed>
     */
    private function entityOf(array $person): array
    {
        return $this->items->get($person['key']) ?? [];
    }

    /**
     * The edition items of the competitions that pass the edition rule (Competitions): the item's P31 is in the
     * competition's edition classes, it has a P1923 or a P1346 and it has a P580/P582 or a P585. Every other item
     * of the competition's P3450 answer is listed in the report with its QID and the first rule it fails. An
     * edition with a start and an end year more than one year apart (a qualification cycle) fails with the dates.
     * Teams and winners are QIDs as the statements hold them (editionTeams() follows redirects).
     *
     * @param  array<string, array{entity: array<string, mixed>, name: string}>  $competitions  by QID
     * @return list<array{key: string, competition: string, qid: string, season: string, start: string|null, end: string|null, teams: list<array{team: string, ref: string|null}>, winners: list<array{team: string, ref: string|null}>, ref: string|null}>
     */
    private function editions(array $competitions): array
    {
        $found = [];
        foreach (Competitions::ALL as $key => $spec) {
            if (isset($competitions[$spec['qid']])) {
                $found[$key] = $this->sorted(WikidataItems::qids($this->sparql(self::editionsQuery($spec['qid'])), 'edition'));
            }
        }
        $this->load(array_merge(...array_values($found)));

        $editions = [];
        foreach ($found as $key => $qids) {
            $spec = Competitions::ALL[$key];
            foreach ($qids as $qid) {
                $item = $this->items[$qid] ?? null;
                $label = $item === null ? null : self::labelOrMul($item);
                $fail = function (string $reason) use ($qid, $label): void {
                    $this->excludedEditions[] = ['qid' => $qid, 'label' => $label, 'reason' => $reason];
                    $this->skipped[] = "edition {$qid} (".($label ?? 'no label')."): {$reason}";
                };
                if ($item === null) {
                    $fail('not returned by wbgetentities');

                    continue;
                }

                // Rule 1: its P31 is in the competition's edition classes.
                $classes = TeamClassifier::classes($item);
                if (array_intersect($classes, $spec['classes']) === []) {
                    $fail('fails rule 1: P31 '.($classes === [] ? 'none' : implode(', ', $classes))." is none of the edition classes of {$key} (".implode(', ', $spec['classes']).')');

                    continue;
                }

                // Rule 2: it has a P1923 or a P1346.
                $teams = $this->statementItems($item, self::PARTICIPANT, false);
                if (in_array($qid, Competitions::GROUP_EDITIONS, true)) {
                    $parts = array_column($this->statementItems($item, self::HAS_PART, false), 'team');
                    $this->load($parts);
                    $listed = array_column($teams, 'team');
                    foreach ($parts as $part) {
                        $group = $this->items[$part] ?? null;
                        if ($group === null || ! in_array(Competitions::GROUP_CLASS, TeamClassifier::classes($group), true)) {
                            continue;
                        }
                        foreach ($this->statementItems($group, self::PARTICIPANT, false) as $entry) {
                            if (! in_array($entry['team'], $listed, true)) {
                                $teams[] = $entry;
                                $listed[] = $entry['team'];
                            }
                        }
                    }
                }
                $winners = $this->statementItems($item, self::WINNER, true);
                if ($teams === [] && $winners === []) {
                    $fail('fails rule 2: no participating team (P1923) and no winner (P1346)');

                    continue;
                }

                // Rule 3: it has a P580/P582 or a P585.
                $start = $this->editionTime($item, [self::START_TIME, WikidataItems::POINT_IN_TIME, self::END_TIME]);
                $end = $this->editionTime($item, [self::END_TIME, WikidataItems::POINT_IN_TIME, self::START_TIME]);
                if ($start === null && $end === null) {
                    $fail('fails rule 3: no start time (P580), end time (P582) or point in time (P585)');

                    continue;
                }
                $startDate = $this->date($qid, $start);
                $endDate = $this->date($qid, $end);
                $season = self::season($startDate ?? $endDate, $endDate ?? $startDate);
                // A start and no end or point in time (the 2025-26 La Liga item has only P580): the dates alone read as the
                // calendar year of the start. The label's season ("2025–26 La Liga") says better, and no end is not the start.
                if ($startDate !== null && $this->editionTime($item, [self::END_TIME, WikidataItems::POINT_IN_TIME]) === null) {
                    $labelled = self::seasonOfLabel($label, WikidataItems::year($startDate));
                    if ($labelled !== null) {
                        $season = $labelled;
                        $endDate = null;
                    }
                }
                if ($season === null) {
                    $fail('fails rule 3: start '.($startDate ?? 'none').' and end '.($endDate ?? 'none').' are no calendar year or two consecutive years');

                    continue;
                }

                $ref = null;
                foreach (WikidataItems::statements($item, self::SEASON_OF) as $statement) {
                    if (WikidataItems::item($statement) === $spec['qid']) {
                        $ref = is_string($statement['id'] ?? null) ? $statement['id'] : null;
                        break;
                    }
                }
                $editions[] = [
                    'key' => $key,
                    'competition' => $spec['qid'],
                    'qid' => $qid,
                    'season' => $season,
                    'start' => $startDate,
                    'end' => $endDate,
                    'teams' => $teams,
                    'winners' => $winners,
                    'ref' => $ref,
                ];
            }
        }

        $resolved = EditionDuplicates::resolve($editions);
        foreach ($resolved['dropped'] as $drop) {
            $label = isset($this->items[$drop['qid']]) ? self::labelOrMul($this->items[$drop['qid']]) : null;
            $this->excludedEditions[] = ['qid' => $drop['qid'], 'label' => $label, 'reason' => $drop['reason']];
            $this->skipped[] = "edition {$drop['qid']} (".($label ?? 'no label')."): {$drop['reason']}";
        }

        return $resolved['kept'];
    }

    /**
     * The first value of the first of $properties the item has as a time statement (best rank).
     *
     * @param  array<string, mixed>  $item
     * @param  list<string>  $properties
     * @return array{date: string, precision: int}|null
     */
    private function editionTime(array $item, array $properties): ?array
    {
        foreach ($properties as $property) {
            foreach (WikidataItems::best($item, $property) as $statement) {
                if (($time = WikidataItems::time($statement)) !== null) {
                    return $time;
                }
            }
        }

        return null;
    }

    /**
     * The items of a property's statements with their statement ids (non-deprecated ones; the best ones when $best).
     *
     * @param  array<string, mixed>  $item
     * @return list<array{team: string, ref: string|null}>
     */
    private function statementItems(array $item, string $property, bool $best): array
    {
        $entries = [];
        foreach ($best ? WikidataItems::best($item, $property) : WikidataItems::statements($item, $property) as $statement) {
            if (($qid = WikidataItems::item($statement)) !== null) {
                $entries[] = ['team' => $qid, 'ref' => is_string($statement['id'] ?? null) ? $statement['id'] : null];
            }
        }

        return $entries;
    }

    /**
     * Loads the teams and winners of the editions, follows redirects in them (in the editions), and says which of the
     * teams are clubs (TeamClassifier CLUB) and which senior national teams (genderOf()); any other team is left to
     * teams() to classify and report. A World Cup before 2022 lists "<Country> at the FIFA World Cup" items under
     * P1923, not the national teams: such an item stands for the senior national team its P31 class is a subclass of
     * (P31 "Russia at the FIFA World Cup", whose P279 is Russia's national team), the statement id staying the ref.
     *
     * @param  list<array<string, mixed>>  $editions
     * @return array<string, string> 'club' or 'national' by team QID
     */
    private function editionTeams(array &$editions): array
    {
        $qids = [];
        foreach ($editions as $edition) {
            foreach ([...$edition['teams'], ...$edition['winners']] as $entry) {
                $qids[] = $entry['team'];
            }
        }
        $this->load($qids);
        $classOf = [];
        foreach (array_unique($qids) as $qid) {
            $entity = $this->items[$this->canonical($qid) ?? $qid] ?? $this->items[$qid] ?? null;
            if ($entity !== null && TeamClassifier::classify($qid, $entity) === TeamClassifier::UNKNOWN) {
                $classOf[$qid] = TeamClassifier::classes($entity);
            }
        }
        $this->load(array_merge([], ...array_values($classOf)));
        $targetsOf = [];
        foreach ($classOf as $qid => $classes) {
            foreach ($classes as $class) {
                foreach (WikidataItems::statements($this->items[$class] ?? [], PositionResolver::SUBCLASS_OF) as $statement) {
                    if (($target = WikidataItems::item($statement)) !== null) {
                        $targetsOf[$qid][] = $target;
                    }
                }
            }
        }
        $this->load(array_merge([], ...array_values($targetsOf)));
        $stands = [];
        foreach ($targetsOf as $qid => $targets) {
            foreach ($targets as $target) {
                $entity = $this->items[$target] ?? null;
                if ($entity !== null && TeamClassifier::classify($target, $entity) === TeamClassifier::NATIONAL && TeamClassifier::genderOf($entity) !== null) {
                    $stands[$qid] = $target;
                    break;
                }
            }
        }

        $kinds = [];
        foreach ($editions as $i => $edition) {
            foreach (['teams', 'winners'] as $list) {
                foreach ($edition[$list] as $j => $entry) {
                    $team = $stands[$entry['team']] ?? $this->canonical($entry['team']) ?? $entry['team'];
                    $editions[$i][$list][$j]['team'] = $team;
                    $entity = $this->items[$team] ?? $this->items[$entry['team']] ?? null;
                    if ($entity === null) {
                        continue;
                    }
                    $class = TeamClassifier::classify($team, $entity);
                    if ($class === TeamClassifier::CLUB) {
                        $kinds[$team] = 'club';
                    } elseif ($class === TeamClassifier::NATIONAL && TeamClassifier::genderOf($entity) !== null) {
                        $kinds[$team] = 'national';
                    }
                }
            }
        }

        return $kinds;
    }

    /**
     * editions.jsonl rows: the kept editions with the teams and the winner that are kept clubs or senior national
     * teams, a first-team item as its club. Several different winners (Wikidata's UEFA Euro 2004 lists two) give no
     * winner.
     *
     * @param  list<array<string, mixed>>  $editions
     * @param  array<string, array{entity: array<string, mixed>, name: string}>  $clubs
     * @param  array<string, array{entity: array<string, mixed>, name: string}>  $seniors
     * @return array<string, array<string, mixed>> by edition QID
     */
    private function editionRows(array $editions, array $clubs, array $seniors): array
    {
        $rows = [];
        foreach ($editions as $edition) {
            // A first-team item stands for its club; the club's own statement keeps its id when both are listed.
            $kept = function (array $entries) use ($clubs, $seniors): array {
                usort($entries, fn (array $a, array $b) => isset($this->firstTeams[$a['team']]) <=> isset($this->firstTeams[$b['team']]));

                return array_reduce($entries, function (array $carry, array $entry) use ($clubs, $seniors) {
                    $team = $this->firstTeams[$entry['team']] ?? $entry['team'];
                    if (isset($clubs[$team]) || isset($seniors[$team])) {
                        $carry[$team] ??= $entry['ref'];
                    }

                    return $carry;
                }, []);
            };
            $teams = $kept($edition['teams']);
            $winners = $kept($edition['winners']);
            if (count($winners) > 1) {
                $this->skipped[] = "edition {$edition['qid']}: several winners (".implode(', ', array_keys($winners)).'), none kept';
            }
            $rows[$edition['qid']] = [
                'qid' => $edition['qid'],
                'competition' => $edition['competition'],
                'season' => $edition['season'],
                'start' => $edition['start'],
                'end' => $edition['end'],
                'winner' => count($winners) === 1 ? ['team' => array_key_first($winners), 'ref' => array_values($winners)[0]] : null,
                'teams' => array_map(fn (string $team, ?string $ref) => ['team' => $team, 'ref' => $ref], array_keys($teams), array_values($teams)),
                'ref' => $edition['ref'],
                'retrieved' => $this->today,
            ];
        }

        return $rows;
    }

    /**
     * team_names.jsonl rows: every P1448 statement of a kept club or senior national team that has a P580 or a P582,
     * and one row per team-name-links.json entry (the name, dated by the state's P571 and P576, both statement ids as
     * ref).
     *
     * @param  array<string, array{entity: array<string, mixed>, name: string}>  $clubs
     * @param  array<string, array{entity: array<string, mixed>, name: string}>  $seniors
     * @param  list<array{state: string, team: string, name: string}>  $links
     * @return list<array<string, mixed>>
     */
    private function teamNames(array $clubs, array $seniors, array $links): array
    {
        $rows = [];
        foreach ([...$clubs, ...$seniors] as $team => $item) {
            foreach (WikidataItems::statements($item['entity'], self::OFFICIAL_NAME) as $statement) {
                $text = $statement['mainsnak']['datavalue']['value']['text'] ?? null;
                $from = $this->date($team, WikidataItems::qualifierTime($statement, self::START_TIME));
                $to = $this->date($team, WikidataItems::qualifierTime($statement, self::END_TIME));
                if (! is_string($text) || ($from === null && $to === null) || ! $this->nameFits($team, $text)) {
                    continue;
                }
                $rows[] = [
                    'team' => $team,
                    'name' => $text,
                    'from' => $from,
                    'to' => $to,
                    'ref' => is_string($statement['id'] ?? null) ? $statement['id'] : null,
                    'retrieved' => $this->today,
                ];
            }
        }

        foreach ($links as $link) {
            $state = $this->items[$link['state']] ?? null;
            if (! isset($clubs[$link['team']]) && ! isset($seniors[$link['team']])) {
                $this->skipped[] = "team-name-links.json: team {$link['team']} is no kept club or senior national team, \"{$link['name']}\" left out";

                continue;
            }
            if ($state === null) {
                $this->skipped[] = "team-name-links.json: state {$link['state']} not returned by wbgetentities, \"{$link['name']}\" left out";

                continue;
            }
            $refs = [];
            $range = [];
            foreach ([self::INCEPTION, self::DISSOLVED] as $property) {
                $range[$property] = null;
                foreach (WikidataItems::best($state, $property) as $statement) {
                    if (($time = WikidataItems::time($statement)) !== null) {
                        $range[$property] = $this->date($link['state'], $time);
                        if (is_string($statement['id'] ?? null)) {
                            $refs[] = $statement['id'];
                        }
                        break;
                    }
                }
            }
            if ($range[self::INCEPTION] === null && $range[self::DISSOLVED] === null) {
                $this->skipped[] = "team-name-links.json: state {$link['state']} has no P571 or P576, \"{$link['name']}\" left out";

                continue;
            }
            if ($this->nameFits($link['team'], $link['name'])) {
                $rows[] = [
                    'team' => $link['team'],
                    'name' => $link['name'],
                    'from' => $range[self::INCEPTION],
                    'to' => $range[self::DISSOLVED],
                    'ref' => $refs === [] ? null : implode(' ', $refs),
                    'retrieved' => $this->today,
                ];
            }
        }

        return $rows;
    }

    /** Whether a team name is one the snapshot accepts (at most MAX_NAME characters, a letter or digit after norm()). */
    private function nameFits(string $team, string $name): bool
    {
        if (mb_strlen($name) > self::MAX_NAME || TextNormalizer::norm($name) === '') {
            $this->skipped[] = "name of {$team}: \"".mb_substr($name, 0, 40).'" is longer than '.self::MAX_NAME.' characters or has no letter or digit, left out';

            return false;
        }

        return true;
    }

    /**
     * The senior national teams among the national teams (TeamClassifier::genderOf()), named; the others are no
     * team of the snapshot, their P54 statements are counted in the report.
     *
     * @param  list<array<string, mixed>>  $nationalTeams
     * @param  array<string, array{kind: string, name: string}>  $pack
     * @return array<string, array{entity: array<string, mixed>, name: string}>
     */
    private function seniors(array $nationalTeams, array $pack): array
    {
        $qids = [];
        foreach ($nationalTeams as $team) {
            $id = is_string($team['id'] ?? null) ? $team['id'] : null;
            if ($id === null) {
                continue;
            }
            if (TeamClassifier::genderOf($team) !== null) {
                $qids[] = $id;

                continue;
            }
            $label = WikidataItems::label($team) ?? 'no English label';
            $this->nonSenior[$id] = $label;
            $classes = [];
            foreach (WikidataItems::statements($team, TeamClassifier::COMPETITION_CLASS) as $statement) {
                $classes[] = WikidataItems::item($statement) ?? '?';
            }
            $this->skipped[] = "team {$id} ({$label}): national team that is no senior team (P2094 ".($classes === [] ? 'none' : implode(', ', $classes)).'), its spells are skipped';
        }
        $this->load($qids);

        return $this->named($this->sorted($qids), EntityKind::NationalTeam, $pack);
    }

    /** @return list<array{qid: string, label: string|null, spells: int}> */
    private function nonSeniorReport(): array
    {
        $rows = [];
        foreach ($this->nonSenior as $qid => $label) {
            $rows[] = ['qid' => $qid, 'label' => $label, 'spells' => $this->nonSeniorSpells[$qid] ?? 0];
        }
        usort($rows, fn (array $a, array $b) => $b['spells'] <=> $a['spells'] ?: SnapshotWriter::number($a['qid']) <=> SnapshotWriter::number($b['qid']));

        return $rows;
    }

    /**
     * The rows of a set of people: name, birth, nation, position and spells.
     *
     * @param  array<string, array{entity: array<string, mixed>, name: string, key: string}>  $set
     * @param  array<string, string|null>  $nations  the nation each person's statements hold, by QID
     * @param  array<string, Position|null>  $groups
     * @param  array<string, array{entity: array<string, mixed>, name: string}>  $clubs
     * @param  array<string, array{entity: array<string, mixed>, name: string}>  $seniors
     * @param  list<string|null>  $nationQids  gets the nation of every row
     * @return array<string, array<string, mixed>>
     */
    private function personRows(array $set, array $nations, array $groups, array $clubs, array $seniors, array &$nationQids): array
    {
        $rows = [];
        foreach ($set as $qid => $person) {
            $entity = $this->entityOf($person);
            $nation = $this->canonical($nations[$qid]);
            $position = null;
            foreach (WikidataItems::best($entity, self::POSITION) as $statement) {
                $position = $groups[WikidataItems::item($statement) ?? ''] ?? null;
                if ($position !== null) {
                    break;
                }
            }
            $born = WikidataItems::best($entity, self::DATE_OF_BIRTH);
            $rows[$qid] = [
                'qid' => $qid,
                'name' => $person['name'],
                'born' => $this->date($qid, $born === [] ? null : WikidataItems::time($born[0])),
                'nation' => $nation,
                'position' => $position?->value,
                'spells' => $this->spells($qid, $entity, $clubs, $seniors),
            ];
            $nationQids[] = $nation;
        }

        return $rows;
    }

    /**
     * names.jsonl rows: the names of every written person, national team and club. A national team that is the only
     * men's team of its nation also gets the nation's label and English aliases ("Côte d'Ivoire", "Cabo Verde"),
     * which sources use for the country; a nation with two men's teams (Algeria and the FLN team) gives them to
     * neither, so the country's name never makes the two teams ambiguous.
     *
     * @param  array<string, array<string, mixed>>  $people
     * @param  array<string, array<string, mixed>>  $nationalTeams
     * @param  array<string, array<string, mixed>>  $clubs
     * @param  array<string, array<string, mixed>>  $nations
     * @return list<array<string, mixed>>
     */
    private function namesRows(array $people, array $nationalTeams, array $clubs, array $nations): array
    {
        $menOf = [];
        foreach ($nationalTeams as $row) {
            if ($row['gender'] === TeamGender::Men->value && $row['nation'] !== null) {
                $menOf[$row['nation']] = ($menOf[$row['nation']] ?? 0) + 1;
            }
        }

        $firstTeamsOf = [];
        foreach ($this->firstTeams as $team => $club) {
            $firstTeamsOf[$club][] = $team;
        }

        $rows = [];
        foreach ([...$people, ...$nationalTeams, ...$clubs] as $qid => $row) {
            $names = $this->namesOf($qid, (string) $row['name']);
            // A club answers to the names of its first-team items too (openfootball says "FC Bayern München").
            foreach ($firstTeamsOf[$qid] ?? [] as $team) {
                $label = WikidataItems::label($this->items[$team] ?? []);
                if ($label !== null && mb_strlen($label) <= self::NAME_MAX && TextNormalizer::norm($label) !== '') {
                    $names = array_values(array_unique([...$names, ...$this->namesOf($team, $label)]));
                }
            }
            $nation = $row['nation'] ?? null;
            if (isset($nationalTeams[$qid]) && $row['gender'] === TeamGender::Men->value && is_string($nation) && ($menOf[$nation] ?? 0) === 1 && isset($nations[$nation])) {
                $names = array_values(array_unique([...$names, ...$this->namesOf($nation, (string) $nations[$nation]['name'])]));
            }
            $rows[] = ['qid' => $qid, 'names' => $names];
        }

        return $rows;
    }

    /**
     * The name the snapshot has for an item, then its English aliases, each once: what a source's spelling is
     * matched against. Never an entity_aliases row.
     *
     * @return list<string>
     */
    private function namesOf(string $qid, string $name): array
    {
        $names = [$name];
        foreach ((array) ($this->items[$qid]['aliases']['en'] ?? []) as $alias) {
            $value = is_array($alias) ? ($alias['value'] ?? null) : null;
            if (is_string($value) && mb_trim($value) !== '' && mb_strlen($value) <= self::NAME_MAX && ! in_array($value, $names, true)) {
                $names[] = $value;
            }
        }

        return $names;
    }

    /**
     * A candidate row as it would be written to people.jsonl: a nation that is not a nation of the snapshot is
     * dropped, and so is a spell at a team that is no club or national team of it.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @param  array<string, array<string, array<string, mixed>>>  $snapshot
     * @return array<string, array<string, mixed>>
     */
    private function restrict(array $rows, array $snapshot): array
    {
        foreach ($rows as $qid => $row) {
            if ($row['nation'] !== null && ! isset($snapshot['nations'][$row['nation']])) {
                $rows[$qid]['nation'] = null;
            }
            $rows[$qid]['spells'] = array_values(array_filter(
                $row['spells'],
                fn (array $spell) => isset($snapshot['clubs'][$spell['team']]) || isset($snapshot['national_teams'][$spell['team']]),
            ));
        }

        return $rows;
    }

    /**
     * The sitelink count of every item of the entity files and of the candidates for the `sitelinks` key: the answer's
     * count, and 0, reported, for an item the answers lack.
     *
     * @param  array<string, array<array-key, array<string, mixed>>>  $snapshot  the entity files by QID, and others
     * @param  list<array-key>  $candidates  QIDs
     * @param  array<string, int>  $found  the counts the query answered, by QID
     * @return array<string, int> by QID
     */
    private function zeroFilled(array $snapshot, array $candidates, array $found): array
    {
        $qids = $candidates;
        foreach (array_keys(CatalogueSnapshot::FILES) as $file) {
            $qids = [...$qids, ...array_keys($snapshot[$file])];
        }
        $counts = [];
        foreach ($this->sorted(array_map(strval(...), $qids)) as $qid) {
            if (! isset($found[$qid])) {
                $this->skipped[] = "sitelinks of {$qid}: not returned, written as 0";
            }
            $counts[$qid] = $found[$qid] ?? 0;
        }

        return $counts;
    }

    /**
     * Every row with its `sitelinks` as its last key.
     *
     * @param  array<array-key, array<string, mixed>>  $rows  by QID
     * @param  array<string, int>  $counts  by QID
     * @return array<array-key, array<string, mixed>>
     */
    private function withSitelinks(array $rows, array $counts): array
    {
        foreach ($rows as $qid => $row) {
            $rows[$qid]['sitelinks'] = $counts[$qid];
        }

        return $rows;
    }

    /**
     * The appearances or goals of a P54 statement (P1350, P1351): the one distinct whole number from 0 to COUNT_MAX of
     * its qualifiers; null when it has none, several or one outside the column, the last two reported.
     *
     * @param  array<string, mixed>  $statement
     */
    private function count(string $qid, array $statement, string $property): ?int
    {
        $amounts = [];
        foreach ((array) ($statement['qualifiers'][$property] ?? []) as $snak) {
            $amount = is_array($snak) ? ($snak['datavalue']['value']['amount'] ?? null) : null;
            if (is_string($amount) && preg_match('/^\+?(\d+)$/', $amount, $m) === 1) {
                $amounts[(int) $m[1]] = true;
            } elseif (is_string($amount)) {
                $this->skipped[] = "{$property} of {$qid}: {$amount} is no whole number from 0 to ".self::COUNT_MAX.', left out';
            }
        }
        if (count($amounts) > 1) {
            $this->skipped[] = "{$property} of {$qid}: several values (".implode(', ', array_keys($amounts)).') on one statement, left out';

            return null;
        }

        return $this->inRange("{$property} of {$qid}", $amounts === [] ? null : array_key_first($amounts), 0, self::COUNT_MAX);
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
            if ($qid !== null && ! $this->items->has($qid)) {
                $missing[$qid] = true;
            }
        }
        if ($missing === []) {
            return;
        }
        // A resumed run reads what it holds in any saved answer, whatever batch it came in, before it asks Wikidata.
        if ($this->run?->resume === true) {
            $this->saved ??= new SavedItems($this->run->answers);
            $found = $this->saved->each($this->sorted(array_keys($missing)), function (string $qid, array $entity) use (&$missing): void {
                $this->items->set($qid, $this->withoutWrongStatements(self::trim($entity)));
                unset($missing[$qid]);
            });
            if ($found > 0) {
                $this->run->say("{$this->phase}: {$found} items read from the saved answers");
            }
            if ($missing === []) {
                return;
            }
        }
        $batches = array_chunk($this->sorted(array_keys($missing)), self::LOAD_BATCH);
        foreach ($batches as $i => $batch) {
            $entities = $this->wikidata->entities($batch, WikidataClient::CATALOGUE_LANGUAGES);
            foreach ($batch as $qid) {
                $this->items->set($qid, isset($entities[$qid]) ? $this->withoutWrongStatements(self::trim($entities[$qid])) : null);
            }
            unset($entities);
            $this->requests++;
            $this->run?->say("{$this->phase}: items batch ".($i + 1).'/'.count($batches).' ('.count($batch).' ids, '.$this->items->count().' items read, request '.$this->requests.')');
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
     * A competition falls back to its `mul` label (Serie A has no English one) and keeps the pack's name when the pack
     * has it; a person, club, stadium, nation or national team has only the English label. $report false leaves the
     * skipped items out of the report (the candidates: tens of thousands of lines). $keepEntity false leaves `entity`
     * empty: the people, of which a fetch reads a hundred thousand, are read from the item store through `key` (the QID
     * asked for, where `id` the entity names may be its redirect target) when needed.
     *
     * @param  list<string>  $qids
     * @param  array<string, array{kind: string, name: string}>  $pack
     * @return array<string, array{entity: array<string, mixed>, name: string, key: string}>
     */
    private function named(array $qids, EntityKind $kind, array $pack, bool $report = true, bool $keepEntity = true): array
    {
        $kept = [];
        foreach ($qids as $qid) {
            $entity = $this->items[$qid] ?? null;
            $packed = ($pack[$qid]['kind'] ?? null) === $kind->value;
            $label = $entity === null ? null : ($kind === EntityKind::Competition ? self::labelOrMul($entity) : WikidataItems::label($entity));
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
                if ($report) {
                    $this->skipped[] = "{$kind->value} {$qid}: {$why}";
                }

                continue;
            }
            $id = $packed ? $qid : (is_string($entity['id'] ?? null) ? $entity['id'] : $qid);
            $kept[$id] ??= [
                'entity' => $keepEntity ? $entity ?? [] : [],
                'key' => $qid,
                'name' => $kind === EntityKind::Competition && $packed ? $pack[$qid]['name'] : ($label ?? $pack[$qid]['name']),
            ];
        }

        return $kept;
    }

    /**
     * Finds the first-team items among the teams (TeamClassifier::parentLinks(): P31 men's association football team,
     * part of P361 or parent organization P749 a club, or a reviewed TeamClassifier::FIRST_TEAMS entry) and sets
     * $firstTeams to the club each stands for. The club must be an item with a football club class
     * (TeamClassifier::isParentClub()) and the only one among the links; a first team that is part of a multi-sports
     * club only (APOEL F.C., part of APOEL Nicosia), of several clubs or of none that is a club stays a club of its own,
     * reported. A women's section or a reserve team is no first team and never gets here. Returns the clubs, so the
     * caller makes them teams of the snapshot.
     *
     * @param  list<string>  $teams
     * @param  list<string>  $packClubs
     * @return list<string>
     */
    private function findFirstTeams(array $teams, array $packClubs): array
    {
        $this->phase('first teams of clubs');
        $links = [];
        foreach (array_unique($teams) as $qid) {
            $team = $this->canonical($qid) ?? $qid;
            $entity = $this->items[$team] ?? null;
            if ($entity === null || in_array($team, $packClubs, true) || isset(TeamClassifier::SECTIONS[$team])) {
                continue;
            }
            if (($parents = TeamClassifier::parentLinks($entity)) !== []) {
                $links[$team] = $parents;
            }
        }
        $this->load(array_merge([], ...array_values($links)));
        // The target of a parent that Wikidata redirects.
        $this->load(array_map(fn (string $parent) => $this->canonical($parent) ?? $parent, array_merge([], ...array_values($links))));

        $clubs = [];
        foreach ($links as $team => $parents) {
            $found = array_values(array_unique(array_filter(
                array_map(fn (string $parent) => $this->canonical($parent) ?? $parent, $parents),
                fn (string $parent) => $parent !== $team && ($this->items[$parent] ?? null) !== null && TeamClassifier::isParentClub($parent, $this->items[$parent]),
            )));
            if (count($found) === 1) {
                $this->firstTeams[$team] = $found[0];
                $clubs[] = $found[0];

                continue;
            }
            $label = WikidataItems::label($this->items[$team] ?? []) ?? 'no English label';
            $this->skipped[] = $found === []
                ? "team {$team} ({$label}): first team that is part of no football club item (P361, P749: ".implode(', ', $parents).'), kept as a club'
                : "team {$team} ({$label}): first team of several clubs (".implode(', ', $found).'), kept as a club';
        }

        return array_values(array_unique($clubs));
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
            if (isset($this->firstTeams[$qid])) {
                $this->skipped[] = "team {$qid} ({$label}): first team of club {$this->firstTeams[$qid]}, its spells, editions and names go to the club";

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
     * One spell per non-deprecated P54 statement whose team is a kept club or a senior national team; a multi-sports
     * club on TeamClassifier::SECTIONS stands for its football club, a first-team item for its club (findFirstTeams()),
     * and a spell that is then the same as another
     * (apart from its statement id) is kept once. A statement at a national team that is no senior team gives no
     * spell and is counted (nonSeniorReport()). league_apps and league_goals are the P1350 and P1351 qualifiers: on a
     * club spell the totals of the league only, on a national team spell caps and international goals.
     *
     * @param  array<string, mixed>  $person
     * @param  array<string, array{entity: array<string, mixed>, name: string}>  $clubs
     * @param  array<string, array{entity: array<string, mixed>, name: string}>  $seniors
     * @return list<array{team: string, start: string|null, end: string|null, loan: bool, league_apps: int|null, league_goals: int|null, ref: string|null, retrieved: string}>
     */
    private function spells(string $qid, array $person, array $clubs, array $seniors): array
    {
        $spells = [];
        $seen = [];
        foreach (WikidataItems::statements($person, self::MEMBER_OF_SPORTS_TEAM) as $statement) {
            $team = $this->canonical(WikidataItems::item($statement));
            $team = TeamClassifier::SECTIONS[$team ?? ''] ?? $team;
            $team = $this->firstTeams[$team ?? ''] ?? $team;
            if ($team !== null && isset($this->nonSenior[$team])) {
                $this->nonSeniorSpells[$team] = ($this->nonSeniorSpells[$team] ?? 0) + 1;

                continue;
            }
            if ($team === null || (! isset($clubs[$team]) && ! isset($seniors[$team]))) {
                continue;
            }
            $loan = false;
            foreach ((array) ($statement['qualifiers'][self::ACQUISITION] ?? []) as $snak) {
                $loan = $loan || (is_array($snak) && WikidataItems::item($snak) === self::LOAN);
            }
            $spell = [
                'team' => $team,
                'start' => $this->date($qid, WikidataItems::qualifierTime($statement, self::START_TIME)),
                'end' => $this->date($qid, WikidataItems::qualifierTime($statement, self::END_TIME)),
                'loan' => $loan,
                'league_apps' => $this->count($qid, $statement, self::APPEARANCES),
                'league_goals' => $this->count($qid, $statement, self::GOALS),
            ];
            $key = json_encode($spell, JSON_THROW_ON_ERROR);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $spells[] = [...$spell, 'ref' => is_string($statement['id'] ?? null) ? $statement['id'] : null, 'retrieved' => $this->today];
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
     * men's national teams that players' P54 reach, of all those, of its men's national teams from the lookup, of all
     * those (a women's team may hold another code: Singapore's SIN and SGP). A code on
     * NON_FIFA_CODES never counts, so a nation whose own code is one falls back to its teams' codes.
     *
     * @param  array<string, mixed>  $nation
     * @param  list<string>  $excluded  the NON_FIFA_CODES left out on the way, set for the report
     * @return list<string>
     */
    private function codes(array $nation, string $qid, array &$excluded = []): array
    {
        $excluded = [];
        $men = fn (array $items): array => array_values(array_filter($items, fn (array $item): bool => TeamClassifier::genderOf($item) === TeamGender::Men));
        $teams = $this->teamsOf[$qid] ?? [];
        $lookup = $this->lookupTeamsOf[$qid] ?? [];

        foreach ([[$nation], $men($teams), $teams, $men($lookup), $lookup] as $items) {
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
            $this->requests++;
            $this->run?->say("{$this->phase}: SPARQL national teams of ".count($batch).' nations ('.count($teamQids).' teams, request '.$this->requests.')');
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
     * The nations among $qids whose P31 is, through P279*, under a root class of CountryClasses: one SPARQL query per
     * LOOKUP_BATCH of them, in the run's saved answers like every other request.
     *
     * @param  list<string>  $qids
     * @return array<string, true>
     */
    private function countries(array $qids): array
    {
        $this->phase('country classes of the nations without a FIFA code');
        $found = [];
        $batches = array_chunk($this->sorted($qids), self::LOOKUP_BATCH);
        foreach ($batches as $i => $batch) {
            $found += CountryClasses::members($this->sparql(CountryClasses::query($batch), ($i + 1).'/'.count($batches).' ('.count($batch).' nations)'));
        }

        return $found;
    }

    /**
     * The nation rows with their FIFA codes and confederations. fifa_code: the one code of codes() (the nation's own
     * P3441, else its P54 national teams', else its lookup teams'; never one on NON_FIFA_CODES); a code two nations
     * claim goes to the one that has a confederation when only one does, else it is dropped from both. confederation: the one confederation of nationConfederations(), else null, reported.
     *
     * A nation that is no pack nation and has no code at all (codes() is empty: no national team of it gives one) stays
     * only when its P31 is under a root class of CountryClasses; the others are left out and reported, and
     * resolveKinds() then removes every reference to them (a person whose only nation it was keeps none). A nation
     * with a code stays whatever its class (Catalonia, Åland, the Shetland Islands), also when the code is dropped
     * because two nations claim it (Tahiti, Chinese Taipei).
     *
     * @param  array<string, array{entity: array<string, mixed>, name: string}>  $nations
     * @param  array<string, array{kind: string, name: string}>  $pack
     * @return array{0: array<string, array{qid: string, name: string, fifa_code: string|null, confederation: string|null}>, 1: list<string>, 2: list<string>}
     */
    private function nationRows(array $nations, array $pack): array
    {
        $codeless = [];
        foreach ($nations as $qid => $nation) {
            if (($pack[$qid]['kind'] ?? null) !== EntityKind::Nation->value && $this->codes($nation['entity'], $qid) === []) {
                $codeless[] = $qid;
            }
        }
        $countries = $this->countries($codeless);
        foreach ($codeless as $qid) {
            if (! isset($countries[$qid])) {
                $this->skipped[] = "nation {$qid} ({$nations[$qid]['name']}): no FIFA code and its P31 is under none of the classes "
                    .implode(', ', array_values(CountryClasses::ROOTS)).', left out';
                unset($nations[$qid]);
            }
        }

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
                $confederated = array_values(array_filter($qids, fn (string $qid): bool => $rows[$qid]['confederation'] !== null));
                $keeper = count($confederated) === 1 ? $confederated[0] : null;
                $report[] = "{$code}: claimed by ".implode(', ', $qids).', '.($keeper === null
                    ? 'dropped from all of them'
                    : "kept for {$keeper}, the only one with a confederation, dropped from the others");
                foreach ($qids as $qid) {
                    if ($qid !== $keeper) {
                        $rows[$qid]['fifa_code'] = null;
                    }
                }
            }
        }

        return [$rows, $report, $unconfederated];
    }

    /**
     * Keeps every QID in one file only: its pack kind, else person, club, national team, stadium, nation, competition.
     * References to an item dropped from a file are removed and reported: a nation not in the nations, a spell or
     * stadium at one not in the clubs and national teams or stadiums, an edition of a competition not in the
     * competitions, a team of an edition or a team name that is no club or national team of the snapshot.
     *
     * @param  array<string, array<array-key, array<string, mixed>>>  $files  people, clubs, stadiums, nations,
     *                                                                        national_teams and competitions by QID,
     *                                                                        editions by QID, team_names in a list
     * @param  array<string, array{kind: string, name: string}>  $pack
     * @return array<string, array<array-key, array<string, mixed>>>
     */
    private function resolveKinds(array $files, array $pack): array
    {
        $kinds = [
            'person' => 'people', 'club' => 'clubs', 'national_team' => 'national_teams', 'stadium' => 'stadiums',
            'nation' => 'nations', 'competition' => 'competitions',
        ];
        $owner = [];
        foreach ($pack as $qid => $entity) {
            $owner[$qid] = $kinds[$entity['kind']];
        }
        foreach (self::KIND_PRIORITY as $kind) {
            foreach (array_keys($files[$kinds[$kind]]) as $qid) {
                $owner[$qid] ??= $kinds[$kind];
            }
        }
        foreach ($kinds as $file) {
            foreach (array_keys($files[$file]) as $qid) {
                if ($owner[$qid] !== $file) {
                    $this->skipped[] = "{$file} {$qid}: also reached as {$owner[$qid]}, kept there";
                    unset($files[$file][$qid]);
                }
            }
        }

        $has = fn (string $file, ?string $qid): bool => $qid !== null && isset($files[$file][$qid]);
        $hasTeam = fn (?string $qid): bool => $has('clubs', $qid) || $has('national_teams', $qid);
        foreach (['people', 'clubs', 'stadiums', 'national_teams', 'competitions'] as $file) {
            foreach ($files[$file] as $qid => $row) {
                if ($row['nation'] !== null && ! $has('nations', $row['nation'])) {
                    $this->skipped[] = "nation {$row['nation']} of {$qid}: not in the nations, left out";
                    $files[$file][$qid]['nation'] = null;
                }
            }
        }
        foreach ($files['people'] as $qid => $row) {
            $files['people'][$qid]['spells'] = array_values(array_filter($row['spells'], fn (array $s) => $hasTeam($s['team'])));
        }
        foreach ($files['clubs'] as $qid => $row) {
            $files['clubs'][$qid]['stadiums'] = array_values(array_filter($row['stadiums'], fn (array $h) => $has('stadiums', $h['stadium'])));
        }
        foreach ($files['editions'] as $qid => $row) {
            if (! $has('competitions', $row['competition'])) {
                $this->skipped[] = "edition {$qid}: its competition {$row['competition']} is not in the competitions, left out";
                unset($files['editions'][$qid]);

                continue;
            }
            $files['editions'][$qid]['teams'] = array_values(array_filter($row['teams'], fn (array $t) => $hasTeam($t['team'])));
            if (is_array($row['winner']) && ! $hasTeam($row['winner']['team'])) {
                $files['editions'][$qid]['winner'] = null;
            }
        }
        $files['team_names'] = array_values(array_filter($files['team_names'], fn (array $row) => $hasTeam($row['team'])));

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
     * @param  array<string, array{entity: array<string, mixed>, name: string, key: string}>  $people
     * @param  array<string, Position|null>  $groups
     * @return list<array{qid: string, label: string|null, count: int}>
     */
    private function unmappedPositions(array $people, array $groups): array
    {
        $counts = [];
        foreach ($people as $person) {
            $values = [];
            foreach (WikidataItems::best($this->entityOf($person), self::POSITION) as $statement) {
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
