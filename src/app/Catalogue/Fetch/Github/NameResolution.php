<?php

namespace App\Catalogue\Fetch\Github;

use App\Catalogue\Fetch\Competitions;
use App\Catalogue\Fetch\SnapshotWriter;
use App\Catalogue\Identity\IdentityResolver;
use App\Catalogue\Identity\Resolution;
use RuntimeException;

/**
 * The identity step of a GitHub fetch: every name a source writes, resolved against the committed Wikidata snapshot
 * (CatalogueData) with IdentityResolver. One instance per fetch, for one source.
 *
 * - Countries: IdentityResolver::resolveNationalTeam() at the match date (the nation's name, a team_names row valid
 *   that day such as West Germany 1954, the team's label or alias). martj42's former names are added with
 *   addTeamNames() once they are resolved, so they resolve the names of that run too.
 * - Clubs: the lists of clubPools() in order, the first in which the name resolves or is ambiguous decides: the
 *   clubs among the P1923 teams of the edition (editions.jsonl by competition QID and season), then the teams of the
 *   other editions of the same season (a Champions League club is the club its domestic league lists that season),
 *   both also with the looser tiers (abbreviations); then the clubs that some men's edition lists at all (so a
 *   women's club of the same name never competes with the men's club where an edition has no team list); then every
 *   other club of the competition's nation in clubs.jsonl (a league: its nation; the Champions League: the country
 *   the name carries, "(ESP)", through the FIFA code in nations.jsonl; else every club).
 * - People: the caller gives the candidate lists to try in order (the squad of the edition, then the people with a
 *   P54 spell at that team that covers the year, candidatesAt()); the first list in which the name resolves or is
 *   ambiguous decides. Candidates are the people of people.jsonl and the newest run's candidates.jsonl.
 * - Overrides (identity-overrides.jsonl) of this source win over everything: by `ref` (a match side is
 *   `<match ref>#home` or `#away`), or, for a club or national team, by the name as the source writes it: ref
 *   `team:<name>`.
 *
 * Counts every resolution by kind and outcome for the report, and knows which candidates were used.
 *
 * @phpstan-import-type PersonRow from IdentityResolver
 */
final class NameResolution
{
    private IdentityResolver $base;

    private IdentityResolver $resolver;

    /** @var array<string, true> */
    private array $refOverrides = [];

    /** @var array<string, string> source team name => QID, from `team:<name>` overrides */
    private array $teamOverrides = [];

    /** @var array<string, array{string, ?string, ?int, list<string>}> name|date => [status, qid, tier, candidates] */
    private array $teamCache = [];

    /** @var array<string, array<string, int>> kind => outcome ("tier1", "ambiguous", "unresolved") => count */
    private array $counts = [];

    /** @var array<string, true> */
    private array $usedPeople = [];

    /** @var array<string, array<string, PersonRow>>|null team QID => qid => person row, built on first use */
    private ?array $peopleByTeam = null;

    /** @var array<string, list<string>> */
    private array $atTeam = [];

    /** @var array<string, string> */
    private array $nationByCode = [];

    /** @var array<string, list<string>> competition QID|season => team QIDs */
    private array $editionTeams = [];

    /** @var array<string, array<string, list<string>>> season => competition QID => team QIDs */
    private array $seasonTeams = [];

    /** @var array<string, true> the clubs some edition lists, in any season */
    private array $editionClubs = [];

    /** @var array<string, array<string, true>> competition QID => the clubs one of its editions lists */
    private array $editionClubsOf = [];

    /** @var array<string, string> nation QID => the QID of its league among Competitions */
    private array $leagueOfNation = [];

    /** @var array<string, list<array{clubs: list<string>, loose: bool}>> */
    private array $poolCache = [];

    /** @var array<string, string> club QID => nation QID */
    private array $clubNation = [];

    /** @var array<string, true> */
    private array $clubSet = [];

    /** @var array<string, list<string>> nation QID => club QIDs */
    private array $clubsByNation = [];

    /** @var array<string, true> */
    private array $committedPeople = [];

    /** @var list<array<string, mixed>> */
    private array $teamNames;

