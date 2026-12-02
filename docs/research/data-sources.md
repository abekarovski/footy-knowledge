# Data sources of the catalogue

Which football data sources the catalogue may use, which it may not, and what was measured about them. Written for
issue #24 ("Import the catalogue from CC0 sources: matches, goals, careers, identity resolution"). The earlier
investigation file of this name did not exist in the repository; this one is written from the issue, its plan and the
code. How the snapshot files are made and loaded: `src/database/catalogue/README.md`.

Citations: **[issue]** is the body of issue #24 ("Licence decision", "Source facts from the investigation"), **[plan]**
the comment "Revised Implementation Plan" on #24 (section "Measured while planning"), **[owner]** the owner decisions
recorded on #24 (2026-11-29 and 2026-12-01), **[code]** a path in the repository. Measurements are of 2026-11-29 unless
a date says otherwise.

## Decision: CC0 only

The app is private now and may become commercial, so every imported fact must come from a source whose licence allows
commercial use and redistribution, and the database stays fully CC0 [issue]. Three sources are imported, each with the
licence checked at source: Wikidata structured data (CC0), every openfootball repository (CC0-1.0) and
martj42/international_results (CC0-1.0) [issue]. `src/config/catalogue.php` is the allowlist of those three, each with
its licence and licence URL (the GitHub licences read with `gh api repos/<repo>/license` on 2026-12-01); any other
`catalogue:fetch --source` (`football-data`, `transfermarkt`, ...) is refused before a request is made, and the keys
equal the cases of `App\Enums\FactSource` [code: `src/config/catalogue.php`, `src/app/Console/Commands/CatalogueFetch.php`,
`src/app/Enums/FactSource.php`].

