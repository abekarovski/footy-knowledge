# Catalogue snapshot

The catalogue beyond the content pack, as committed files: footballers (Wikidata P106 = Q937857) with at least 30
Wikidata sitelinks and every person with a P54 at a club of a kept league edition, the clubs and senior national
teams of their spells, the clubs' home stadiums, the nations of all of them, the eight competitions of
`App\Catalogue\Fetch\Competitions` with their editions (seasons), winners and teams, dated team names, and the matches,
goals, shootouts and squads of openfootball and martj42, plus every entity of `src/database/content/entities.json`.
`catalogue:fetch --source=<source>` writes the files of one source on a developer machine; `catalogue:sync` (and
`db:seed`, through `CatalogueSeeder`, after `ContentPackSeeder`) loads them into the database on every deploy. Servers
never call a source and `catalogue:sync` makes no HTTP request.

The source research (licences, what each source covers, what was measured, why a source is or is not used) is in
[`docs/research/data-sources.md`](../../../docs/research/data-sources.md).

## Sources and licences

The database stays fully CC0: only sources whose licence allows commercial use and redistribution are imported.
`src/config/catalogue.php` is the allowlist (`wikidata`, `openfootball`, `martj42`, each with its licence and licence
URL, the keys equal the cases of `App\Enums\FactSource`); `catalogue:fetch --source=<any other>` (`football-data`,
`transfermarkt`, ...) exits non-zero with "not an allowed source" before a request is made.

| Source | Licence | Fetched at | Command |
|--------|---------|------------|---------|
| [Wikidata](https://www.wikidata.org/) structured data | CC0 | the live item revisions of the run (no revision ids in the files; `ref` is the statement id) | `catalogue:fetch --source=wikidata` (the default) |
| openfootball/football.json | CC0-1.0 | `e6744429ee395bc86f247348c6184bb08d4eb361` | `catalogue:fetch --source=openfootball` |
| openfootball/england (Football.TXT) | CC0-1.0 | `9ee7a0c351805c99cc334478a9bf04b7d0432fec` | `--source=openfootball` |
| openfootball/worldcup (squads) | CC0-1.0 | `25260b1d629c74ade80b5724b0b7e21cd1104458` | `--source=openfootball` |
| openfootball/worldcup.json (`worldcup-full.json`) | CC0-1.0 | `516d3825c3bd23fdc298c4014e84bde78f2d4965` | `--source=openfootball` |
| openfootball/euro | CC0-1.0 | `88d150a6c8db43925ea327b87e990f653c999b11` | `--source=openfootball` |
| openfootball/champions-league | CC0-1.0 | `abfaeddc2ee3d14f99ecc163c9ddb46cb4d67cef` | `--source=openfootball` |
| martj42/international_results | CC0-1.0 | `ca84241bb3eed854a1956a2fab442fe4daad40dd` | `catalogue:fetch --source=martj42` |

- The pins are `App\Content\Drafting\Datasets::SHAS`; the files of each repository are listed in
  `App\Catalogue\Fetch\GithubFiles` (from the repository trees at those commits). A fact's `ref` holds the full SHA, so
  moving a pin changes every `ref` of that repository: a reviewed change, checked with
  `gh api repos/<repo>/commits/<sha> --jq .sha` and `gh api repos/<repo>/license --jq .license.spdx_id`.
- Verification and identity cross-checks only, never imported: Wikipedia (CC BY-SA), OpenLigaDB (ODbL), Fjelstul World
  Cup DB (CC BY-SA 4.0), engsoccerdata (GPL). A URL of such a source may be the `evidence` of a row in
  `identity-overrides.jsonl`; nothing from it goes into a snapshot file.
- Never used: football-data.co.uk (terms: "private individuals only, NOT commerical"), StatsBomb/hudl open data (no
  distribution, no commercial use), FBref (no tools from scraped data), Transfermarkt (claims copyright; the Wikidata
  P2446 link-out only), worldfootball.net (use=reference), RSSSF (all rights reserved).
- openfootball: one source file per (competition, season), `football.json` when it has the season, else the
  Football.TXT repository; a World Cup season is read from `worldcup-full.json` and its squads from
  `more/<year>_squads.txt` (Euro 2021 and 2024 squads: `<year>--<host>/squads/<team>.txt`); line-ups are not read. A league season still being played at the pin (2026-27) is skipped
  and counted in the report.

## Files

One JSON object per line (JSON Lines, UTF-8, `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`), every key present
in exactly this order (`null` when unknown), each line ending in `\n`. An empty file is a valid empty kind.
`nations`, `stadiums`, `clubs` and `people` are required; every other file is optional (a snapshot without it loads
and syncs as before; a file that is there but empty empties its section). `sitelinks.jsonl` is the exception: it is
no part of the sync (below). `CatalogueSnapshot::load()` checks all of
them in one pass and lists every error at once.

Wikidata (written by `catalogue:fetch --source=wikidata`):

| File | Keys |
|------|------|
| `nations.jsonl` | `qid`, `name`, `fifa_code` (3 letters A to Z, or null), `confederation` (`UEFA`, `CONMEBOL`, `CONCACAF`, `CAF`, `AFC`, `OFC`, or null), `sitelinks` |
| `stadiums.jsonl` | `qid`, `name`, `nation` (QID), `city` (text of at most 100 characters), `capacity`, `opened_year`, `sitelinks` |
| `clubs.jsonl` | `qid`, `name`, `nation`, `city`, `founded_year`, `stadiums`: list of `{stadium, from_year, to_year}`, `sitelinks` |
| `national_teams.jsonl` | `qid`, `name`, `nation` (QID of `nations.jsonl`, or null), `gender` (`men`, `women`), `sitelinks` |
| `competitions.jsonl` | `qid`, `name`, `type` (`App\Enums\CompetitionType`: `league`, `cup`, `continental`, `international`, `award`), `nation` (QID or null), `sitelinks` |
| `editions.jsonl` | `qid`, `competition` (a QID of `competitions.jsonl`), `season`, `start`, `end`, `winner` (`{team, ref}` or null), `teams` (list of `{team, ref}`), `ref`, `retrieved`, `sitelinks` |
| `people.jsonl` | `qid`, `name`, `born`, `nation`, `position`, `spells`: list of `{team, start, end, loan, league_apps, league_goals, ref, retrieved}`, `sitelinks` |
| `team_names.jsonl` | `team`, `name`, `from`, `to`, `ref`, `retrieved` |
| `names.jsonl` | `qid`, `names` (list) |
| `team-name-links.json` | a JSON list (hand-reviewed, read by the fetch) of `{"state", "team", "name"}` |
| `sitelinks.jsonl` | `qid`, `sitelinks` (whole number, 0 or more): see below |

openfootball (`openfootball/`, written by `--source=openfootball`):

| File | Keys |
|------|------|
| `openfootball/matches.jsonl` | `competition` (a key of `Competitions`: `premier_league`, `bundesliga`, `la_liga`, `serie_a`, `ligue_1`, `champions_league`, `world_cup`, `euro`), `season`, `round`, `date`, `home`, `away` (QIDs), `score`, `ht`, `et`, `pens`, `ref`, `retrieved` |
| `openfootball/goals.jsonl` | `match` (the `ref` of the match line), `team`, `scorer` (QID or null), `scorer_name`, `minute`, `stoppage`, `penalty`, `own_goal`, `ref`, `retrieved` |
| `openfootball/squads.jsonl` | `competition`, `season`, `team`, `person` (QID or null), `name`, `shirt`, `born`, `ref`, `retrieved` |

martj42 (`martj42/`, written by `--source=martj42`):

| File | Keys |
|------|------|
| `martj42/matches.jsonl` | `date`, `home`, `away` (QIDs), `score`, `tournament`, `city`, `country`, `neutral`, `ref`, `retrieved` |
| `martj42/goals.jsonl` | `match` (the `ref` of the match line), `team`, `scorer`, `scorer_name`, `minute`, `penalty`, `own_goal`, `ref`, `retrieved` |
| `martj42/shootouts.jsonl` | `match`, `winner`, `first_shooter` (QIDs, the latter null when unknown), `ref`, `retrieved` |
| `martj42/team_names.jsonl` | `team`, `name`, `from`, `to`, `ref`, `retrieved` (from `former_names.csv`, on the team `current` resolves to) |

Review and overrides (`src/database/catalogue/`):

| File | Keys |
|------|------|
| `review.jsonl` | `source`, `ref`, `kind` (`person`, `club`, `national_team`, `match`, `goal`, `winner`), `name`, `team` (QID or null), `date`, `reason`, `candidates` (list of QIDs) |
| `identity-overrides.jsonl` | `source`, `ref`, `qid`, `evidence` (an `https://` URL); written by hand |

Not committed: the raw data of every run, under `src/storage/app/catalogue-runs/<Ymd-His>/<source>/`
(`storage/app/.gitignore` ignores it; nothing raw is ever written under `src/database/catalogue/`):

- `wikidata/`: `answers/` (every answer of Wikidata, one gzip file per request, saved as it arrives:
  `sparql-<sha1 of the query>.json.gz`, `entities-<sha1 of ids, props and languages>.json.gz`; the body as Wikidata sent
  it), `run.json` (the day the run began, the `retrieved` of its facts) and, once the fetch succeeded, `queries.json`
  (the answer file of every SPARQL query), `items.json` (QID to `lastrevid` of every item read) and `candidates.jsonl`
  (the national team player candidates: the `people.jsonl` keys plus `names`).
- `openfootball/` and `martj42/`: the downloaded GitHub files, as `<repository name>/<path>`.

### Rules every file follows

- **Dates and precision.** A date value (`born`, `start`, `end`, `from`, `to`, editions' `start` and `end`, squads'
  `born`) is `"YYYY-MM-DD"`, `"YYYY-MM"` or `"YYYY"` at its source's precision, or null; the precision is the length
  (`App\Enums\DatePrecision`: `day`, `month`, `year`). A year-precision date is never widened to a day: the sync sets
  `<x>_on` only for a full day and stores the precision in `<x>_precision`. A match's `date` is always a full day (a
  match without one is not written, see `undated` below). `retrieved` is `Y-m-d`.