    /**
     * @param  list<array<string, mixed>>  $extraTeamNames  team_names rows (team, name, from, to) that resolve names besides the Wikidata ones
     */
    public function __construct(private readonly string $source, private readonly CatalogueData $data, array $extraTeamNames = [])
    {
        $nameRows = $data->names;
        foreach ($data->clubs as $club) {
            $nameRows[] = ['qid' => $club['qid'], 'names' => [$club['name']]];
            $this->clubSet[(string) $club['qid']] = true;
            if (is_string($club['nation'] ?? null)) {
                $this->clubsByNation[$club['nation']][] = (string) $club['qid'];
                $this->clubNation[(string) $club['qid']] = $club['nation'];
            }
        }
        foreach ($nameRows as $row) {
            if (isset($this->clubSet[$row['qid']])) {
                $plain = array_values(array_filter(array_map(self::withoutClubSuffix(...), $row['names'])));
                if ($plain !== []) {
                    $nameRows[] = ['qid' => $row['qid'], 'names' => $plain];
                }
            }
        }
        foreach ($data->candidates as $candidate) {
            $nameRows[] = ['qid' => $candidate['qid'], 'names' => $candidate['names'] ?? [$candidate['name']]];
        }

        $overrides = [];
        foreach ($data->overrides as $override) {
            if ($override['source'] !== $source) {
                continue;
            }
            $overrides[] = $override;
            if (str_starts_with((string) $override['ref'], 'team:')) {
                $this->teamOverrides[mb_substr((string) $override['ref'], 5)] = (string) $override['qid'];
            } else {
                $this->refOverrides[(string) $override['ref']] = true;
            }
        }

        $this->base = IdentityResolver::fromRows($nameRows, $overrides);
        $this->teamNames = [...$data->teamNames, ...$extraTeamNames];
        $this->buildTeams();

        foreach ($data->nations as $nation) {
            if (is_string($nation['fifa_code'] ?? null)) {
                $this->nationByCode[$nation['fifa_code']] = (string) $nation['qid'];
            }
        }
        foreach ($data->editions as $edition) {
            foreach ($edition['teams'] as $team) {
                $this->editionTeams[$edition['competition'].'|'.$edition['season']][] = (string) $team['team'];
                $this->seasonTeams[$edition['season']][$edition['competition']][] = (string) $team['team'];
                if (isset($this->clubSet[(string) $team['team']])) {
                    $this->editionClubs[(string) $team['team']] = true;
                    $this->editionClubsOf[$edition['competition']][(string) $team['team']] = true;
                }
            }
            $this->editionTeams[$edition['competition'].'|'.$edition['season']] ??= [];
        }
        foreach (Competitions::ALL as $spec) {
            if ($spec['nation'] !== null) {
                $this->leagueOfNation[$spec['nation']] = $spec['qid'];
            }
        }
        foreach ($data->people as $person) {
            $this->committedPeople[(string) $person['qid']] = true;
        }
    }

    /**
     * More team_names rows (martj42's former names) for the names resolved from now on.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function addTeamNames(array $rows): void
    {
        $this->teamNames = [...$this->teamNames, ...$rows];
        $this->buildTeams();
    }

    /**
     * The override rows of this source whose QID is in no people.jsonl, candidates.jsonl, national_teams.jsonl or
     * clubs.jsonl.
     *
     * @return list<string> "ref -> QID"
     */
    public function unknownOverrides(): array
    {
        $known = array_fill_keys(array_column($this->data->nationalTeams, 'qid'), true) + $this->clubSet + $this->committedPeople;
        $bad = [];
        foreach ($this->data->overrides as $override) {
            if ($override['source'] === $this->source && ! isset($known[$override['qid']]) && ! isset($this->data->candidates[$override['qid']])) {
                $bad[] = "{$override['ref']} -> {$override['qid']}";
            }
        }

        return $bad;
    }

    public function nationalTeam(string $ref, string $name, ?string $date): Resolution
    {
        if (! isset($this->refOverrides[$ref])) {
            if (isset($this->teamOverrides[$name])) {
                return $this->record(new Resolution(Resolution::RESOLVED, 'national_team', $this->source, $ref, $name, null, $date, $this->teamOverrides[$name], 0));
            }
            $key = $name."\0".$date;
            if (isset($this->teamCache[$key])) {
                [$status, $qid, $tier, $candidates] = $this->teamCache[$key];

                return $this->record(new Resolution($status, 'national_team', $this->source, $ref, $name, null, $date, $qid, $tier, $candidates));
            }
        }

        $resolution = $this->resolver->resolveNationalTeam($this->source, $ref, $name, $date);
        if (! isset($this->refOverrides[$ref])) {
            $this->teamCache[$name."\0".$date] = [$resolution->status, $resolution->qid, $resolution->tier, $resolution->candidates];
        }

        return $this->record($resolution);
    }