| Source | Licence | Role | Why |
|--------|---------|------|-----|
| Wikidata | CC0 | Core: entities, careers, competitions, editions, winners, teams, team names | All structured data of the main and property namespaces is CC0 [code: `src/config/catalogue.php`] |
| openfootball (6 repositories) | CC0-1.0 | Core: league, Champions League, World Cup and Euro matches, goals, squads | CC0-1.0 on every repository [issue] |
| martj42/international_results | CC0-1.0 | Core: men's internationals, goals, shootouts, former names | CC0-1.0 [issue] |
| Wikipedia | CC BY-SA | Verification and identity cross-checks only | Licence not CC0: nothing from it is imported [issue] |
| OpenLigaDB | ODbL | Verification and identity cross-checks only | Licence not CC0: nothing from it is imported [issue] |
| Fjelstul World Cup DB | CC BY-SA 4.0 | Verification and identity cross-checks only | Licence not CC0 [issue]; the GitHub copy only, never the worldcups.ai download (CC-BY-NC-SA) [code: `src/app/Content/Drafting/Datasets.php`] |
| engsoccerdata | GPL | Verification and identity cross-checks only | Licence not CC0: nothing from it is imported [issue] |
| football-data.co.uk | Terms: "private individuals only, NOT commerical" (the site's spelling) | Never imported | No commercial use [issue] |
| StatsBomb / hudl open data | No distribution, no commercial use | Never imported | [issue] |
| FBref | No tools from scraped data | Never imported | [issue] |
| Transfermarkt | Claims copyright | Never imported; Wikidata P2446 link-out only | [issue] |
| worldfootball.net | use=reference | Never imported | [issue] |
| RSSSF | All rights reserved | Never imported | [issue] |

Verification-only sources may be the `evidence` URL of a row in `identity-overrides.jsonl` (Wikipedia and Fjelstul are
named; nothing from them is imported) [plan]. The Fjelstul dataset is pinned in `Datasets::SHAS`
(`jfjelstul/worldcup` at `35a8667f518b07469182ae16d35574dd0e7a00fb`, which `gh api` returned on 2026-12-01), and
`WorldCupData` cross-checks World Cup matches with it [issue; code: `src/app/Content/Drafting/Datasets.php`]. It is
read for checking, never written into the catalogue.

## Pins

The GitHub sources are fetched at a pinned commit SHA, in `App\Content\Drafting\Datasets::SHAS`. The openfootball
heads of 2026-11-29 were written down with the licence field CC0-1.0 on every repository [plan]; `worldcup.json` and
martj42 were already pinned. Re-checked on 2026-12-01 with `gh api repos/<repo>/commits/<sha>` (the full SHA comes
back) and `gh api repos/<repo>/license` (CC0-1.0 on all seven):

| Repository | Pinned commit | Commit date |
|------------|---------------|-------------|
| openfootball/football.json | `e6744429ee395bc86f247348c6184bb08d4eb361` | 2026-09-22 |
| openfootball/england | `9ee7a0c351805c99cc334478a9bf04b7d0432fec` | 2026-10-15 |
| openfootball/worldcup | `25260b1d629c74ade80b5724b0b7e21cd1104458` | 2026-10-21 |
| openfootball/worldcup.json | `516d3825c3bd23fdc298c4014e84bde78f2d4965` (already pinned) | 2026-08-11 |
| openfootball/euro | `88d150a6c8db43925ea327b87e990f653c999b11` | 2026-06-26 |
| openfootball/champions-league | `abfaeddc2ee3d14f99ecc163c9ddb46cb4d67cef` | 2026-07-02 |
| martj42/international_results | `ca84241bb3eed854a1956a2fab442fe4daad40dd` (already pinned, still the head on 2026-11-29) | 2026-11-23 |

Moving a pin is a reviewed change: the file lists in `App\Catalogue\Fetch\GithubFiles` come from the repository trees
at these commits, not from patterns [code: `src/app/Catalogue/Fetch/GithubFiles.php`].

## Wikidata

Core source for everything that is an entity or a career: people, clubs, stadiums, nations, national teams,
competitions, editions (seasons) with winner and teams, and dated team names. Requests are serial with the User-Agent
`FootyKnowledge/1.0 (<contact>)` [issue]. SPARQL lists the QIDs, `wbgetentities` fetches the statements [issue].

Measured [issue, plan]:

- The Premier League has 36 season items, 34 with a winner (P1346), 33 with teams (P1923) and 33 with a top scorer
  (P3279). The World Cup has 45 season items; only 23 are real editions (the others are qualification groups,
  1942/1946 and "The Lost World Cup").
- Junk season item: "2020 Premier League" (Q106542969) has P31 Q27020041 (sports season), the same class as the real
  season Q19346732 (2015-16 Premier League: 20 x P1923, 1 x P1346, P580). It has only P31, P3450, P585 and P641, no
  teams and no winner. A P31 filter alone keeps it, so an edition is kept only when its P31 is in the competition's
  edition classes AND it has a P1923 or a P1346 AND a P580/P582 or a P585.
- 25,926 footballers have a P54 at one of the 51 clubs that ever played in the Premier League; their 51,967 P54
  statements: start date 45,529, end date 43,632, appearances (P1350) 41,710, goals (P1351) 41,611. Most dates are year
  precision stored as `YYYY-01-01`. Appearances and goals are league-only totals. An open spell's end date can be the
  year the data was last updated. The query service timed out at 60 s on a full career count.
- National team items: `TeamClassifier::NATIONAL_CLASSES` (Q6979593, Q135408445, Q23905105) also matches youth teams
  (Italy under-21 Q922698 has P31 Q135408445, Portugal under-21 Q1630430 has Q6979593; both carry a P3441 code).
  P2094 (competition class) separates them: Q43310 Germany men and Q79800 Argentina have Q31930761 "men's association
  football", Q154408 Germany women has Q606060 "women's association football", both under-21 teams have Q44417630
  "men's U21 association football". SPARQL counts: P31 Q135408445 + P2094 Q31930761 + a P3441: 250 teams; P31 Q23905105 +
  P2094 Q606060 + a P3441: 215; P31 Q135408445 + P2094 Q31930761 with no P3441: 97 (former FIFA members such as Serbia
  and Montenegro Q1131732 and Dutch East Indies Q2535606, and non-FIFA sides such as Padania Q43966 and Darfur
  Q3954830). Padania's P1532 is Q505632, not Italy; Darfur's is Q46733.
- Competition labels checked: Premier League Q9448, FIFA World Cup Q19317, UEFA European Championship Q260858,
  Bundesliga Q82595, La Liga Q324867, Ligue 1 Q13394, UEFA Champions League Q18756. Serie A Q15804 has no `en` label,
  only `it` and `mul` "Serie A".
- West Germany: it is the item Q43310 "Germany men's national association football team" (P31 Q135408445), winner in
  1954, 1974 and 1990. Q43310 has a single P1448, `deutsche Fußballnationalmannschaft`, with no qualifiers, and the
  undated en alias "West Germany national football team". martj42 `former_names.csv` (36 rows at ca84241, columns
  `current,former,start_date,end_date`) has no Germany row. The only CC0 date range is on the state item Q713750 "West
  Germany": P571 `Q713750$f6a5e53e-4692-6bca-4b68-d0238ace3c68` = 1949-05-23 and P576
  `Q713750$be683c6d-4640-918a-67d1-47c9ca8b41f4` = 1990-10-03, both precision 11. Owner decision 2: the reviewed
  `src/database/catalogue/team-name-links.json` links Q713750 to Q43310 under the name "West Germany", with those two
  statement ids as `ref`.

## openfootball (CC0-1.0)

Core source for matches, goals and squads. Players are names only, no ids; the same team is spelled differently
between files (with and without the "FC" suffix) [issue]. So every name resolves to a QID through the identity step or
goes on `review.jsonl`.

- `football.json`: Premier League 2010-11 to 2026-27, Bundesliga 2010-11+, La Liga 2012-13+, Serie A 2013-14+, Ligue 1
  2014-15+, Champions League 2011-12 to 2019-20 and 2024-25: results and half-time scores, no scorers [issue]. The
  file `2015-16/en.1.json` has 380 matches and mixes `Arsenal FC`, `Leicester City`, `Tottenham Hotspur`, `Aston
  Villa` [plan]. The 2015-16 table recomputed from it: Leicester City 81, Arsenal 71, Tottenham 70, Aston Villa 17
  [issue].
- `england` (Football.TXT): the Premier League 1992-93 to 2026-27 [issue]; at `archive/1990s/<season>/1-premierleague.txt`
  for 1992-93 to 1999-00 and `<season>/1-premierleague.txt` from 2000-01, in the format `  15:00  AFC Bournemouth  0-1
  (0-0)  Aston Villa` [plan].
- `worldcup.json`: every World Cup 1930-2026; `worldcup-full.json` has line-ups for every match and scorers with
  minutes [issue]. World Cup 2022 at 516d382: 64 matches and 172 goals; goal keys `name`, `minute` (a string, e.g.
  `"90+13"`, `"105+1"`), `penalty`, `owngoal`; names with upper-case surnames (`Niclas FUELLKRUG`, `Ilkay GUENDOGAN`,
  `CHO Guesung`, `SALEH ALSHEHRI`) while the plain `worldcup.json` writes `Cho Gue-sung`; `score` is `[h, a]` or `{"et":
  [..], "p": [..]}` after extra time; line-ups under `lineup[].starter|bench|subs` [plan].
- `worldcup` squads with shirt numbers: `more/<year>_squads.txt` for 2018, 2022 and 2026, `<year>--<host>/squads.txt` for
  earlier years [issue, plan]; lines look like `9, Niclas FUELLKRUG, FW, b. 1993/02/09`. Euro 2024 squads are at
  `2024--germany/squads/<team>.txt` [plan]. (At the pinned commit `more/<year>_squads.txt` exists for every World Cup
  year from 1930, and the importer reads those [code: `src/app/Catalogue/Fetch/GithubFiles.php`].)
- `euro`: every Euro 1960-2024; `champions-league`: 2011-12 to 2025-26 [issue].

## martj42/international_results (CC0-1.0)

Core source for men's internationals [issue]: `results.csv` 50,093 matches 1872-11-30 to 2026-11-17 (columns
`date,home_team,away_team,home_score,away_score,tournament,city,country,neutral`; it has 180 CONIFA rows, for example
`2014-06-01,Iraqi Kurdistan,Arameans Suryoye`), `goalscorers.csv` 47,914 goals (columns
`date,home_team,away_team,team,scorer,minute,own_goal,penalty,assist`), `shootouts.csv` 734 (columns
`date,home_team,away_team,winner,first_shooter`), `former_names.csv` 36 renames with date ranges [issue, plan].

