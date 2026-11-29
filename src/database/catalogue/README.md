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
| `nations.jsonl` | `qid`, `name`, `fifa_code` (3 letters A to Z, or null), `confederation` (`UEFA`, `CONMEBOL`, `CONCACAF`, `CAF`, `AFC`, `OFC`, or null) |
| `stadiums.jsonl` | `qid`, `name`, `nation` (QID), `city` (text of at most 100 characters), `capacity`, `opened_year` |
| `clubs.jsonl` | `qid`, `name`, `nation`, `city`, `founded_year`, `stadiums`: list of `{stadium, from_year, to_year}` |
| `people.jsonl` | `qid`, `name`, `born`, `nation`, `position`, `spells`: list of `{club, start, end, loan}` |

- `name`: 1 to 150 characters, the English Wikidata label, at most 150 characters after `TextNormalizer::norm()`
  (`CatalogueSnapshot::NAME_NORM_MAX`, the length of `entity_aliases.alias_norm`; "ß" becomes "ss", "æ" "ae").
- Every `nation`, `stadium` and `club` points at a QID of the matching file.
- `born`, `start`, `end`: a date at Wikidata's precision, `"YYYY-MM-DD"`, `"YYYY-MM"` or `"YYYY"`, or null.
- `position`: `goalkeeper`, `defender`, `midfielder`, `forward` (`App\Enums\Position`) or null.
- `confederation`: `App\Enums\Confederation`, stored in `nations.confederation`.
- `loan`: true when the spell's P1642 (acquisition transaction) is Q2914547 (loan).
- `spells` are sorted by start year (nulls last), start, end (nulls last), club QID number, loan; a club's
  `stadiums` by from_year (nulls last), to_year (nulls last), stadium QID number.
- No transfer fee or market value anywhere.

Where each value comes from (`App\Catalogue\Fetch\CatalogueFetcher`):

- person `nation`: P1532 (country for sport; of several, the only one without an end time), else a single P27
  (citizenship), else null; a nation QID that Wikidata redirects (merged items) stands for its target. `born`: the
  first best P569. `position`: the first best P413 that maps to a group (`PositionResolver`: P279 up to three
  levels, or its reviewed override table; winger Q1369558, winger Q11681748 and inverted winger Q21707087 are
  midfielders by the owner's decision on issue #19, and so are right winger Q114358150 and left winger Q114358158,
  whose walk reaches Q11681748, on `PositionResolver::WALK_OVERRIDES`, one level before forward). `spells`: every non-deprecated P54 statement whose team is a club, with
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
  team, P17 Tanzania and P1532 Zanzibar, is not Tanzania's). The lookup teams only fill in what the P54 teams lack:
  a code when they give none, a confederation when they give none. The lookup runs before clubs and stadiums are
  placed, so Malta, Bahrain and the other nations it gives a code stop the P131 walk.