- **`ref`** is the `source_ref` of a fact in the database. Wikidata: the statement id (`Q713750$f6a5e53e-4692-6bca-4b68-d0238ace3c68`);
  two ids joined by one space when a fact comes from two statements (the West Germany name). GitHub files:
  `<repo>@<sha>:<path>#L<line>` for line-based files (CSV, Football.TXT, squads), `<repo>@<sha>:<path>#/<json pointer>`
  for JSON (`openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:2022/worldcup-full.json#/matches/3/goals1/0`),
  always with the full 40-character SHA. A match, goal, squad line or shootout `ref` is unique in its file; a goal's
  `match` is the `ref` of its match line.
- **`retrieved`** is the day the fact was fetched. A fetch that writes a fact equal to the committed one (same key and
  values apart from `retrieved`) keeps the committed `retrieved`, so a fetch over unchanged sources rewrites no byte.
  An edition's `sitelinks` is no part of that comparison (`SnapshotWriter::identity()`): an edition whose count alone
  changed gets the new count and keeps its committed `retrieved`.
- **`sitelinks`** is the last key of every line of the seven Wikidata entity files (`nations`, `stadiums`, `clubs`,
  `people`, `national_teams`, `competitions`, `editions`) and of no other committed file: the item's Wikidata sitelink
  count, a whole number from 0 to 65535, never null (`CatalogueSnapshot` refuses a line without the key or with another
  value, in `catalogue:sync` and its `--dry-run` too). It measures popularity.
- **Sorting.** QID-keyed files (`nations`, `stadiums`, `clubs`, `national_teams`, `competitions`, `editions`, `people`,
  `names`, `sitelinks`) by the QID's number (`Q2` before `Q10`), a QID in one entity file only; the others by their natural key,
  the date first, then the `ref` (`SnapshotWriter::SORT`). A person's `spells` by start year (nulls last), start, end,
  team QID number, loan, apps, goals, ref; a club's `stadiums` by from_year, to_year, stadium QID number; an edition's
  `teams` by team QID number. The same rows always give the same bytes (`LiveCatalogueTest` checks the committed
  files against `SnapshotWriter::encode()`).
- `name`: 1 to 150 characters, the English Wikidata label (else the `mul` label, for the competitions only: Serie A
  Q15804 has no `en` label), at most 150 characters after `TextNormalizer::norm()` (`CatalogueSnapshot::NAME_NORM_MAX`,
  the length of `entity_aliases.alias_norm`; "ß" becomes "ss", "æ" "ae").
- Every `nation`, `stadium`, `club`, `team` and an edition's `competition` points at a QID of the matching file; a
  team is a QID of `clubs.jsonl` or `national_teams.jsonl`. (In the openfootball files `competition` is a key of
  `Competitions`, not a QID.) A reference to a file that is not there is an unknown reference.
- `position`: `goalkeeper`, `defender`, `midfielder`, `forward` (`App\Enums\Position`) or null.
- `confederation`: `App\Enums\Confederation`, stored in `nations.confederation`.
- `loan`: true when the spell's P1642 (acquisition transaction) is Q2914547 (loan).
- `league_apps` and `league_goals` (whole numbers 0 to 65535 or null): the P1350 and P1351 qualifiers of the P54
  statement. **League only**: on a club spell they are the totals in the league the club played in; on a national team
  spell they are the caps and international goals as Wikidata stores them. Nothing else is written to them, and the
  fetch report says so.
- No transfer fee or market value anywhere.

### Wikidata files

- `editions.jsonl`: one line per kept edition (below). `season` is `"YYYY"` when start and end fall in one year, else
  `"YYYY-YY"` (`App\Catalogue\Season`). `start` and `end` are its P580/P582 (else P585) at precision. An item with a
  start and no end or point in time (the 2025-26 La Liga item Q134006053 has only P580 2025-08-15) reads as the calendar
  year of its start from the dates alone; when its English label begins with the split season that starts in that year
  ("2025–26 La Liga"), the season is that one and `end` is null. `winner` is its
  P1346 team when exactly one is a kept club or senior national team (several different winners give none; Euro 2004
  lists two), with the statement id. `teams` are its P1923 teams that are kept clubs or senior national teams, each
  with the statement id, and `ref` is the P3450 statement id of the edition item. The 2022 World Cup lists only 4 of
  its 32 teams on the item itself: the others come from the group items of its P527 (`Competitions::GROUP_EDITIONS`),
  with the group's statement id. Euro 2024 lists no teams on Wikidata: it gets none (its winner only). A competition
  has one edition per season: where several items carry the same competition and season (Wikidata puts P3450 La Liga
  on the 2014-15 Segunda División, and Serie A on both 1921-22 championships), the one that lists teams is kept when it
  is the only one, else none is, and each is listed in the report ("fails rule 4": `EditionDuplicates`).
- `team_names.jsonl`: every P1448 (official name) of a kept club or senior national team that has a P580 or P582, with
  the statement id as `ref`, plus one row per `team-name-links.json` entry. West Germany: Wikidata dates the name
  nowhere on the team item (Q43310 has one P1448 without qualifiers and `former_names.csv` has no Germany row), so the
  entry `{"state": "Q713750", "team": "Q43310", "name": "West Germany"}` takes its range from the state item's P571
  (1949-05-23) and P576 (1990-10-03) and its `ref` is those two statement ids joined by a space. A link whose team is
  not kept or whose state has neither date is skipped and listed in the report. A link whose state is the team itself
  dates the team's own name by its own P571 and P576: `{"state": "Q1516237", "team": "Q1516237", "name": "Ireland"}`
  gives the IFA team its years as "Ireland", and `Q163547` the FAI team's.
- `names.jsonl`: the names a source's spelling is matched against: the snapshot name first, then the English aliases,
  each once, for every written person, national team and club (an English alias of more than 150 characters, such as
  one pasted from a page, is left out). The row of a men's national team that is the only men's senior team of its
  nation also carries the nation's label and English aliases ("Republic of Malta", "Malta"). Resolution only:
  `entity_aliases` and answer matching are unchanged.
- `sitelinks.jsonl`: the popularity signal of the generated Quickfire difficulty: the number of Wikimedia pages an item
  is linked to (`wikibase:sitelinks` of the query service, Wikidata structured data, CC0), one line per item of the
  seven entity files and of the content pack's `entities.json`. An item Wikidata gives no count (merged or deleted
  since the entity files were written) has no line; the fetch counts those in its report. `catalogue:sync` neither
  loads nor fingerprints the file (it is no file of `CatalogueSnapshot`), so a new count alone syncs nothing. Counts
  drift as Wikipedia pages come and go: a later fetch rewrites most lines. The persons the openfootball and martj42
  fetches add to `people.jsonl` after a Wikidata run get their count from the next Wikidata run or
  `--sitelinks-only`. Committed from a `--sitelinks-only` run of 2026-12-04: 98,802 lines,
  3,299,777 bytes, no item without a count, 989 queries in 52 minutes.
- `people.jsonl` holds the 30-sitelink set, every person of the content pack, every person with a P54 at a club of a
  kept league edition (`Competitions::ALL[...]['members']`: the five leagues; not the Champions League), and the
  national team player candidates that a committed `openfootball/` or `martj42/` file references (`scorer`, `person`).
  The other candidates (people with a P54 at a national team of a kept World Cup or Euro edition) stay in the run's
  `candidates.jsonl`; the GitHub fetches add the ones a name resolves to to `people.jsonl` and `names.jsonl`. So
  `--source=wikidata`, `--source=openfootball`, `--source=martj42`, run twice in this order, changes no byte the second
  time.
- A national team is in `national_teams.jsonl` only when it is a senior team: its P31 is a national team class
  (`TeamClassifier::NATIONAL_CLASSES`) and its P2094 (competition class) is "men's association football" Q31930761
  (gender `men`) or "women's association football" Q606060 (`women`). Youth teams share the P31 classes and have
  another P2094 (Italy under-21 Q922698 has Q44417630): their P54 statements give no spell and are counted in the
  report. Two senior teams have no P2094 on Wikidata and are on `TeamClassifier::SENIOR_WITHOUT_COMPETITION_CLASS`
  (reviewed 2026-12-02): Guam men's (Q270203, men) and Somalia women's (Q136684236, women). `nation` is the team's
  nation when that nation has a FIFA code, else null (Padania, Darfur and other sides whose country for sport is not a
  nation of the snapshot).
- Only the properties the fetcher names are read: P54 (with P580, P582, P1642, P1350, P1351), P569, P413, P27, P1532,
  P115, P571, P576, P159, P131, P17, P3441, P463, P127, P2094, P1448, P3450, P1923, P1346, P527, P585 and the label, alias and
  sitelink data of the items.

### openfootball and martj42 files

- A match is written when its date is a full day, both teams resolve and its key (date, home, away) is new in the
  file. Otherwise it is not written and has a line in `review.jsonl`. The goals and shootout of a match that is not
  written are not written either.
- openfootball dates, source errors: a `football.json` match dated more than 200 days before the latest date the file
  has had so far is moved one year on when the season has that year (`FootballJsonReader`; the fetch report lists the
  file, the count and the old and new dates). The 2019-20 Premier League file (`2019-20/en.1.json`, matches 314 to 379,
  Matchday 32 to 38) dates the 66 matches of the restart after the COVID-19 stop 2019-07-01 to 2019-07-26; they were
  played from 2020-07-01 (checked: Matchday 31 of the file is 2020-06-30, the next day). `FootballTxtReader` gives a
  date without a year the first year of the season until a date falls before the day the season began, the last year
  from then on (the 2019-20 Champions League final tournament is August 2020). `catalogue:sync` refuses an
  openfootball match dated outside the years of its season.
