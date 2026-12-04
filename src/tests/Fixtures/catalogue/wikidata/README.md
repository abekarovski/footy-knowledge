# Recorded Wikidata answers for catalogue:fetch

Recorded on 2026-11-29 and 2026-12-01 from the live Wikidata APIs with the User-Agent
`FootyKnowledge/1.0 (https://github.com/abekarovski/footy-knowledge)`, one request at a time, at least 1 s apart.
`CatalogueFetchTest` and `TeamClassifierTest` serve them through `Http::fake()`; no test reaches wikidata.org.

## entities.json

One `wbgetentities` entity per line (`props=labels|claims|info`, `languages=en`), keyed by QID: the players below
and everything `catalogue:fetch` reads from them (their teams, the teams' home venues, headquarters cities and
countries, the venues' places and the P131 chains above those places, the nations, the position classes up to three
P279 levels, the P31 classes of the teams). Trimmed to what the fetch reads:

- kept: `type`, `id`, `lastrevid`, the English label, and per item only the properties of its role: players P27, P54,
  P413, P569, P1532; teams P31, P17, P115, P159, P571, P1532, P3441; venues P17, P131, P1083, P1619; nations P3441;
  position classes P279; everything else only its label. P641 (sport) only on the third-pass teams. Every item that
  has a P131 on Wikidata also has its P131 statements, for the nation walk of clubs and stadiums. Items added on the
  second recording pass (Gareth Bale and what the fetch reaches from him, the P131 chains, and the teams for
  `TeamClassifierTest` listed below) hold every property the fetch reads (`CatalogueFetcher::READ`);
- per statement only `mainsnak` (`snaktype`, `property`, `datavalue`), `rank` and the qualifiers P580, P582, P585,
  P1532 and P1642; statement ids, hashes, references, other languages and sitelinks dropped. (The recording of
  2026-12-01, below, keeps the statement `id` and the qualifiers P1350 and P1351 too.)