- `fifa_code`: the first of these that gives a code: the nation's own P3441, the P3441 of its P54 national teams,
  the P3441 of its lookup teams (on Wikidata the codes sit on the national-team items). A code on
  `CatalogueFetcher::NON_FIFA_CODES` (GBR, NCY, MCO: no FIFA member; owner decision on issue #19) never counts, so a
  nation whose own code is one falls back to its teams' codes. Several codes give none, and a code two nations claim
  is dropped from both.
- `confederation`: the confederation (`CatalogueFetcher::CONFEDERATIONS`: UEFA Q35572, CONMEBOL Q58733, CONCACAF
  Q160549, CAF Q168360, AFC Q83276, OFC Q180344; FIFA Q253414 is not one) that the non-deprecated P463 (member of)
  statements of any rank without a P582 (end time) of the nation's P54 national teams (else its lookup teams) or of
  their best P127 (owned by) owners, the national associations, point at: England's team Q47762 is owned by The
  Football Association Q9500, a member of UEFA. A preferred P463 (FIFA, say) does not hide a normal-rank
  confederation membership. Only 5 men's UEFA teams carry P463 themselves (2026-11-29). An ended membership does not
  count (Football Australia's OFC membership ended in 2006). A nation whose teams give none or several is null and
  listed in the report under "No confederation". Dissolved nations keep what Wikidata gives (owner decision on issue
  #19).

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
   to no group, dropped FIFA codes, the nations without a confederation. Keep the Known gaps tables below (positions,
   nations without a confederation, nations without a FIFA code) in line with it; `LiveCatalogueTest` checks the two
   nation tables against `nations.jsonl`. A class that is clearly a senior club or clearly a youth, reserve or national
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
3. Review the git diff of the four files and run the tests (`LiveCatalogueTest` checks the committed files), then
   commit them.

## Measured (2026-11-29, `--min-sitelinks=30`)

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
- `catalogue:sync` into a database with only the content pack: 26.5 s for `CatalogueSeeder` (28.0 s for the whole
  `db:seed --force`, container start included; measured on an earlier snapshot with 3,999 clubs). Loading this
  snapshot over the previous one (issue #17): `CatalogueSeeder` 5.1 s (139 nations, 1 stadium, 1 club and 2 people
  updated, 1 person and 6 spells created, 1 spell deleted). A second `db:seed --force` reports only `unchanged`:
  `CatalogueSeeder` 3.7 s, whole command 5.6 s.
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
- Dissolved nations keep what Wikidata gives (owner decision on issue #19): Czechoslovakia (TCH) gets UEFA, while
  the Soviet Union, East Germany and Yugoslavia have no confederation (below).
- Preferred foot, coaches, honours, competitions, transfer fees and market values are out of scope.

### Nations with a FIFA code and no confederation

None of the nation's national teams, and none of their P127 (owned by) owners, has a current P463 (member of) one of
the six confederations on Wikidata (2026-11-29).

| QID | Nation | Code | Reason |
|-----|--------|------|--------|
| Q334 | Singapore | SIN | Its national teams have no P127 and no P463 |
| Q948 | Tunisia | TUN | The Tunisian Football Federation (Q921559) is a P463 member of FIFA only, not of CAF |
| Q983 | Equatorial Guinea | EQG | Its national teams have no P127 and no P463 |
| Q15180 | Soviet Union | URS | Dissolved; the Football Federation of the Soviet Union (Q2660316) has no P463 |
| Q16957 | East Germany | GDR | Dissolved; its association (Q695987) is a P463 member of the Deutscher Turn- und Sportbund only |
| Q36704 | Yugoslavia | YUG | Dissolved; its national teams have no P127 and no P463 |

### Nations without a FIFA code

| QID | Nation | Reason |
|-----|--------|--------|
| Q145 | United Kingdom | Its own national team (Q918214) has no P3441; England, Scotland, Wales and Northern Ireland hold the codes. The Great Britain women's Olympic team (Q918209, GBR) is a national Olympic team (excluded), and GBR is on `NON_FIFA_CODES` |
| Q235 | Monaco | MCO (Q877555) is on `NON_FIFA_CODES`: the Monegasque Football Federation (Q15091568) has no P463; Monaco is no FIFA member |
| Q23681 | Northern Cyprus | NCY (Q603750) is on `NON_FIFA_CODES`: the Cyprus Turkish Football Federation is no FIFA member |
| Q25230 | Guernsey | The Guernsey and Alderney official teams (Q1478243, Q2610436) have no P3441; no FIFA member |
| Q29999 | Kingdom of the Netherlands | Its lookup teams have no P3441; the Netherlands (Q55) holds NED |
| Q83286 | Socialist Federal Republic of Yugoslavia | Its only lookup team, the Yugoslavia Olympic team (Q8060387, YUG), is a national Olympic team (excluded); Yugoslavia (Q36704) holds YUG |
| Q174193 | United Kingdom of Great Britain and Ireland | Historical state; no national team names it |
| Q695316 | Principality of Schwarzburg-Rudolstadt | Historical state; no national team names it |
| Q713750 | West Germany | Its lookup team (Q6124101) has no P3441; Germany (Q183) holds GER |
| Q756617 | Kingdom of Denmark | No national team names it; Denmark (Q35) holds DEN |
| Q1206012 | German Reich | Historical state; no national team names it |
| Q12257449 | Euskal-Erria | No national team names it |
