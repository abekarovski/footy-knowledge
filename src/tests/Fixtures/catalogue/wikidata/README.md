# Recorded Wikidata answers for catalogue:fetch

Recorded on 2026-11-29 from the live Wikidata APIs with the User-Agent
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
  P1532 and P1642; statement ids, hashes, references, other languages and sitelinks dropped.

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

## pack/entities.json

A content pack entities file with two pack people, a pack club, two pack nations and a pack stadium; the other pack
files are not read by the fetch.
