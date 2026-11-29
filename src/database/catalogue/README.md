# Catalogue snapshot

The catalogue beyond the content pack: footballers (Wikidata P106 = Q937857) with at least 30 Wikidata sitelinks,
the clubs of their spells, those clubs' home stadiums, and the nations of all of them, plus every entity of
`src/database/content/entities.json`. `catalogue:fetch` writes these four files from Wikidata on a developer
machine; `catalogue:sync` (and `db:seed`, through `CatalogueSeeder`, after `ContentPackSeeder`) loads them into the
database on every deploy. Servers never call Wikidata.

Source: [Wikidata](https://www.wikidata.org/), whose structured data is available under CC0. The files hold no
revision ids and no fetch date: the git commit dates the snapshot.

## Files

One JSON object per line (JSON Lines, UTF-8, `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`), every key present
in exactly this order (`null` when unknown), each line ending in `\n`. Lines are sorted by the QID's number (`Q2`
before `Q10`); a QID is in one file only. An empty file is a valid empty kind.

| File | Keys |
|------|------|
| `nations.jsonl` | `qid`, `name`, `fifa_code` (3 letters A to Z, or null) |
| `stadiums.jsonl` | `qid`, `name`, `nation` (QID), `city` (text of at most 100 characters), `capacity`, `opened_year` |
| `clubs.jsonl` | `qid`, `name`, `nation`, `city`, `founded_year`, `stadiums`: list of `{stadium, from_year, to_year}` |
| `people.jsonl` | `qid`, `name`, `born`, `nation`, `position`, `spells`: list of `{club, start, end, loan}` |

- `name`: 1 to 150 characters, the English Wikidata label, at most 150 characters after `TextNormalizer::norm()`
  (`CatalogueSnapshot::NAME_NORM_MAX`, the length of `entity_aliases.alias_norm`; "ß" becomes "ss", "æ" "ae").
- Every `nation`, `stadium` and `club` points at a QID of the matching file.
- `born`, `start`, `end`: a date at Wikidata's precision, `"YYYY-MM-DD"`, `"YYYY-MM"` or `"YYYY"`, or null.
- `position`: `goalkeeper`, `defender`, `midfielder`, `forward` (`App\Enums\Position`) or null.
- `loan`: true when the spell's P1642 (acquisition transaction) is Q2914547 (loan).
- `spells` are sorted by start year (nulls last), start, end (nulls last), club QID number, loan; a club's
  `stadiums` by from_year (nulls last), to_year (nulls last), stadium QID number.
- No transfer fee or market value anywhere.

Where each value comes from (`App\Catalogue\Fetch\CatalogueFetcher`):

- person `nation`: P1532 (country for sport; of several, the only one without an end time), else a single P27
  (citizenship), else null; a nation QID that Wikidata redirects (merged items) stands for its target. `born`: the
  first best P569. `position`: the first best P413 that maps to a group (`PositionResolver`: P279 up to three
  levels, or its reviewed override table). `spells`: every non-deprecated P54 statement whose team is a club, with
  P580 and P582.
- teams of P54: `TeamClassifier` sorts them by P31 into clubs (men's and women's), national teams (FIFA codes only,
  given to the target of a redirected nation QID; never a spell, never a nation by themselves), excluded teams
  (youth, under-N, Olympic, reserve, B, academy, futsal, beach, and the reviewed `EXCLUDED_TEAMS` list) and unknown
  ones (left out and reported). A team whose P31 classes are all generic (`GENERIC_CLASSES`: sports club,
  multi-sports club, association football team, sports team, football club, professional sports team, nonprofit
  organization) is a club when its P641 (sport) is association football (men's, women's or either): Boca Juniors and
  San Lorenzo are only "sports club". A multi-sports club on the reviewed `SECTIONS` list (A.E.K., Legia Warsaw,
  Valur...) stands for its separate football club item: its spells go to that club, and a spell that then repeats
  another one is kept once.