    /**
     * @param  list<array{clubs: list<string>, loose: bool}>  $pools  the club lists to try in order, see clubPools()
     */
    public function club(string $ref, string $name, ?string $date, array $pools): Resolution
    {
        if (! isset($this->refOverrides[$ref]) && isset($this->teamOverrides[$name])) {
            return $this->record(new Resolution(Resolution::RESOLVED, 'club', $this->source, $ref, $name, null, $date, $this->teamOverrides[$name], 0));
        }

        $resolution = null;
        foreach ($pools === [] ? [['clubs' => [], 'loose' => false]] : $pools as $pool) {
            $resolution = $this->resolver->resolveClub($this->source, $ref, $name, $pool['clubs'], $date, $pool['loose']);
            if ($resolution->status !== Resolution::UNRESOLVED) {
                break;
            }
        }

        return $this->record($resolution);
    }

    /**
     * @param  list<list<string>>  $pools  the candidate lists to try in order
     */
    public function person(string $ref, string $name, array $pools, ?string $team, ?string $date): Resolution
    {
        $resolution = null;
        foreach ($pools === [] ? [[]] : $pools as $pool) {
            $resolution = $this->resolver->resolvePerson($this->source, $ref, $name, $pool, $team, $date);
            if ($resolution->status !== Resolution::UNRESOLVED) {
                break;
            }
        }

        return $this->record($resolution);
    }

    /**
     * The people with a spell at `$team` that covers `$year`, born on `$born` when that is a day.
     *
     * @return list<string>
     */
    public function candidatesAt(string $team, int $year, ?string $born = null): array
    {
        $key = "{$team}|{$year}|{$born}";
        if (! isset($this->atTeam[$key])) {
            $this->peopleByTeam ??= $this->indexPeople();
            $this->atTeam[$key] = IdentityResolver::candidatesAtTeam(array_values($this->peopleByTeam[$team] ?? []), $team, $year, $born);
        }

        return $this->atTeam[$key];
    }

    /**
     * The club lists to try for a name of a competition's edition, each without the clubs of the lists before it:
     * 1. the edition's clubs (when editions.jsonl has a team list for it), loose;
     * 2. the clubs of the same season's domestic league edition (a Champions League club carries its country, "(ESP)";
     *    without a country every league's), loose: the club that edition lists, whichever item Wikidata lists;
     * 3. the men's clubs: the clubs that any edition of the league lists (of the country's league for a Champions
     *    League name), then, for a Champions League name, those of any edition of any competition that belong to
     *    the country. Women's sections and department items are in no edition, so they never compete here;
     * 4. every other club of the nation (a league: its nation; the country code of a Champions League name decides,
     *    else every club).
     * A list already tried or empty is left out. "Loose" lets the abbreviation tiers of IdentityResolver::resolveClub()
     * match: not on the last list when it holds every club there is (no nation known). The league's list does not go by the club's nation: Cardiff
     * City and Swansea City (Wales) play in the Premier League, FC Barcelona (Catalonia) in La Liga.
     *
     * @return list<array{clubs: list<string>, loose: bool}>
     */
    public function clubPools(string $competition, string $season, ?string $countryCode): array
    {
        $competitionQid = Competitions::qidOf($competition);
        $nation = Competitions::ALL[$competition]['nation'] ?? ($countryCode === null ? null : ($this->nationByCode[$countryCode] ?? null));
        $key = "{$competition}|{$season}|{$nation}";
        if (isset($this->poolCache[$key])) {
            return $this->poolCache[$key];
        }

        $isLeague = Competitions::ALL[$competition]['nation'] !== null;
        $league = $isLeague ? $competitionQid : ($nation === null ? null : ($this->leagueOfNation[$nation] ?? null));
        $inNation = fn (array $qids): array => $nation === null ? $qids : array_values(array_filter($qids, fn (string $qid): bool => ($this->clubNation[$qid] ?? null) === $nation));
        $clubsOf = fn (?string $edition): array => array_values(array_filter($this->editionTeams[$edition] ?? [], fn (string $team): bool => isset($this->clubSet[$team])));

        $sameSeason = match (true) {
            $isLeague => [],
            $league !== null => $clubsOf("{$league}|{$season}"),
            $nation === null => $this->seasonClubs($season, $competitionQid),
            default => [],
        };
        $lists = [
            [$clubsOf("{$competitionQid}|{$season}"), true],
            [$sameSeason, true],
            [array_keys($league === null ? [] : ($this->editionClubsOf[$league] ?? [])), true],
            [$isLeague ? [] : $inNation(array_keys($this->editionClubs)), true],
            [$nation === null ? array_keys($this->clubSet) : ($this->clubsByNation[$nation] ?? []), $nation !== null],
        ];

        $pools = [];
        $tried = [];
        foreach ($lists as [$qids, $loose]) {
            $qids = IdentityResolver::sortQids(array_values(array_filter(array_map(strval(...), $qids), fn (string $qid): bool => ! isset($tried[$qid]))));
            if ($qids === []) {
                continue;
            }
            $pools[] = ['clubs' => $qids, 'loose' => $loose];
            $tried += array_fill_keys($qids, true);
        }

        return $this->poolCache[$key] = $pools;
    }