- `score`, `ht`, `et`, `pens` are `[home, away]` or null. openfootball: `score` is the score after 90 minutes, `et` the
  score after extra time, `pens` the shootout; `score` is null only when the file gives just the score after extra
  time (then `et` is set; old Football.TXT files and some `worldcup-full.json` matches). martj42: `score` is the score
  after extra time and before the shootout (the repository's README says so).
- `goals`: `team` is the benefiting team (an own goal sits on the team that gets the goal; its `scorer` plays for the
  other side). `minute` is the base minute (before the `+`), `stoppage` the part after the `+` or null (martj42 has no
  added time: its `45` is openfootball's `45+1`). `scorer` is the resolved person or null, `scorer_name` the name as
  the source writes it. A martj42 goal with no scorer name ("NA") is not written. A martj42 match with a score above 0
  and no row in `goalscorers.csv` (friendlies: 0 of 16,720 have scorers) is written without goals and counted.
- `openfootball/squads.jsonl`: a squad line with `person` null is written and has a review line; the sync does not
  load it into `squads`. Managers are left out and counted.
- martj42 teams with no Wikidata national team item (the CONIFA sides, for example) give no match: they are on
  `review.jsonl`. A side with a senior national team item but no FIFA code (Padania, Darfur) is written when both team
  names resolve to such an item through its English label, an alias or an override.
- `former_names.csv`: each row whose `current` name resolves to a men's national team becomes a row in
  `martj42/team_names.jsonl` on that team, and the former name resolves to it on the days of its range for the rest of
  the run.

## Where each Wikidata value comes from

`App\Catalogue\Fetch\CatalogueFetcher`:

- `sitelinks` (all seven entity files and the run's `candidates.jsonl`) and `sitelinks.jsonl`: the item's
  `wikibase:sitelinks`, asked once the items of the files are known, for the items of the seven entity files, the
  candidates and the pack's entities together: one SPARQL query per 100 QIDs, never a second run for the second output
  (`CatalogueFetcher::LOOKUP_BATCH`, `App\Catalogue\Fetch\SitelinkCounts`, phase `sitelinks` of the progress lines). The
  entity lines take the count, and 0 for an item the answers lack, listed under Skipped (`sitelinks of <QID>: not
  returned, written as 0`); `sitelinks.jsonl` gets a row only for an item with a count. A candidate the GitHub fetches
  add to `people.jsonl` brings the count of `candidates.jsonl`. The committed `sitelinks.jsonl` (a `--sitelinks-only`
  run of 2026-12-04) and the `sitelinks` keys of the entity files (the refresh of #86) come from different fetch dates,
  so a QID's two counts can differ until the next `catalogue:fetch --source=wikidata`.
- person `nation`: P1532 (country for sport; of several, the only one without an end time), else a single P27
  (citizenship), else null; a nation QID that Wikidata redirects (merged items) stands for its target. `born`: the
  first best P569. `position`: the first best P413 that maps to a group (`PositionResolver`: P279 up to three
  levels, or its reviewed override table; winger Q1369558, winger Q11681748 and inverted winger Q21707087 are
  midfielders by the owner's decision on issue #19, and so are right winger Q114358150 and left winger Q114358158,
  whose walk reaches Q11681748, on `PositionResolver::WALK_OVERRIDES`, one level before forward). `spells`: every
  non-deprecated P54 statement whose team is a kept club or a senior national team, with P580, P582, P1642, P1350 and
  P1351 and its statement id as `ref`.
- teams of P54: `TeamClassifier` sorts them by P31 into clubs (men's and women's), national teams (their FIFA codes go
  to the nation, the target of a redirected nation QID; a senior one (see Wikidata files) is a `national_teams.jsonl`
  row and its P54 statements are spells, a youth team's are not; never a nation by themselves), excluded teams
  (youth, under-N, Olympic, reserve, B, academy, futsal, beach, and the reviewed `EXCLUDED_TEAMS` list) and unknown
  ones (left out and reported). A team whose P31 classes are all generic (`GENERIC_CLASSES`: sports club,
  multi-sports club, association football team, sports team, football club, professional sports team, nonprofit
  organization) is a club when its P641 (sport) is association football (men's, women's or either): Boca Juniors and
  San Lorenzo are only "sports club". A multi-sports club on the reviewed `SECTIONS` list (A.E.K., Legia Warsaw,
  Valur...) stands for its separate football club item: its spells go to that club, and a spell that then repeats
  another one is kept once.
- first-team items: Wikidata has an item per club and, for most German clubs and a few others, a second one for its
  first men's team (P31 men's association football team Q103229495, description "first men's team of FC Bayern
  München", Q97905919), part of the club (P361, or P749 for Mainz) and listed in the editions' P1923 beside it or
  instead of it. Such an item is no club of the snapshot: `TeamClassifier::parentLinks()` finds the club (a club that is
  no multi-sports club and no women's team, `isParentClub()`, the only one among the links) and the fetch makes it the team of
  every spell, edition team and winner (the club's own statement id stays when both are listed), and adds the
  item's label and English aliases to the club's `names.jsonl` row, so "FC Bayern München" resolves to FC Bayern
  Munich. The first team's members are still asked for, so the people set does not change. Two first teams
  without any link are on the reviewed `FIRST_TEAMS` list (Q97905916 FC Augsburg, Q97927360 1. FC Union Berlin).
  Not mapped, and still clubs of their own: a first team whose only parent is a multi-sports club (APOEL F.C. of
  APOEL Nicosia), a women's section (P31 women's association football team or club: FC Bayern Munich Women
  Q540384, A.C. Milan Q55602896, Inter Women Q3626866, A.S. Roma Women Q56084793, SS Lazio CF Q3963707, OL Lyonnes
  Q1276685, Sevilla FC Q5647276), which is in no men's edition's team list, and the football item of a general
  sports club (AIK Fotboll of AIK, Fenerbahçe Istanbul of Fenerbahçe SK). A reserve team that Wikidata also types
  as a men's first team (Q17521353 Arminia Bielefeld II, Q18127493, Q28065693, Q51804971) is on `EXCLUDED_TEAMS`.
  A dated official name (P1448) of a mapped first team is not carried over (none has one).
- club and stadium `nation`: the first nation of a person or the pack with a FIFA code that the P131 (located in)
  chain reaches within eight levels, starting from the club's P159 (headquarters location; without one, the places of
  its home venues) or the stadium's P131; else the first best P17. A P131 or P159 statement on
  `CatalogueFetcher::WRONG_STATEMENTS` (a place in another country, reviewed) is left out as if
  Wikidata did not hold it, for the walk and the city alike. That gives clubs and stadiums in the United Kingdom
  England, Scotland, Wales or Northern Ireland: their P17 is the United Kingdom, and P1532 on a club is the country of
  its league (England for Cardiff City). A nation without a FIFA code (Catalonia, the Basque Country) never stops the
  walk. When the nation found is not kept in the nations (no English label, quarantined, or the QID kept as another
  kind), the first best P17 that is kept is taken instead (reported), else the nation is null.
- club `city`: the English label of the first best P159; `founded_year`: P571; `stadiums`: every non-deprecated P115
  with the years of P580 and P582. Stadium `city`: label of the first best P131; `capacity`: P1083 (of several, the
  one with the latest P585); `opened_year`: P1619.
- nations: those of the people, clubs and stadiums, plus the pack's. A nation's national teams are the national
  teams of the players' P54 that name it (`TeamClassifier::nationOf()`); a nation whose P54 national teams give no
  FIFA code (none off `NON_FIFA_CODES`) or no confederation, none at all included, also gets the teams of the
  national-team lookup (`CatalogueFetcher::nationalTeamQuery()`, one SPARQL query per 100 nations): the items of a
  national team class (`TeamClassifier::NATIONAL_CLASSES`) whose P1532 (country for sport) or P17 (country) is the
  nation, kept when `TeamClassifier` makes them a national team and `nationOf()` gives that nation (the Zanzibar
  team, P17 Tanzania and P1532 Zanzibar, is not Tanzania's). Every item of a national team class that has a P3441 FIFA
  code is listed once more (`CatalogueFetcher::fifaNationalTeamsQuery()`, one SPARQL query) and goes through the same
  senior test: that adds the senior teams of FIFA members no kept player's P54 reaches (Singapore, Lesotho, Mongolia and
  about sixty more nations), with their nations. The lookup teams only fill in what the P54 teams lack:
  a code when they give none, a confederation when they give none. The lookup runs before clubs and stadiums are
  placed, so Malta, Bahrain and the other nations it gives a code stop the P131 walk.
- `fifa_code`: the first of these that gives a code: the nation's own P3441, the P3441 of its P54 men's national teams,
  of all its P54 national teams, of its lookup men's teams, of all its lookup teams (on Wikidata the codes sit on the
  national-team items; a women's team may hold another code than the men's: Singapore SIN and SGP). A code on
  `CatalogueFetcher::NON_FIFA_CODES` (GBR, NCY, MCO: no FIFA member; owner decision on issue #19) never counts, so a
  nation whose own code is one falls back to its teams' codes. Several codes give none. A code two nations claim stays
  with the one that has a confederation when only one of them has (Russia and the Russian Empire, Algeria and the
  Algerian team's own item), else it is dropped from both (Taiwan and Chinese Taipei).
- `confederation`: the confederation (`CatalogueFetcher::CONFEDERATIONS`: UEFA Q35572, CONMEBOL Q58733, CONCACAF
  Q160549, CAF Q168360, AFC Q83276, OFC Q180344; FIFA Q253414 is not one) that the non-deprecated P463 (member of)
  statements of any rank without a P582 (end time) of the nation's P54 national teams (else its lookup teams) or of
  their best P127 (owned by) owners, the national associations, point at: England's team Q47762 is owned by The
  Football Association Q9500, a member of UEFA. A preferred P463 (FIFA, say) does not hide a normal-rank
  confederation membership. Only 5 men's UEFA teams carry P463 themselves (2026-11-29). An ended membership does not
  count (Football Australia's OFC membership ended in 2006). A nation whose teams give none or several is null and
  listed in the report under "No confederation". Dissolved nations keep what Wikidata gives (owner decision on issue
  #19).

## Identity resolution

Every team and person name that openfootball or martj42 writes resolves to a Wikidata QID, or the fact goes on
`review.jsonl`. A name is never guessed, and an ambiguous or unresolved name is never written as a person, club or team
(a goal keeps `scorer_name` with `scorer` null). The resolution runs inside the GitHub fetches on a developer machine
(`App\Catalogue\Identity\IdentityResolver`, `NameResolution`); the committed files carry QIDs, so servers never resolve.

- **Candidates.** Clubs, in this order, the first list in which the name resolves or is ambiguous decides
  (`NameResolution::clubPools()`): the clubs among the P1923 teams of the edition (`editions.jsonl`); the clubs of the
  same season's domestic league edition (a Champions League name carries its country, "(ESP)": that country's league);
  the clubs that any edition of that league lists (for a Champions League name without a league, the clubs of the
  country that any edition lists); every other club of the competition's nation (the Champions League: the nation of
  the "(ESP)" suffix, else every club). The league's lists do not go by the club's nation: Cardiff City and Swansea
  City play in the Premier League, FC Barcelona (Catalonia) in La Liga. A women's section is in no edition's team list of a men's competition, so it never competes with the
  men's club of the same name where an edition has no team list. A first-team item (Q97905919 FC Bayern München)
  is no club of the snapshot: its club has its names. National teams: men's senior teams, by the names of
  `names.jsonl` and `team_names.jsonl` (below). People: for a squad line the people with a P54 at the resolved national
  team (with a birth date at day precision, the person's `born` must equal it); for a goal, the edition's resolved squad
  of that team (the opponent's for an own goal), then the people with a spell at the team that covers the match year (a
  null start or end is open on that side).
- **National team names.** A team's own names (label and aliases of its `names.jsonl` row, and its `team_names` rows)
  come first (rank 1), the label and English aliases of its nation (`nations.jsonl`, `names.jsonl`) second (rank 2:
  "Algeria" is the team Q228 before it is the nation's other teams). Every form is also tried without a trailing
  "national (football|soccer) team" phrase, without a trailing parenthetical and without a leading "the" or "Republic
  of" (`NameForms::countryForms()`): "USA men's national soccer team" is "USA", "Republic of Ireland" is "Ireland". A
  `team_names` row with a range replaces the team's undated own forms of that name: Ireland is the Republic of Ireland
  team (Q1516237) in the years its own "Ireland" row covers and the team of the island (Q163547) in the years of its
  own row; the entries of `team-name-links.json` give those ranges (below). The names of a national team's `names.jsonl` row carry its nation's
  label and English aliases only when it is the only men's senior team of that nation. When several teams list the
  name among their own, the one whose nation's label or alias is that name wins when exactly one does ("Russia" is an
  alias of the Russian Empire team and the nation of the Russian men's team); otherwise the name is ambiguous.
- **Tiers**, each on `TextNormalizer::norm()` of both sides. People: 1 exact match against `names.jsonl`; 2 squashed
  (spaces removed, then `ue`, `oe`, `ae` folded to `u`, `o`, `a`: Guendogan = Gündoğan, Alshehri = Al-Shehri, "CHO
  Guesung" = "Cho Gue-sung"); 3 the source's tokens are a subset of the candidate's tokens. Clubs: 1 exact, 2 squashed,
  3 squashed without a leading or trailing `FC`, `AFC` or `CF` token ("Arsenal FC" and "Arsenal" meet there), and in all
  lists but the last (every club of a nation): 4 every token of the source but the legal forms (`FC`, `FK`, `SK`, `AC`, `AS`, `SS`, `PFC`, `SD`, ...:
  `NameForms::CLUB_FORMS`) is a token of a name of the club or a
  prefix of one of at least three characters, "Utd" being "United" ("Bor. Mönchengladbach", "Girondins Bordeaux"... as "Borussia
  Mönchengladbach", "FC Girondins de Bordeaux"); 5 the source holds every token of a name of the club but the legal forms ("Stade Rennais FC 1901", "FC St. Pauli
  1910"; a name that is one token under four characters never matches, nor one that is one token which is a word of
  the names of more than three QIDs: "Maccabi Haifa" is not "Maccabi Tel Aviv").
  Countries: 1 exact, 2 squashed. At each tier one candidate resolves the name, several make it ambiguous, none passes
  it to the next tier; after the last tier the name is unresolved (`App\Catalogue\Identity\NameForms`).
- **Overrides** (`identity-overrides.jsonl`) win over everything, by `source` and `ref`: the `ref` of a goal, a squad
  line or a former-names row; `<match ref>#home` or `<match ref>#away` for one side of a match; `<squad line ref>#team` for the
  team of a squad block; `team:<name>` for a club or country name as the source writes it, for every match.

### `review.jsonl`

One line per name or fact a person has to look at. Each fetch rewrites only its own `source`'s lines; the lines of the
other sources stay as committed. A `ref`, `kind` and `reason` come once per source.

| `reason` | Meaning |
|----------|---------|
| `unresolved` | No candidate matched at any tier (`kind` `person`, `club` or `national_team`). A match side that does not resolve has its own line with `ref` `<match ref>#home` or `#away` and `kind` `club` or `national_team`, next to the match's `unresolved_team` line. |
| `ambiguous` | Several candidates matched at the first tier that matched; `candidates` lists their QIDs. |
| `unresolved_team` | A match is not written because a team did not resolve (`kind` `match`, `name` "Home v Away"; an ambiguous side also gets its own line with `ref` `<match ref>#home` or `#away`, which an override can name), or a martj42 goal's team is neither side of its match (`kind` `goal`). |
| `duplicate` | A second match with the same date, home and away in one source: not written. |
| `undated` | An openfootball match without a day-precision date (Euro 1984 and 1992 group matches): not written. |
| `unreadable` | A line the reader cannot read (`kind` `match` or `person`), or a martj42 goal without a scorer name (`kind` `goal`). |
| `conflicting` | The two sources disagree on a match, a goal or a shootout (`kind` `match` or `goal`); written by the martj42 fetch, which always sees both. The `winner` kind of the format is for a season winner that Wikidata and openfootball disagree on. |

`team` is the QID of the team the name played for, `date` the match date, `candidates` the QIDs that matched.

### Adding an override

1. Pick the line on `review.jsonl`; its `ref` is the `ref` of the override (for a country: the line's `ref` of a side
   as above, or `team:<name>` to fix the name everywhere).
2. Find the QID and the evidence: an `https://` URL of the page that settles it. Wikipedia and Fjelstul are allowed as
   evidence only; nothing is imported from them.
3. Append `{"source": "openfootball", "ref": "...", "qid": "Q...", "evidence": "https://..."}` to
   `identity-overrides.jsonl` (keys in this order, one line per override) in a reviewed pull request. The QID has to be
   in `people.jsonl`, the newest wikidata run's `candidates.jsonl`, `national_teams.jsonl` or `clubs.jsonl`: the fetch
   refuses an override of another QID, and `catalogue:sync` refuses one that is in no snapshot entity file. A person who is in
   none of them is brought in first: widen what the Wikidata fetch pulls, then rerun it.
4. Rerun that source's fetch and look at the diff.

## Confirmation

A fact is **confirmed** when two independent sources agree on it, **single** when only one gives it, **conflicting**
when they disagree. A conflict is never written as confirmed: it is written with the primary source's values and both
refs. The sync writes `confirmation`, `source`/`source_ref`/`retrieved_at` and, for a confirmed or conflicting fact,
`second_source`/`second_source_ref`/`second_retrieved_at` (`App\Catalogue\Reconciler`, `App\Enums\Confirmation`):

- International matches, goals and shootouts: openfootball (World Cup, Euro) with martj42. Matches pair on (date, home,
  away), also with the sides swapped (the score is flipped for the comparison); the score is openfootball's `et`, else
  its `score`, against martj42's `score`. Goals pair within a paired match on (team, scorer QID, minute before the
  `+`, penalty, own goal); a goal with no scorer on either side is never confirmed. Goals left over pair on (team,
  scorer) whatever the minute: confirmed when the minute agrees with the other's after adding the stoppage time
  ("90+3" and 93) and the flags match, else `conflicting` (listed on `review.jsonl`); then on (team, minute) with another
  scorer; and a goal with no scorer on one side pairs with the other's in minute order, as `single`, when both
  sources have as many goals left for the team. So one goal is never two facts. Shootouts pair on the winner. The
  primary source is openfootball for a pair and martj42 for other internationals.
- Season winners (`honours`): Wikidata's P1346 with the winner openfootball gives (the first team of a complete league
  table, or the winner of the match of round "Final" in any other competition).
- Edition teams: Wikidata's P1923 with the teams that play an openfootball match or are in an openfootball squad of
  the edition. Team names: a name Wikidata and martj42 both give with the same range.
- League and Champions League matches, spells, editions, squads and every other fact: `single` from their source.

The fetch and the sync print the counts per kind of fact (matches, goals, shootouts, honours).

## Reference checks

Run by the GitHub fetches before they write a file. A failed check prints its lines, exits non-zero and **writes no
file**. The sync reports them but never fails on them.

- **2015-16 Premier League table** (openfootball fetch), recomputed from the match rows of `2015-16/en.1.json` by the
  source's team names: Leicester City 81, Arsenal FC 71, Tottenham Hotspur 70, Aston Villa 17. The report prints the four
  values. A failure means the pinned file or the reader changed.
- **World Cup 2022** (both fetches, when the other source's matches are committed; otherwise the report says "World Cup
  2022 check skipped"): 172 goals in openfootball and 172 in martj42 (its goals of the "FIFA World Cup" matches of
  2022), and every goal is either paired to the same person QID in both sources or on `review.jsonl`. A goal on the
  review list never fails it; a failure names the goals that are neither (`not paired and not on the review list: <ref>`)
  or the count that is not 172. `catalogue:sync` prints the same lines when the snapshot holds the 64 matches of the
  tournament.

## What the sync loads

`catalogue:sync` (`App\Catalogue\CatalogueSync`) reads the files only, in one transaction, and writes only what differs,
through `App\Catalogue\EntityWriter` (a second run with unchanged files sends no write). The order follows the foreign
keys: nations, stadiums, clubs with their home stadiums, national teams, competitions, editions, people with their
player spells, then team names, the teams, squads and winners of the editions, and matches with their goals and
shootouts. A section whose files are not in the snapshot is not touched.

The sync streams the files. `CatalogueSnapshot::load()` checks every line once and keeps none (only the QIDs and match
refs it needs while it reads); the sync walks `people.jsonl` and `clubs.jsonl` in chunks of 1,000 lines, and reads the
two match files once to index them by year (`App\Catalogue\FactIndex`), then reconciles, compares and writes the
matches, goals and shootouts one year at a time (a match pairs only with another of its own date, a goal with its
match). One transaction still covers everything. The writer calls inside it are nested transactions (savepoints), and
Laravel's transactions manager copies its list of them on each one, which made a full sync slower and slower (0.1 ms
for the first 5,000 nested transactions, 3.8 ms for the 40,000th); the sync leaves that manager out while it runs when it
opens the outermost transaction. A caller that already has a transaction open (a test, an outer `DB::transaction()`)
keeps the manager, which holds that transaction's records and after-commit callbacks: the sync then runs with it, slower.
So nothing inside the sync may register an after-commit callback (`DB::afterCommit()`, a `ShouldDispatchAfterCommit` or
`ShouldBroadcast` event, a queued job): it would run at once or be lost. The sync dispatches none, and
`CatalogueSyncSkipTest` asserts that for a sync, a dry run and a failed run.

**Unchanged snapshot.** `catalogue:sync` and `db:seed` (`CatalogueSeeder`) compute `App\Catalogue\SyncFingerprint`
first: one SHA-256 of the snapshot files, the content pack's `entities.json` (it owns names and kinds the sync
checks) and the sync code: every PHP file under `src/app/Catalogue/` at any depth (`Fetch/`, `Identity/`, `Checks/`
too), `src/config/catalogue.php`, every class under `src/app/` they use outside `Catalogue/` (models, enums, `App\Support`,
`App\Content`, ...: found by `use App\...;` lines including grouped and aliased imports, fully qualified `\App\...`
names and the classes of their own namespace, followed through the classes found) and every migration in `src/database/migrations/`,
0.2 s for the 140 MB. A change to any of them makes the next deploy sync again. A real sync
writes it to `catalogue_fingerprints` in its own transaction, unless it is the newest row already. A run whose
fingerprint is the newest row is skipped with one line (`Catalogue snapshot ... unchanged since the last sync
(fingerprint <sha>): skipped.`) before any file is parsed and without a query besides the lookup; `catalogue:sync
--force` syncs regardless (it writes nothing when the database is in line). `--dry-run` never skips and never records.
A skip does not resolve scopes: `content:sync` resolves them after a content change and `ScopeSeeder` runs on every
`db:seed`. A database that was changed by hand is not noticed by a skip: use `--force`.

- `sitelinks` goes to `entities.sitelinks` for every entity of the seven entity files, pack entities included; a
  changed count alone updates the entity. An entity that is in no snapshot file keeps what it has (null when it never
  had a count). The generated Connections and Step by Step puzzles take an entity's popularity from this column, not
  from `sitelinks.jsonl`.
- Editions are entities (`EntityKind::Edition`), named "<season> <competition name>" (the pack's name for a pack
  competition); `honours` get the season winner and `edition_teams` the teams of the edition: a team is in an edition
  when Wikidata lists it (P1923), plays one of its openfootball matches or is in its openfootball squads. A complete
  league season (every team played `2 * (teams - 1)` matches) also gives the table (played to points) and the position:
  ranked by points, then by the league's own tie-break (`ReferenceChecks::tieBreakOf()`): La Liga and Serie A by the
  head-to-head matches of the teams level on points (their points, then their goal difference), then overall goal
  difference, then goals scored; every other league by overall goal difference, then goals scored. A position (and the
  season winner) stays empty only for teams that nothing separates, and for Serie A teams level on points for first
  or 17th place from 2022-23 (a play-off match decides, which is not in the data). A winner that differs from
  Wikidata's is not overwritten: the honour keeps Wikidata's team with `conflicting`, and the count is in the
  confirmations. Point deductions are not applied (see Known gaps). An edition that a stored row of the same
  name already has without a QID takes the QID and keeps the aliases the row has.
- `squads` get the openfootball squad lines that have a `person`.
- `matches`: `home_score` and `away_score` are the score after extra time when there was one (openfootball's `et`, else
  its `score`; martj42's `score`), `home_et`/`away_et` only openfootball's `et`, `home_ht`/`home_pens` likewise. A
  paired international match takes the round and edition from openfootball and `tournament`, `city`, `country` and
  `neutral` from martj42. A match that is no longer in the snapshot is deleted with its goals and shootout, but only
  when one of its sources (`source`, `second_source`) has its files in the snapshot: a snapshot with only the
  openfootball files leaves the matches only martj42 gave (and their goals and shootouts) alone, and the other way
  round. A match both sources gave is rewritten from the one that is there (single, the second source dropped).
  An openfootball match whose competition and season have no edition in `editions.jsonl` is written with
  `edition_id` null and counted: the sync prints `matches without an edition: <competition> <season>: <n>, ...`.
- A fact's team is a club or a national team (`team_id` plus `team_kind`; the database refuses any other kind), the
  kind taken from the file the team is in.
- Provenance: every written fact carries `source` (`App\Enums\FactSource`), `source_ref`, `retrieved_at`,
  `confirmation` and, for a second source, `second_source`, `second_source_ref`, `second_retrieved_at`. They are
  required on `matches`, `goals`, `shootouts` and `team_names` and nullable on the older tables (`spells`,
  `club_stadiums`, `honours`, `editions`, `edition_teams`, `squads`), which can hold rows of the content pack that no
  import wrote; the sync fills every row it keeps.
- Dates: `<x>_on` is set only for a full `YYYY-MM-DD` date, `<x>_year` and `<x>_month` whenever the date has them
  (the month at month or day precision) and `<x>_precision` (`day`, `month`, `year`) says how much the source knew:
  `people.born_*`, `spells.started_*` and `spells.ended_*`, `editions.started_*` and `ended_*`, `team_names.valid_from_*`
  and `valid_to_*`. `matches.played_on` is always a day; its year, month and precision are generated by the database.
- A snapshot spell's `team` is stored in `spells.team_id` with `spells.team_kind` `club` or `national_team`;
  `league_apps` and `league_goals` in the columns of the same name.
- The sync prints the confirmed, single and conflicting counts per kind of fact and, when the snapshot holds the whole
  2022 World Cup, the reference check lines. `--dry-run` validates every file, also against the database and the
  content pack, and writes nothing.

## Who owns what

- Pack entities (`src/database/content/entities.json`) own their `name` and aliases: the sync never renames them and
  never touches their aliases. The snapshot fills their child columns (nation, date of birth, position, city,
  capacity, opened and founded year, FIFA code), their spells and club stadiums. Real Madrid (Q8682) stays "Real
  Madrid", not the Wikidata label "Real Madrid Club de Fútbol".
- Other entities take the snapshot `name` and get no alias but their name. A rename in the snapshot moves the name
  alias.
- Spells (role `player`) of the people in the snapshot and the club stadiums of its clubs are replaced to match it;
  coach spells and the spells of people absent from the snapshot are never touched. Entities are never deleted.

## Refreshing

Locally only (`catalogue:fetch` refuses outside `APP_ENV` `local`, for every source). Run the three sources in this
order, each reading what the one before wrote:

```bash
docker compose run --rm artisan catalogue:fetch --source=wikidata     # nations, stadiums, clubs, people, national teams, competitions, editions, team names, names, sitelinks
docker compose run --rm artisan catalogue:fetch --resume=<run directory>   # only after a wikidata run failed: continues it (below)
docker compose run --rm artisan catalogue:fetch --source=wikidata --sitelinks-only   # sitelinks.jsonl alone, for the committed entity files
docker compose run --rm artisan catalogue:fetch --source=openfootball # openfootball/ matches, goals, squads; review.jsonl lines of openfootball
docker compose run --rm artisan catalogue:fetch --source=martj42     # martj42/ matches, goals, shootouts, team names; review.jsonl lines of martj42
docker compose run --rm artisan catalogue:sync --dry-run              # check the files against the database, write nothing
git diff --stat src/database/catalogue                                # review, then commit
```

Each fetch writes only the files of its source (the GitHub fetches also `review.jsonl` and, for the candidates a name
newly resolved to, `people.jsonl` and `names.jsonl`), all or nothing: they are written under temporary names and
renamed only when every file is in place. It prints a table with the row count and byte size of every file it wrote. The GitHub
fetches resolve against the committed Wikidata files and the newest run's `candidates.jsonl`, so run `wikidata`
first and again after a pin or the scope changed. `--min-sitelinks`, `--path` and `--record=<dir>` (the trimmed Wikidata
answers as test fixtures) belong to the Wikidata fetch.

1. **`--source=wikidata`.** Its requests carry the User-Agent `FootyKnowledge/1.0 (<contact>)`
   (`CONTENT_CONTACT_EMAIL`, else `https://github.com/abekarovski/footy-knowledge`), are serial, paced and retried
   (a `Retry-After` up to 10 minutes is waited, a request is tried 8 times). The fetch takes over an hour: it prints
   one line per phase and per batch while it runs, `[hh:mm:ss] <phase>: items batch 12/340 (50 ids, 600 items read,
   request 412) | memory 310 MB (peak 318 MB)` or `<phase>: SPARQL query 7/48 (Q9617) (130 rows, request 98)`, so the
   console shows where it is and what it holds. Every answer is saved to the run directory
   (`src/storage/app/catalogue-runs/<Ymd-His>/wikidata/answers/`, git-ignored) the moment it arrives, before it is
   read, and the fetch keeps its items compressed in memory, so a failure at any point loses at most the request in
   flight. It does not use the item cache of the content tools (`content-cache/`): the run's answers replace it.
   **Continue a failed run:** the failure line names the directory and the command, e.g.
   `docker compose run --rm artisan catalogue:fetch --resume=/var/www/html/storage/app/catalogue-runs/20261202-100000/wikidata`
   (the `Ymd-His` name, `20261202-100000`, does too; give `--min-sitelinks` and `--path` again when the run had them).
   The resumed run reads every request it has an answer for from the directory, asks Wikidata only for the missing
   ones, keeps the `retrieved` day of the run it continues (`run.json`) and writes the same files a run without a failure
   would have written from the same answers, byte for byte; it writes into the same directory, so a second failure keeps
   everything too. An item is also read from any saved answer that holds it, not only from the answer of the exact batch
   of ids (`SavedItems`: one pass over the saved answers, about 30 s for 5,900 answers of 1.3 GB, then only the answers
   that hold a wanted item are decoded), so a rerun after the committed `openfootball/` and `martj42/` files changed
   (the persons they reference are people, and sorted into other batches) asks Wikidata only for the items no answer
   holds, and the progress line says `N items read from the saved answers`. A directory without saved answers is refused before any request. A fresh run (no `--resume`) never
   reads an old directory: it asks for everything again. It refuses, before the people queries and with nothing written, a content pack QID
   that Wikidata redirects to another item (merged items), naming it with its target: the pack owns its QIDs, so
   fix the pack in a reviewed pull request, then fetch again. A date `CatalogueSnapshot` does not accept (negative
   or five-digit year) is left out, a month outside 01 to 12 is cut to the year, and a year or capacity outside the
   snapshot's ranges (`CatalogueSnapshot::YEAR_MIN` to `YEAR_MAX`, 0 to `CAPACITY_MAX`) is left out; each is listed
   under Skipped, like a calendar day that does not exist (cut to the month). An item whose English label is longer
   than 150 characters, or than `CatalogueSnapshot::NAME_NORM_MAX` after `TextNormalizer::norm()`, or that has no
   letter or digit left after `TextNormalizer::norm()`, is skipped and listed (a pack entity keeps its pack name).
   The raw data goes to `src/storage/app/catalogue-runs/<Ymd-His>/wikidata/`; delete a run directory you will not
   continue (the GitHub fetches read the newest `candidates.jsonl` by directory name, so a continued old run
   is the newest only when no later run finished).
   **`--source=wikidata --sitelinks-only`** writes `sitelinks.jsonl` alone and no other file: it reads the QIDs of the
   committed entity files in `--path` and of the pack's `entities.json` and asks the query service for their counts, 100
   items a query. Its answers are saved to a run directory like any Wikidata run; continue a failed one with
   `--sitelinks-only --resume=<run directory>` (the failure line prints the command). It takes no `--record`.
2. Read the report: skipped items and why, the P31 classes of teams it could not classify, the national teams that are
   no senior team and the spells left out for them, the editions left out and the rule each fails (listed as "Skipped
   edition": a season item whose P31 is not an edition class, with no P1923 and no P1346, or with no P580/P582/P585, so
   "2020 Premier League" Q106542969 is there, not in `editions.jsonl`), the positions that map to no group, dropped
   FIFA codes, the nations without a confederation, the nations left out because a code-less nation's P31 is under no
   country class (`Skipped nation Q… (…): no FIFA code and its P31 is under none of the classes …`). Keep the Known gaps
   tables below (positions, nations without a confederation, nations without a FIFA code, nations left out) in line
   with it; `LiveCatalogueTest` checks the two nation tables against `nations.jsonl` and that no nation left out is in it. A class that is clearly a senior club or clearly a youth, reserve or national
   team goes into `TeamClassifier`'s tables, a B or academy team whose P31 is only a club class onto
   `EXCLUDED_TEAMS`, an unambiguous position onto `PositionResolver::OVERRIDES`; each checked on Wikidata and with a
   test. Rerun until only ambiguous items are left. An item whose Wikidata data is vandalised (a label replaced by
   nonsense, checked in its revision history) goes onto `CatalogueFetcher::QUARANTINED` with the revision, date and
   evidence: it is left out like an item without an English label (a pack entity keeps the pack's name), with the
   spells and club stadiums pointing at it, and listed under Skipped as quarantined. Never put an invented name in
   its place; take it off the list in a reviewed change once Wikidata is reverted, then fetch again. A P131 (located
   in) or P159 (headquarters location) statement that points at a place in another country (often one of the same
   or a similar name: look for clubs and stadiums whose nation is not their P17), checked in the item's revision
   history, goes onto `CatalogueFetcher::WRONG_STATEMENTS` by item, property and value with the revision and
   evidence: the fetch leaves that statement out as if Wikidata did not hold it, never puts another place in its
   stead, and lists it under Skipped. When Wikidata no longer holds it, the report says so; take it off the list.
   A West Germany style name that Wikidata dates nowhere goes into `team-name-links.json` (state item, team item,
   name), checked on the state item's P571 and P576 in a reviewed change.
3. **`--source=openfootball`.** Downloads the 220 files of `GithubFiles::openfootball()` one at a time at the pinned
   commits (raw copies in `catalogue-runs/<Ymd-His>/openfootball/`), resolves every team and name, runs the 2015-16
   table check and, when the martj42 files are committed, the World Cup 2022 check. The report lists the rows read and
   skipped per file, the matches written and not written (unresolved team, undated, duplicate), the goals and squad
   lines written, the resolution counts per kind and tier, and the review lines written per reason.
4. **`--source=martj42`.** Downloads `results.csv`, `goalscorers.csv`, `shootouts.csv` and `former_names.csv`, resolves
   the names, runs the World Cup 2022 check when the openfootball files are committed, and lists the conflicts between
   the two sources on `review.jsonl`. The report counts the matches written and not written, the matches without scorer
   data, the goals and shootouts written or left out and the team names.
5. **A failed reference check** prints its lines and writes nothing (see Reference checks). Fix the cause (a name that
   resolves wrongly or not at all: step 6; a pin or reader change: a reviewed change) and rerun.
6. **Review `review.jsonl`.** Every line is a name or fact nobody guessed. For each one either leave it (the goal keeps
   its `scorer_name`, the match stays unwritten) or add a row to `identity-overrides.jsonl` with its evidence (Adding an
   override), then rerun that source's fetch. The lines of one source are rewritten by that source's fetch alone.
7. **Review the git diff** of every file: new and removed rows, a changed `ref` (a moved pin changes all of a
   repository's), `review.jsonl`, and that a rerun of the three fetches in order shows no further diff. Sitelink counts
   move on their own, so a later wikidata fetch changes `sitelinks` on many lines; compare the rows without that key to
   see the other changes. Count the `sitelinks of <QID>: not returned` lines of the report. Run the
   tests (`LiveCatalogueTest` checks the committed files), then commit them.

**Restored in the refresh of 2026-12-04 (#86; a one-time exception by owner decision, not a way to edit the files).**
Temporary accounts had vandalised five items after the previous fetch, none reverted on 2026-12-04: Sergio Agüero
Q119562 (revisions 2577495943 and 2577496224, `en` label gone, so the fetch skipped him), Kaká Q531814 (revision
2576982966, two P54 clubs changed), Sergio Camello Q63928290 (revisions 2577497249 to 2577499867, renamed), Jonathan
Silvá Q5934066 (revision 2577148784, renamed) and Arsen Zakharyan Q101073917 (revision 2577112007, renamed). Their
lines in `people.jsonl` and `names.jsonl` are the previous snapshot's (commit bd8f6be), with the new `sitelinks` (the
run's counts; Agüero's, 90, from one `wikibase:sitelinks` query that day). The 22 goal lines and 3 squad lines that
name Agüero and `review.jsonl` are the previous snapshot's too. Until Wikidata reverts those edits, a new fetch brings
them back: check these five in its diff.

## Sizes

<!-- sizes: filled after the first real fetch -->

## Measured on the first snapshot (2026-11-29, `--min-sitelinks=30`, issue #17, before #24)

The numbers and timings of the Wikidata fetch before the competitions, editions, national teams and the larger people set
of #24; the sizes of the committed files are under Sizes.

- Contents: 6,208 people, 4,100 clubs, 2,826 stadiums, 156 nations (144 with a FIFA code, 138 with a
  confederation: 55 UEFA, 31 CAF, 27 AFC, 13 CONCACAF, 10 CONMEBOL, 2 OFC), 39,378 spells, 3,326 club stadiums.
  Positions: 2,389 midfielders, 1,724 defenders, 1,450 forwards, 548 goalkeepers, 97 people without one.
  Files: `people.jsonl` 3.0 MB, `clubs.jsonl` 628 KB, `stadiums.jsonl` 332 KB, `nations.jsonl` 12 KB.
- People queries: one SPARQL query per sitelink range, [30, 40), [40, 60) and [60, ∞); they took 9.8 s, 15.0 s
  and 39.4 s (one query for all of them ran into the query service's 60 s limit). The 39 s one once came back cut
  off (cURL error 18); the client retries it. During the query service's outage of 2026-11-29 the [30, 40) query
  came back cut off on four runs in a row (a manual run of it took 40 s); the next run went through.
- National-team lookup: one query for the nations without a player's national team, or whose players' national
  teams give no FIFA code or no confederation; for all 156 nations it took 10.2 s (1,423 rows).
- `catalogue:fetch`: about 21,300 items in all. From an empty cache 20 min 7 s, peak memory 1,077 MB; a rerun with
  the whole cache 10 min 42 s and 11 min 29 s, peak memory 1,059 MB (each cached item is checked with one
  `props=info` request per 50 ids; the command raises PHP's limit to 3 GB). Cache: 21,332 files in `src/storage/app/content-cache/`.
- `catalogue:fetch` memory (2026-12-02): the run above kept every trimmed item as a PHP array (about 50 KB each: 21,300
  items, 1,077 MB). The first fetch for the matches issue read far more people (every person with a P54 at a club of a
  kept league edition) and died after about 70 minutes and 365 MB downloaded with "Allowed memory size of 3221225472
  bytes exhausted", before it wrote anything. Now the items are kept compressed (`ItemStore`), a person's entity is read
  from there when needed and the SPARQL rows are not kept: on the recorded fixtures with synthetic people (one footballer
  with 8 to 10 P54 statements, cloned) the peak above the start was 349 MB at 3,000 people and 685 MB at 6,000
  before, and is 35 MB, 61 MB and 116 MB at 3,000, 6,000 and 12,000 after (about 10 KB per person, so 100,000 people
  are about 1 GB of the 3 GB limit).
- `catalogue:sync` into a database with only the content pack: 26.5 s for `CatalogueSeeder` (28.0 s for the whole
  `db:seed --force`, container start included; measured on an earlier snapshot with 3,999 clubs). Loading this
  snapshot over the previous one (issue #17): `CatalogueSeeder` 5.1 s (139 nations, 1 stadium, 1 club and 2 people
  updated, 1 person and 6 spells created, 1 spell deleted). A second `db:seed --force` reports only `unchanged`:
  `CatalogueSeeder` 3.7 s, whole command 5.6 s.
- `catalogue:sync` of the 140 MB snapshot of #24 (people.jsonl 87 MB: 80,150 people, 451,191 spells; 83,746 matches,
  48,389 goals), on the local stack, `php` limit 512 MB (2026-12-02). Before streaming: dry run 3,351 s, peak 1,395 MB
  (it died at the default limit; SQL was 367 s of it, the rest was Laravel's transactions manager). After: dry run
  into the stack database (6,208 people) 388 s, peak 177 MB; first real sync 375 s with the scope resolution (about 9 s
  of it), peak 177 MB, 551,874 queries; the same run again: skipped, 0.2 s, 1 query; `--force` on the synced database:
  101 s, 1,139 queries (all reads, nothing written), peak 229 MB; `db:seed --force` of an unchanged database 9.6 s
  (`CatalogueSeeder` 114 ms, `ScopeSeeder` 8.5 s); `scopes:resolve` 8.5 s. A dry run into an empty database: 541 s,
  171 MB.
- Rerun for the review of PR #29 (P463 of any rank, the lookup for nations whose P54 national teams give no code or
  no confederation, codes on `NON_FIFA_CODES` falling back to the teams' codes, `WRONG_STATEMENTS`), with the whole
  cache: 8 min 35 s, peak memory 1,064 MB. Two runs before it failed within 80 s on a cut-off [30, 40) people
  answer (five attempts each); a manual run of that query took 46 s; the run after a pause of 150 s went through.
  Against the previous snapshot only the four items on `WRONG_STATEMENTS` changed: Hill Dickinson Stadium
  (Australia, "City of Liverpool" to the United Kingdom, no city), Welling United F.C. (Germany, "Welling" to
  England, through its home venue Park View Road), Club Atlético Central Norte (Bolivia, "Potosí" to Argentina, no
  city) and Al-Khawr Stadium ("Al Bayt" to no city, Qatar kept). No nation, code or confederation changed.
  `db:seed --force`: `CatalogueSeeder` 2.0 s (2 stadiums and 2 clubs updated), the second run only `unchanged`
  (2.0 s, whole command 4 s).

The fetch report of that run: 396 teams excluded, 13 multi-sports clubs whose spells go to their football club, 65
teams left out with a P31 class `TeamClassifier` does not know (American football, cycling, ice hockey, cricket,
universities, cities and countries, academies, and football items without P641 or P31), 28 people, 49 clubs and 117
stadiums without an English label, 1 club and 1 person quarantined (Q2333719, Q116753805), 4 statements on
`WRONG_STATEMENTS` left out (since the review of PR #29), 16 positions mapped to no
group (listed under Known gaps), 15 clubs and stadiums whose places reach two nations at the same level (Soviet-era
places in Ukraine, Russia, Moldova, Czechoslovakia; Netherlands and Belgium), 3 calendar days that do not exist (cut
to the month), 2 FIFA codes dropped (MCO and NCY, on `NON_FIFA_CODES`), 18 nations without a confederation (listed
under Known gaps). Against the previous snapshot no club or stadium changed nation, although the lookup gave 12
nations a code (Malta, Bahrain, Kuwait, Myanmar, Turkmenistan, the United Arab Emirates, Bangladesh, Bhutan,
Tanzania, Djibouti, The Gambia, Sudan) and so made them stops of the P131 walk. Mapping winger Q11681748 to
midfielder (and right winger Q114358150 and left winger Q114358158 with it) moved 54 people from forward to
midfielder.

## Known gaps

- Positions whose P413 value has no usable P279 chain and is not on `PositionResolver::OVERRIDES` stay null. The
  values of this snapshot that map to no group (fetch report, labels checked on Wikidata on 2026-11-29):

  | QID | Label | People | Why it stays unmapped |
  |-----|-------|--------|-----------------------|
  | Q2827965 | winger | 2 | ice hockey position (P641 ice hockey); owner decision on #19 |
  | Q23806 | 10 | 1 | natural number, not a position |
  | Q41583 | coach | 1 | not a playing position |
  | Q179789 | goalkeeper | 1 | handball position |
  | Q528145 | linebacker | 1 | American football position |
  | Q543457 | forward | 1 | ice hockey position |
  | Q763388 | Home Office | 1 | British government department, not a position |
  | Q912985 | running back | 1 | American and Canadian football position |
  | Q1109563 | centerhalf | 1 | no English description; centre-back or midfielder depending on the language |
  | Q1317534 | goaltender | 1 | ice hockey position |
  | Q1318941 | stage race | 1 | cycling race, not a position |
  | Q2550304 | defensive tackle | 1 | American football position |
  | Q4959392 | breakaway specialist | 1 | road racing cyclist, not a position |
  | Q11703711 | assistant coach | 1 | not a playing position |
  | Q65658786 | left-back | 1 | handball position |
  | Q114044295 | (none) | 1 | no English label |
- Teams with an unknown P31 class are left out (no club, no spell) and listed in the report: other sports, places,
  universities and publishers, and a few football teams whose item has no P641 (Le Havre AC's omnisport item,
  Germania Hamm, Rinkeby United).
- Q2333719 (Club Atlético Estudiantes, Caseros, Buenos Aires) is quarantined: its English label was vandalised to
  "Club Atlético Gordo pancho Agusneta" in revision 2572374037 (2026-11-20) and not reverted on 2026-11-29. The club
  (one spell, Ezequiel Lavezzi's of 2003 to 2004) and its only venue, City of Caseros Stadium (Q5400136), which no
  other club reaches, are left out until it is taken off `CatalogueFetcher::QUARANTINED` after a revert. Other
  vandalised labels are caught only when someone notices them in the diff or the game.
- 69 clubs and stadiums in the United Kingdom keep the United Kingdom as nation: they have no headquarters, their
  venues no P131, or the P131 chain stops before England (Somerset has no P131). Hill Dickinson Stadium (Q29347805)
  is one of them while its P131 is on `WRONG_STATEMENTS`.
- Four P131 and P159 statements point at a place in another country and are on
  `CatalogueFetcher::WRONG_STATEMENTS` (revisions and evidence there): Hill Dickinson Stadium (Q29347805, City of
  Liverpool in New South Wales), Welling United F.C. (Q955872, Welling in Germany), Club Atlético Central Norte
  (Q3384346, Potosí in Bolivia) and Al-Khawr Stadium (Q288320, Al Bayt in Yemen). The four still had them on
  2026-11-29; each comes off the list once Wikidata is corrected (the fetch report then says so). They were found by
  comparing every club's and stadium's nation, and its first P131 or P159 place's P17, with its own P17; a wrong
  place inside the right country is not caught that way.
- Hong Kong (Q8646) is no nation of the snapshot (no person or pack entity names it), so Kitchee SC's headquarters
  Kowloon walk on to the People's Republic of China (Q148), though its P17 is Hong Kong.
- Q116753805 (Ousmane Diomande, Ivorian defender) is quarantined: a temporary account (~2026-57432-46) rewrote his
  statements in revisions 2576066784 to 2576068813 on 2026-11-29 (spells, P413 politician, P1532 Ankara, P31
  donkey); not reverted on 2026-11-29. He and the spells only he gave are left out until a revert.
- First-team items (see "teams of P54" above): 62 items stand for their club (fetch of 2026-12-02: 59 by P361, Mainz
  by P749, two on `FIRST_TEAMS`; 61 were clubs of the snapshot, Q97905955, the first team of Rot-Weiß Essen, has no
  English label). Not mapped, so still clubs of their own: seven men's first-team items whose P361 names no football
  club item (Juventus FC, Olympique Lyonnais, AS Roma, SS Lazio, IFK Göteborg: P361 a holding company or a
  multi-sports club that is no football club; Legia Warsaw and APOEL F.C.: P361 the multi-sports club), and the 39
  football items of general sports clubs (AIK Fotboll, Fenerbahçe Istanbul, Keflavík Football Club, ...) whose P361
  names the sports club, which is no better a club than its football item. Reserve teams typed as a men's first team
  without a P361 (Q7572137 SpVgg Unterhaching II, Q16525415 1. FC Union Berlin II, Q16952065 SV Wacker Burghausen II,
  Q18024471 MSV Duisburg II) are still clubs; none is in a men's competition. A first team's dated official name
  (P1448) is not carried to its club (no mapped item has one).
- Dissolved nations keep what Wikidata gives (owner decision on issue #19): Czechoslovakia (TCH) gets UEFA, while
  the Soviet Union, East Germany and Yugoslavia have no confederation (below).
- Preferred foot, coaches, top scorers (P3279), transfer fees and market values are out of scope.
- League tables ignore point deductions: the table is recomputed from the match scores (3 points a win, 1 a draw),
  ranked by the league's tie-break (head-to-head first in La Liga and Serie A, goal difference first elsewhere), and neither
  openfootball nor the snapshot carries a deduction. A season whose real table differs for that reason shows the
  score-based table; a team is left without a position and a season without an openfootball winner only when nothing
  separates the teams.
- Matches without an edition: an openfootball competition and season that has no edition in `editions.jsonl` (the
  edition item is missing, a duplicate dropped by `EditionDuplicates`, or fails a rule) is written with `edition_id`
  null; the sync prints the count per competition and season.

### Nations with a FIFA code and no confederation

None of the nation's national teams, and none of their P127 (owned by) owners, has a current P463 (member of) one of
the six confederations on Wikidata (2026-11-29).

| QID | Nation | Code | Reason |
|-----|--------|------|--------|
| Q223 | Greenland | GRL | None of its national teams (Q869689) and none of their P127 owners has a current P463 confederation |
| Q334 | Singapore | SIN | Its national teams have no P127 and no P463 |
| Q695 | Palau | PLW | None of its national teams (Q863561) and none of their P127 owners has a current P463 confederation |
| Q697 | Nauru | NRU | None of its national teams (Q634290) and none of their P127 owners has a current P463 confederation |
| Q702 | Federated States of Micronesia | FSM | None of its national teams (Q218167) and none of their P127 owners has a current P463 confederation |
| Q805 | Yemen | YEM | None of its national teams (Q326864, Q8052110) and none of their P127 owners has a current P463 confederation |
| Q819 | Laos | LAO | None of its national teams (Q276079, Q3439920) and none of their P127 owners has a current P463 confederation |
| Q854 | Sri Lanka | SRI | None of its national teams (Q478339, Q7586013) and none of their P127 owners has a current P463 confederation |
| Q948 | Tunisia | TUN | The Tunisian Football Federation (Q921559) is a P463 member of FIFA only, not of CAF |
| Q983 | Equatorial Guinea | EQG | Its national teams have no P127 and no P463 |
| Q1774 | Zanzibar Islands | ZAN | None of its national teams (Q690468, Q8066308) and none of their P127 owners has a current P463 confederation |
| Q5689 | Åland | ALA | None of its national teams (Q1996890) and none of their P127 owners has a current P463 confederation |
| Q5705 | Catalonia | CAT | None of its national teams (Q17228, Q20977930) and none of their P127 owners has a current P463 confederation |
| Q7779 | Commonwealth of Independent States | CIS | None of its national teams (Q721418, Q118583457) and none of their P127 owners has a current P463 confederation |
| Q9648 | Falkland Islands | FLK | None of its national teams (Q1478232) and none of their P127 owners has a current P463 confederation |
| Q9676 | Isle of Man | GBM | None of its national teams (Q1478238) and none of their P127 owners has a current P463 confederation |
| Q14773 | Macau | MAC | None of its national teams (Q285708, Q6722749) and none of their P127 owners has a current P463 confederation |
| Q15180 | Soviet Union | URS | Dissolved; the Football Federation of the Soviet Union (Q2660316) has no P463 |
| Q16957 | East Germany | GDR | Dissolved; its association (Q695987) is a P463 member of the Deutscher Turn- und Sportbund only |
| Q17070 | Réunion | REU | None of its national teams (Q605155, Q7386165) and none of their P127 owners has a current P463 confederation |
| Q25227 | Netherlands Antilles | ANT | None of its national teams (Q1037645, Q2697050) and none of their P127 owners has a current P463 confederation |
| Q35555 | Wallis and Futuna | WLF | None of its national teams (Q585168) and none of their P127 owners has a current P463 confederation |
| Q36004 | Cocos (Keeling) Islands | CCK | None of its national teams (Q1478236) and none of their P127 owners has a current P463 confederation |
| Q36704 | Yugoslavia | YUG | Dissolved; its national teams have no P127 and no P463 |
| Q47134 | Shetland Islands | SHE | None of its national teams (Q567979) and none of their P127 owners has a current P463 confederation |
| Q156789 | Raetia | RAE | None of its national teams (Q7281985) and none of their P127 owners has a current P463 confederation |
| Q180573 | South Vietnam | VSO | None of its national teams (Q872146) and none of their P127 owners has a current P463 confederation |
| Q199841 | South Yemen | YMD | None of its national teams (Q1053751) and none of their P127 owners has a current P463 confederation |
| Q219060 | Palestine | PLE | None of its national teams (Q276076, Q3277080) and none of their P127 owners has a current P463 confederation |
| Q310293 | Saar Protectorate | SAA | None of its national teams (Q156975) and none of their P127 owners has a current P463 confederation |
| Q31354462 | Republic of Abkhazia | ABK | None of its national teams (Q15642595) and none of their P127 owners has a current P463 confederation |

### Nations without a FIFA code

These nations passed the class check (below): a nation that has no FIFA code at all (neither its own P3441 nor one
of its national teams') and is no pack nation stays only when its P31 is, through P279*, a country, sovereign state,
historical country, state or dependent territory. 46 such nations were checked on 2026-12-02 and 8 are left out (next
section). The rest are here, among them the home nations' United Kingdom, the historical states (Russian Empire,
German Empire, Weimar Republic, Nazi Germany, British Empire, Kingdom of Italy) and the dependent territories (Mayotte,
French Polynesia, Gaza Strip, Guernsey Q25230). The Soviet Union, Yugoslavia and East Germany hold codes (URS, YUG,
GDR) and England, Scotland, Wales and Northern Ireland hold theirs, so they were never checked.

| QID | Nation | Reason |
|-----|--------|--------|
| Q145 | United Kingdom | Its own national team (Q918214) has no P3441; England, Scotland, Wales and Northern Ireland hold the codes. The Great Britain women's Olympic team (Q918209, GBR) is a national Olympic team (excluded), and GBR is on `NON_FIFA_CODES` |
| Q235 | Monaco | MCO (Q877555) is on `NON_FIFA_CODES`: the Monegasque Football Federation (Q15091568) has no P463; Monaco is no FIFA member |
| Q865 | Taiwan | TPE is claimed by Taiwan and Chinese Taipei (Q216923), both with a confederation (AFC): dropped from both |
| Q4948 | Republic of Venice | No national team of the snapshot names it, and its own item has no P3441 |
| Q7318 | Nazi Germany | No national team of the snapshot names it, and its own item has no P3441 |
| Q8680 | British Empire | No national team of the snapshot names it, and its own item has no P3441 |
| Q17063 | Mayotte | No national team of the snapshot names it, and its own item has no P3441 |
| Q23681 | Northern Cyprus | NCY (Q603750) is on `NON_FIFA_CODES`: the Cyprus Turkish Football Federation is no FIFA member |
| Q25230 | Guernsey | The Guernsey and Alderney official teams (Q1478243, Q2610436) have no P3441; no FIFA member |
| Q28513 | Austria–Hungary | No national team of the snapshot names it, and its own item has no P3441 |
| Q29999 | Kingdom of the Netherlands | Its lookup teams have no P3441; the Netherlands (Q55) holds NED |
| Q30971 | French Polynesia | TAH is claimed by French Polynesia and Tahiti (Q42000), both with a confederation (OFC): dropped from both |
| Q34266 | Russian Empire | RUS is claimed by Russia (Q159) and the Russian Empire; Russia has a confederation (UEFA) and keeps it |
| Q37024 | Serbia and Montenegro | No national team of the snapshot names it, and its own item has no P3441 |
| Q39760 | Gaza Strip | No national team of the snapshot names it, and its own item has no P3441 |
| Q41304 | Weimar Republic | No national team of the snapshot names it, and its own item has no P3441 |
| Q42000 | Tahiti | TAH is claimed by French Polynesia (Q30971) and Tahiti, both with a confederation (OFC): dropped from both |
| Q42585 | Kingdom of Bohemia | No national team of the snapshot names it, and its own item has no P3441 |
| Q43287 | German Empire | No national team of the snapshot names it, and its own item has no P3441 |
| Q83286 | Socialist Federal Republic of Yugoslavia | Its only lookup team, the Yugoslavia Olympic team (Q8060387, YUG), is a national Olympic team (excluded); Yugoslavia (Q36704) holds YUG |
| Q129286 | British Raj | No national team of the snapshot names it, and its own item has no P3441 |
| Q154401 | Slovak Republic | No national team of the snapshot names it, and its own item has no P3441 |
| Q170468 | United Arab Republic | No national team of the snapshot names it, and its own item has no P3441 |
| Q171150 | Kingdom of Hungary | No national team of the snapshot names it, and its own item has no P3441 |
| Q172579 | Kingdom of Italy | No national team of the snapshot names it, and its own item has no P3441 |
| Q174193 | United Kingdom of Great Britain and Ireland | Historical state; no national team names it |
| Q188161 | Dutch East Indies | No national team of the snapshot names it, and its own item has no P3441 |
| Q191077 | Kingdom of Yugoslavia | No national team of the snapshot names it, and its own item has no P3441 |
| Q203493 | Kingdom of Romania | No national team of the snapshot names it, and its own item has no P3441 |
| Q207272 | Second Polish Republic | No national team of the snapshot names it, and its own item has no P3441 |
| Q211274 | Polish People's Republic | No national team of the snapshot names it, and its own item has no P3441 |
| Q216923 | Chinese Taipei | TPE is claimed by Taiwan (Q865) and Chinese Taipei, both with a confederation (AFC): dropped from both |
| Q533534 | Cisleithania | No national team of the snapshot names it, and its own item has no P3441 |
| Q600018 | Kingdom of Hungary | No national team of the snapshot names it, and its own item has no P3441 |
| Q695316 | Principality of Schwarzburg-Rudolstadt | Historical state; no national team names it |
| Q713750 | West Germany | Its lookup team (Q6124101) has no P3441; Germany (Q183) holds GER |
| Q756617 | Kingdom of Denmark | No national team names it; Denmark (Q35) holds DEN |
| Q838261 | Federal Republic of Yugoslavia | No national team of the snapshot names it, and its own item has no P3441 |
| Q1206012 | German Reich | Historical state; no national team names it |
| Q2017684 | French protectorate of Tunisia | No national team of the snapshot names it, and its own item has no P3441 |
| Q2046345 | Colonial Nigeria | No national team of the snapshot names it, and its own item has no P3441 |
| Q6500954 | Zaire | No national team of the snapshot names it, and its own item has no P3441 |
| Q13426199 | Republic of China | No national team of the snapshot names it, and its own item has no P3441 |

### Nations left out: no country class

`CountryClasses` (issue #24, owner decision 2026-12-02) keeps a code-less nation only when its P31 is, through P279*,
one of Q6256 country, Q3624078 sovereign state, Q3024240 historical country, Q7275 state or Q161243 dependent
territory. Wikidata gives these items as the P27 (citizenship) of a person or the P17 of a club, whatever they are.
Checked on Wikidata on 2026-12-02 (the answers are in the run's saved answers; `fetch` asked once for the 46 nations
that have no code, 38 answered). A person whose only nation one of them was has none (`people.jsonl` `nation`
null): 7 people (Gilles Cioni Q27478, César Azpilicueta Q294806, Jason Roberts Q356480, Jean Paul Pineda Q2741350,
Archie Goodall Q4786692, Louis Bookman Q6686771, Vahagn Militosyan Q17517224). One club (Q22098245) lost the nation
Guernsey (Q3311985, the island) it had from its P17 and has none.

| QID | Item | P31 on 2026-12-02 |
|-----|------|-------------------|
| Q7003 | Dijon | commune of France (Q484170), big city (Q1549591) |
| Q8810 | Granada | municipality of Spain (Q2074737) |
| Q14112 | Corsica | region of France (Q36784), cultural region (Q3502482), territorial collectivity of France with special status (Q22923920) |
| Q165199 | chili pepper | food ingredient (Q25403900), organisms known by a particular common name (Q55983715) |
| Q2311567 | Western Armenia | territory (Q4835091) |
| Q3311985 | Guernsey (the island) | island (Q23442) |
| Q12257449 | Euskal-Erria | magazine (Q41298) |
| Q57695350 | Ireland (not the island Q22890) | former administrative territorial entity (Q19953632) |

Not roots, and why: Q1048835 political territorial entity, Q56061 administrative territorial entity and Q15642541
human-geographic territorial entity (communes and municipalities are under them, so Dijon and Granada would stay), Q82794
region and Q4835091 territory (every nation of the file is under them).

### Nations kept with a code and no country class

A nation with a FIFA code from its own item or from a national team stays whatever its class, also when two nations
claim the code and it is dropped from both: it is the nation of a national football team. Seven nations of the snapshot
are in no root class: Åland (Q5689, ALA), Catalonia (Q5705, CAT), the Commonwealth of Independent States (Q7779, CIS),
Ireland the island (Q22890, EIR), the Shetland Islands (Q47134, SHE), Tahiti (Q42000, TAH claimed by French Polynesia
too) and Chinese Taipei (Q216923, TPE claimed by Taiwan too).