- club and stadium `nation`: the first nation of a person or the pack with a FIFA code that the P131 (located in)
  chain reaches within eight levels, starting from the club's P159 (headquarters location; without one, the places of
  its home venues) or the stadium's P131; else the first best P17. That gives clubs and stadiums in the United Kingdom
  England, Scotland, Wales or Northern Ireland: their P17 is the United Kingdom, and P1532 on a club is the country of
  its league (England for Cardiff City). A nation without a FIFA code (Catalonia, the Basque Country) never stops the
  walk. When the nation found is not kept in the nations (no English label, quarantined, or the QID kept as another
  kind), the first best P17 that is kept is taken instead (reported), else the nation is null.
- club `city`: the English label of the first best P159; `founded_year`: P571; `stadiums`: every non-deprecated P115
  with the years of P580 and P582. Stadium `city`: label of the first best P131; `capacity`: P1083 (of several, the
  one with the latest P585); `opened_year`: P1619.
- nations: those of the people, clubs and stadiums, plus the pack's. `fifa_code`: the nation's P3441, else the one
  code of its national teams (on Wikidata the codes sit on the national-team items); a code two nations claim is
  dropped from both.

## Who owns what

- Pack entities (`src/database/content/entities.json`) own their `name` and aliases: the sync never renames them and
  never touches their aliases. The snapshot fills their child columns (nation, date of birth, position, city,
  capacity, opened and founded year, FIFA code), their spells and club stadiums. Real Madrid (Q8682) stays "Real
  Madrid", not the Wikidata label "Real Madrid Club de Fútbol".
- Other entities take the snapshot `name` and get no alias but their name. A rename in the snapshot moves the name
  alias.
- Spells (role `player`) of the people in the snapshot and the club stadiums of its clubs are replaced to match it;
  coach spells and the spells of people absent from the snapshot are never touched. Entities are never deleted.

Storage of partial dates: `people.born_on`, `spells.started_on` and `spells.ended_on` are set only for a full
`YYYY-MM-DD` date, else null; `spells.started_year` and `spells.ended_year` are set whenever the date has a year.

A snapshot spell's `club` is stored in `spells.team_id` with `spells.team_kind` `club`. The table also takes
national team spells (`team_kind` `national_team`, a national team career), which the snapshot does not carry yet.

## Refreshing

Locally only (`catalogue:fetch` refuses outside `APP_ENV` `local`):

```bash
docker compose run --rm artisan catalogue:fetch                  # rewrite the four files (all or nothing)
docker compose run --rm artisan catalogue:sync --dry-run         # check them against the database
git diff --stat src/database/catalogue                           # review, then commit
```

1. Run `catalogue:fetch`. Its Wikidata requests carry the User-Agent `FootyKnowledge/1.0 (<contact>)`
   (`CONTENT_CONTACT_EMAIL`, else `https://github.com/abekarovski/footy-knowledge`), are paced and retried, and
   every item is cached by QID and revision in `src/storage/app/content-cache/` (git-ignored), so a rerun asks only
   whether each item changed. It refuses, before the people queries and with nothing written, a content pack QID
   that Wikidata redirects to another item (merged items), naming it with its target: the pack owns its QIDs, so
   fix the pack in a reviewed pull request, then fetch again. A date `CatalogueSnapshot` does not accept (negative
   or five-digit year) is left out, a month outside 01 to 12 is cut to the year, and a year or capacity outside the
   snapshot's ranges (`CatalogueSnapshot::YEAR_MIN` to `YEAR_MAX`, 0 to `CAPACITY_MAX`) is left out; each is listed
   under Skipped, like a calendar day that does not exist (cut to the month). An item whose English label is longer
   than 150 characters, or than `CatalogueSnapshot::NAME_NORM_MAX` after `TextNormalizer::norm()`, or that has no
   letter or digit left after `TextNormalizer::norm()`, is skipped and listed (a pack entity keeps its pack name).