    /**
     * The resolutions counted so far, per kind.
     *
     * @return array<string, array<string, int>>
     */
    public function counts(): array
    {
        ksort($this->counts);

        return $this->counts;
    }

    /**
     * The people.jsonl and names.jsonl rows of the candidates a name resolved to that are not committed yet.
     *
     * @return array{people: list<array<string, mixed>>, names: list<array<string, mixed>>}
     */
    public function newPeople(): array
    {
        $people = [];
        $names = [];
        $keys = SnapshotWriter::KEYS['people'];
        foreach (array_keys($this->usedPeople) as $qid) {
            $candidate = $this->data->candidates[$qid] ?? null;
            if ($candidate === null || isset($this->committedPeople[$qid])) {
                continue;
            }
            $people[] = array_combine($keys, array_map(fn (string $key): mixed => $candidate[$key] ?? null, $keys));
            $names[] = ['qid' => $qid, 'names' => $candidate['names'] ?? [$candidate['name']]];
        }

        return ['people' => $people, 'names' => $names];
    }

    /** @throws RuntimeException */
    public function assertOverrides(): void
    {
        $bad = $this->unknownOverrides();
        if ($bad !== []) {
            throw new RuntimeException('identity-overrides.jsonl names a QID that is in no people, candidates, national_teams or clubs file: '.implode('; ', $bad));
        }
    }

    /**
     * A club name without its dotted FC, AFC or CF ("Arsenal F.C." gives "Arsenal", "A.F.C. Wimbledon" gives
     * "Wimbledon"), which NameForms does not drop (norm() turns "F.C." into the tokens "f" and "c"); null when the
     * name has none. Added to the names of a club for resolution only.
     */
    private static function withoutClubSuffix(string $name): ?string
    {
        $affix = '(?:A\.?\s?F\.?\s?C\.?|F\.?\s?C\.?|C\.?\s?F\.?)';
        $plain = preg_replace(['/^'.$affix.'\s+/iu', '/\s+'.$affix.'$/iu'], '', $name) ?? $name;
        $plain = mb_trim($plain);

        return $plain !== $name && mb_strlen($plain) >= 3 ? $plain : null;
    }

    /**
     * The clubs among the teams of the editions of a season but one competition's own.
     *
     * @return list<string>
     */
    private function seasonClubs(string $season, string $exceptCompetition): array
    {
        $found = [];
        foreach ($this->seasonTeams[$season] ?? [] as $competition => $teams) {
            if ($competition !== $exceptCompetition) {
                array_push($found, ...array_filter($teams, fn (string $team): bool => isset($this->clubSet[$team])));
            }
        }

        return $found;
    }

    private function buildTeams(): void
    {
        $nations = [];
        foreach ($this->data->nations as $nation) {
            $nations[(string) $nation['qid']] = (string) $nation['name'];
        }
        $this->resolver = $this->base->withNationalTeams($this->data->nationalTeams, $nations, $this->teamNames);
        $this->teamCache = [];
    }

    /**
     * @return array<string, array<string, PersonRow>>
     */
    private function indexPeople(): array
    {
        $index = [];
        foreach ([...$this->data->people, ...array_diff_key($this->data->candidates, $this->committedPeople)] as $person) {
            foreach ($person['spells'] as $spell) {
                $index[$spell['team']][$person['qid']] = $person;
            }
        }

        return $index;
    }

    private function record(Resolution $resolution): Resolution
    {
        $outcome = $resolution->isResolved() ? 'tier'.$resolution->tier : $resolution->status;
        $this->counts[$resolution->kind][$outcome] = ($this->counts[$resolution->kind][$outcome] ?? 0) + 1;
        if ($resolution->kind === 'person' && $resolution->qid !== null) {
            $this->usedPeople[$resolution->qid] = true;
        }

        return $resolution;
    }
}