Players: Gareth Bale (Q184586: P1532 Wales, so Wales and its FIFA code WAL are in the nations and Cardiff City, whose
P1532 is England, walks to Wales), Cristiano Ronaldo (Q11571: P1532, P54 to Q267245 and Q7579547, year- and
month-precision spell dates), David Beckham (Q10520: P1532 England while P27 is the United Kingdom, two P1642 Q2914547
loans), Sean Dyche (Q10599: one P27 and no P1532, 38 sitelinks), Emiliano Sala (Q31442: two P27 and no P1532),
Gianluigi Buffon (Q68060: goalkeeper), Alexia Putellas (Q4721366: women's clubs), Salem Al-Dawsari (Q3945419: inverted
winger, a position whose P279 chain reaches no group), Anja Andersen (Q265646: only in the test pack; left-back
without P279, spells at handball teams only). Extra teams for TeamClassifierTest: Q75729, Q12217, Q2593147, Q899189,
Q847623, Q47762, Q865720 (Borussia Dortmund II), Q918044 (Valencia CF Mestalla), Q5131580 (Clemson Tigers men's
soccer), Q170703 (Boca Juniors, P31 sports club only, P641 association football), Q2819143 (A.E.K., multi-sports club
whose football club is Q201584 AEK Athens F.C.), Q18343817 (Portland Timbers 2, on the exclusion list), Q3900679
(Pescara Calcio a 5, football club playing futsal), Q1812607 (Legia Warsaw's multi-sport item, no P641) and Q3091261
(FC Barcelona the company); these were recorded on a third pass with P641 (sport), together with the stadiums, places
and P131 chains `CatalogueFetchTest` reaches from Boca Juniors and AEK Athens F.C. Two items have no English label:
Q12305088 (FC Barcelona's ground of 1901-1905) and Q2946059 (FC Nantes' headquarters location, P159).

Fourth pass (2026-11-29, for the confederations and the national-team lookup of issue #19): every recorded national team (P31 national association football
team, men's or women's national association football team) got its live P127 (owned by) and P463 (member of)
statements, its other statements and `lastrevid` stay as first recorded; added were the teams of
`sparql-national-teams.json` (P31, P17, P127, P463, P641, P1532, P3441), the P127 owners of every national team among
them and among the recorded ones (P31, P17, P463: the national associations, e.g. Q9500 The Football Association,
P463 UEFA Q35572), and the nations the lookup teams name (P1532, else P17) that were not recorded yet, with their
English label and P3441 only. An owner or team that was already recorded only got P127 and P463 added.

Fifth pass (2026-11-29, owner decisions on issue #19): Monaco (Q235, label and P3441), its lookup team Q877555
(Monaco national football team, P3441 MCO, P127 Q15091568) and that owner Q15091568 (Monegasque Football Federation,
no P463), and Q114358158 (left winger, P279 Q11681748 only, like Q114358150 right winger).

Sixth pass (2026-11-29, `CatalogueFetcher::WRONG_STATEMENTS`, review of PR #29): Hill Dickinson Stadium (Q29347805,
P131 City of Liverpool Q1309863, on the list), City of Liverpool (Q1309863, the New South Wales local government
area), New South Wales (Q3224), each with every property the fetch reads, and Australia (Q408) with P17, P131 and
P3441 (it has no P131 and no P3441). Recorded with a generic User-Agent, one `wbgetentities` request per item, at
least 1 s apart. `CatalogueFetchTest` reaches them only from a test pack that names Q29347805 as a stadium.

## sparql-national-teams.json

The answer of `CatalogueFetcher::nationalTeamQuery()` for Norway (Q20), the United Kingdom (Q145), Malta (Q233),
Tanzania (Q924) and Northern Cyprus (Q23681), recorded on 2026-11-29: the teams of a national team class whose P1532
or P17 is one of them. Monaco's row (Q235, team Q877555, MCO on `CatalogueFetcher::NON_FIFA_CODES`) comes from the
same query's answer for the 24 code-less nations of the same day's fetch (the query service rate-limited the recorder
on the fifth pass), cut to `?nation` and `?team`. The fake answers a lookup query with the rows of the nations it asks for, so every other
nation gets no lookup team. Norway is a pack nation no player's P54 reaches; Malta, Tanzania (with the Zanzibar team,
P17 Tanzania, P1532 Zanzibar) and Northern Cyprus (NCY, on `CatalogueFetcher::NON_FIFA_CODES`) are reached only when
a test gives a player that P1532.

## sparql-people.json

The answer of `SELECT ?item ?sitelinks WHERE { VALUES ?item { <the eight players above> } ?item wdt:P106
wd:Q937857 ; wikibase:sitelinks ?sitelinks . }`. Anja Andersen is not in it: she is not a P106 Q937857 item. The
`sitelinks` column lets the fake answer each sitelink shard of the fetch's people queries with the rows inside it.

## Sitelinks queries

`SitelinkCounts::query()` (marked `#footy:sitelinks`) is not recorded: `fakeCatalogueWikidata()` answers every QID it
asks for with 40, or with what its `$sitelinks` argument gives (null leaves the QID out of the answer).

## pack/entities.json

A content pack entities file with two pack people, a pack club, two pack nations and a pack stadium; the other pack
files are not read by the fetch.

## 2026-12-01 recording (issue #24: editions, national teams, spells with apps and goals)

Recorded by the fetch's own trimming (`CatalogueFetcher::trim()`, through `catalogue:fetch --record` code), so the file
holds, per item: `id`, `lastrevid`, the `en` and `mul` labels (`languages=en|mul`), the English aliases and every
statement of `CatalogueFetcher::READ` with its `id`, `rank`, main snak and the qualifiers of
`CatalogueFetcher::READ_QUALIFIERS` (P580, P582, P585, P1532, P1642, P1350, P1351). P2094 (competition class) and P1448
(official name) are statements of `READ`. `CatalogueFetchTest` pins that trimming a recorded item again changes
nothing.

Re-recorded in full on that day (so they carry statement ids, aliases and the new properties): the nine players of
`sparql-people.json` and Anja Andersen, every item whose P31 is a national team class (every national team of the file, women's and youth
teams included; 26 of them gained their P2094 on this pass), Manchester United, FC Barcelona, FC Nantes, FC Girondins de
Bordeaux and Paris Saint-Germain (P1448 with dates), and Q713750 (West Germany, P571 and P576 with statement ids),
Q43310 (Germany), Q154408 (Germany women's team). Every other item of the 2026-11-29 recording is unchanged.

Added for the competitions (all with `languages=en|mul`): the eight competitions (Q9448, Q82595, Q324867, Q15804 (only a
`mul` label), Q13394, Q18756, Q19317, Q260858) and these edition items, each cut so the files stay small:

| Item | What | Cut |
| --- | --- | --- |
| Q19346732 | 2015-16 Premier League (P31 Q27020041) | P1923 to Leicester City, Manchester United, Tottenham |
| Q111134726 | 2022-23 Premier League (P31 Q131459694 only) | P1923 to Manchester City, Manchester United, Arsenal |
| Q106542969 | 2020 Premier League (junk season: no team, no winner) | none |
| Q384900, Q1488480, Q755113, Q1231109 | 1999-2000 Bundesliga, La Liga, Serie A, Ligue 1 | P1923 to 2 or 3 teams |
| Q18740961 | 2016-17 Champions League (class Q123724352, winner only) | none |
| Q330050, Q64547253 | 1999-2000 Champions League (class Q27020041), 2019-20 qualifying phase (53 teams) | P1923 of the second to 3 |
| Q170645 | 2018 World Cup (P1923 are "<Country> at the 2018 FIFA World Cup" items) | P1923 and P527 to 2 |
| Q284163 | 2022 World Cup (P1923 lists 4 of 32 teams) | P527 to groups A and B and Q86670164 |
| Q203851, Q138679595 | 1942 World Cup, 1942 and 1946 World Cups (no team, no winner) | none |
| Q102920 | UEFA Euro 2004 (two P1346 winners, one of them a club) | P1923 to 4 |
| Q15098367 | UEFA Euro 2024 (winner only) | none |

A "cut" removes statements from the recorded item (the other items are as Wikidata held them on 2026-12-01); the
statement ids of what stays are Wikidata's. Their teams, winners, the "at the World Cup" items with the classes that
are subclasses of the national teams, and everything the fetch reached from them were recorded the same way, in
passes until `catalogue:fetch` ran with nothing unrecorded.

## sparql-queries.json

The exact text of every other SPARQL query of the fetch (`CatalogueFetcher::editionsQuery()`, `membersQuery()`) with
the rows Wikidata answered on 2026-12-01 (`results.bindings`), cut:

- editions queries (`?edition wdt:P3450 wd:<competition>`): the rows of the edition items in the table above;
- members queries (`?person p:P54 ... ps:P54 wd:<team>`): the club teams answer only the players of
  `sparql-people.json` that Wikidata lists there (Manchester United: Beckham and Ronaldo; Real Madrid: Ronaldo, Beckham
  and Bale; Juventus: Ronaldo and Buffon; ...), the national teams those and the first two other rows, which become
  candidates. A recorded team that has none answers no row.

`CatalogueFetcher::fifaNationalTeamsQuery()` (every item of the national team classes with a P3441 FIFA code, one
column `?team`) is in the file with no rows: the tests that need a team from it (Malta's men's team Q188782) give the
fake rows of their own. `fakeCatalogueWikidata()` serves a query by its exact text; a query that is not in the file is answered with no rows
and listed as unrecorded, which every run expects to stay empty.

## wc2022/

Committed-format snapshot files (`SnapshotWriter` output: people, clubs, stadiums, nations, national_teams,
competitions, editions, team_names, names) produced by the real `CatalogueFetcher` against live Wikidata on
2026-12-01, narrowed to the 2022 World Cup: the editions query answers only Q284163, the people queries only Lionel
Messi, the members query of a national team only the persons with P1344 (participant in) Q284163 and a P54 at that
team. The candidates it found were then referenced by a squads file, so they are in `people.jsonl` and `names.jsonl`
(a second pass over the first pass's cache). See `wc2022/README.md` for the counts.

## sparql-country-classes.json

The answer of `CountryClasses::query()` (the nations among the asked QIDs whose P31 is, through P279*, under country
Q6256, sovereign state Q3624078, historical country Q3024240, state Q7275 or dependent territory Q161243), recorded on
2026-12-02 for the QIDs the fetch tests ask (`asked`): Norway, Denmark, the United Kingdom, Malta, Monaco, Argentina,
Tanzania, Zanzibar, Northern Cyprus, Bermuda and the items of the nation tests that are no country (Q165199 chili
pepper, Q7003 Dijon, Q8810 Granada, Q12257449 Euskal-Erria, Q57695350 Ireland (a former administrative territorial
entity) and Catalonia Q5705, which has a FIFA code on Wikidata and so stays in the snapshot). `bindings` are the rows
Wikidata answered. `fakeCatalogueWikidata()` answers every class query with the asked QIDs minus the recorded ones that
Wikidata did not answer (its `$countryClasses` argument overrides one QID), so a nation the test makes up is a country
unless it says otherwise.