- Scorer coverage: World Cup 982/982 matches, Copa America 803/803, World Cup qualification 8,056/8,090, friendlies
  0/16,720 [issue].
- Scores include extra time and exclude shootouts (martj42 README) [plan]. Own goals sit on the benefiting team in both
  martj42 and openfootball, with the scorer from the other side (Aguerd, Canada-Morocco; Enzo Fernandez,
  Argentina-Australia) [plan].
- `goalscorers.csv` minutes carry no added time: the column never contains `+` in the whole file, so openfootball
  `45+1` is martj42 `45`, and goals match on the minute before `+` [issue, plan].
- World Cup 2022: 172 rows between 2022-11-20 and 2022-12-18 [plan]. `results.csv` has no "West Germany" row; its
  1954-07-04 final is `Germany,Hungary,3,2` [plan].

## Cross-checks

- World Cup 2022 has 172 goals in openfootball and 172 in martj42. With naive name normalisation 157 match on (date,
  surname, minute); the sampled differences are spellings (Guendogan/Gundogan, Fuellkrug/Fullkrug,
  Alshehri/Al-Shehri, Gue-sung/Cho Gue-sung). Identity resolution is the hard part [issue].
- Owner decision 3: the World Cup 2022 check fails when the goal counts differ (172 each) or when any goal is neither
  matched to the same person QID in both sources nor on the review list; a goal on the review list does not fail it
  [issue, owner].
- The 2015-16 Premier League table check (81, 71, 70, 17) is the other reference check [issue].
- Confirmation: a fact is confirmed when two independent sources agree (openfootball + martj42 for international
  goals; openfootball + Wikidata for season winners); a conflict is never written as confirmed [issue].

## Owner decisions on scope

- Decision 5 (2026-11-29): martj42 teams with no Wikidata national team item (non-FIFA sides): their matches are not
  written, they go on the review list and the report counts them [issue].
- 2026-12-01: a match is written when both team names resolve to a senior national team item through an en label, alias
  or override, also without a P3441 (Padania Q43966, Darfur Q3954830); names that do not resolve go on `review.jsonl`.
  Former FIFA members without P3441 (Serbia and Montenegro Q1131732, Dutch East Indies Q2535606) are kept [owner].
- Snapshot size (decision 4): people are the existing 30-sitelink set, plus every person with a P54 at a club in the
  teams of an imported league edition, plus national team players only when a squad, line-up or goal resolves to them;
  the first real fetch reports the size and count per file and the owner accepts or narrows the scope in the PR before
  the snapshot is committed [issue, plan].
- Out of scope: Wikipedia gap-filling, OpenLigaDB, transfer fees and market values [issue].