2. Read the report: skipped items and why, the P31 classes of teams it could not classify, the positions that map
   to no group, dropped FIFA codes. A class that is clearly a senior club or clearly a youth, reserve or national
   team goes into `TeamClassifier`'s tables, a B or academy team whose P31 is only a club class onto
   `EXCLUDED_TEAMS`, an unambiguous position onto `PositionResolver::OVERRIDES`; each checked on Wikidata and with a
   test. Rerun until only ambiguous items are left. An item whose Wikidata data is vandalised (a label replaced by
   nonsense, checked in its revision history) goes onto `CatalogueFetcher::QUARANTINED` with the revision, date and
   evidence: it is left out like an item without an English label (a pack entity keeps the pack's name), with the
   spells and club stadiums pointing at it, and listed under Skipped as quarantined. Never put an invented name in
   its place; take it off the list in a reviewed change once Wikidata is reverted, then fetch again.
3. Review the git diff of the four files and run the tests (`LiveCatalogueTest` checks the committed files), then
   commit them.

## Measured (2026-11-29, `--min-sitelinks=30`)

- Contents: 6,208 people, 4,101 clubs, 2,826 stadiums, 156 nations (132 with a FIFA code), 39,377 spells, 3,326
  club stadiums (cached rerun with `QUARANTINED`: 8 min 7 s, peak memory 1,068 MB). Files: `people.jsonl`
  3.0 MB, `clubs.jsonl` 627 KB, `stadiums.jsonl` 332 KB, `nations.jsonl` 8 KB.
- People queries: one SPARQL query per sitelink range, [30, 40), [40, 60) and [60, ∞); they took 9.8 s, 15.0 s
  and 39.4 s (one query for all of them ran into the query service's 60 s limit). The 39 s one once came back cut
  off (cURL error 18); the client retries it.
- `catalogue:fetch`: about 21,000 items in all. The first complete run took 12 min 7 s with about 6,200 of them
  already cached by aborted runs; a rerun with the whole cache takes 7 to 9 minutes (each cached item is checked
  with one `props=info` request per 50 ids). Peak memory 1,088 MB (the command raises PHP's limit to 3 GB). Cache:
  2.9 GB, 21,209 files in `src/storage/app/content-cache/`.
- `catalogue:sync` into a database with only the content pack: 26.5 s for `CatalogueSeeder` (28.0 s for the whole
  `db:seed --force`, container start included; measured on the previous snapshot with 3,999 clubs). Loading this
  snapshot over that one: `CatalogueSeeder` 2.4 s (103 clubs, 37 stadiums, 1 nation, 337 spells created; 32
  duplicate spells deleted). A second `db:seed --force` reports only `unchanged`: `CatalogueSeeder` 2.1 s, whole
  command 3.6 s.

The fetch report of that run: 395 teams excluded, 13 multi-sports clubs whose spells go to their football club, 65
teams (69 spells) left out with a P31 class `TeamClassifier` does not know (American football, cycling, ice hockey,
cricket, universities, cities and countries, academies, and football items without P641 or P31), 28 people, 49 clubs
and 117 stadiums without an English label, 1 club quarantined (Q2333719), 18 positions mapped to no group (none of
them used by more than 6 people), 15 clubs and stadiums whose places reach two nations at the same level (Soviet-era
places in Ukraine, Russia, Moldova, Czechoslovakia; Netherlands and Belgium), 3 calendar days that do not exist (cut
to the month), no FIFA code dropped.

## Known gaps

- `nations.confederation` stays null; a follow-up issue covers it.
- Positions whose P413 value has no usable P279 chain and is not on the override table stay null, wingers
  (Q1369558, Q21707087) among them; the fetch report lists them.
- Teams with an unknown P31 class are left out (no club, no spell) and listed in the report: other sports, places,
  universities and publishers, and a few football teams whose item has no P641 (Le Havre AC's omnisport item,
  Germania Hamm, Rinkeby United).
- Q2333719 (Club Atlético Estudiantes, Caseros, Buenos Aires) is quarantined: its English label was vandalised to
  "Club Atlético Gordo pancho Agusneta" in revision 2572374037 (2026-11-20) and not reverted on 2026-11-29. The club
  (one spell, Ezequiel Lavezzi's of 2003 to 2004) and its only venue, City of Caseros Stadium (Q5400136), which no
  other club reaches, are left out until it is taken off `CatalogueFetcher::QUARANTINED` after a revert. Other
  vandalised labels are caught only when someone notices them in the diff or the game.
- 68 clubs and stadiums in the United Kingdom keep the United Kingdom as nation: they have no headquarters, their
  venues no P131, or the P131 chain stops before England (Somerset has no P131).
- A nation gets a FIFA code only from a national team in the players' P54: Malta, Bahrain, Kuwait, the United
  Arab Emirates and the other nations without `fifa_code` have none.
- Preferred foot, coaches, honours, competitions, transfer fees and market values are out of scope.
