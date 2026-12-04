# github-fetch

A committed-format Wikidata snapshot that the GitHub fetches (`catalogue:fetch --source=openfootball|martj42`) resolve
against in `OpenfootballFetchTest`, `Martj42FetchTest` and `CatalogueFetchTest`. The tests copy it to a temporary
`--path` and put `candidates.jsonl` where the Wikidata fetch leaves it (`<runs>/<Ymd-His>/wikidata/candidates.jsonl`).

Built from `../wikidata/wc2022/` (the real fetch's output for the 2022 World Cup: its nations, 34 national teams,
124 people, 264 clubs, competitions, edition and team names, byte for byte) plus hand rows with real Wikidata items,
read from the live API on 2026-12-02 (`wbgetentities`, labels, aliases and P569/P54/P1923/P1346 statements):

- `nations.jsonl`: Hungary (Q28, HUN).
- `national_teams.jsonl`: Hungary men's national football team (Q170561, men, Q28); with its names in `names.jsonl`.
- `names.jsonl`: the English label and aliases of Arsenal F.C. (Q9617), Aston Villa F.C. (Q18711), Tottenham Hotspur
  F.C. (Q18741) and Leicester City F.C. (Q19481), as the club rows of the Wikidata fetch write them.
- `editions.jsonl`: the 2015-16 Premier League (Q19346732, winner Leicester City, P1923 teams cut to those four clubs;
  every ref is the real statement id) beside the 2022 World Cup.
- `team_names.jsonl`: "West Germany" for Q43310 from 1949-05-23 to 1990-10-03, ref the two Q713750 statement ids
  (`team-name-links.json`).
- `candidates.jsonl`: four people the 2022 World Cup squads and goals name that are not among the 124: Niclas Füllkrug
  (Q326159), İlkay Gündoğan (Q161089), Cho Gue-sung (Q69696822), Saleh Al-Shehri (Q7403894), with their real birth
  dates, aliases and national team spell (real statement ids). The people.jsonl keys plus `names`, as the Wikidata
  fetch writes them.
- `identity-overrides.jsonl`: empty (the source's "USA" resolves through the team's alias "USA men's national soccer
  team" without its team phrase; every 2022 name resolves).
- The other files (`people`, `clubs`, `competitions`) are the wc2022 ones; no `stadiums.jsonl` (not read).
- Every line of `nations`, `clubs`, `people`, `national_teams`, `competitions` and `editions` ends with the
  `sitelinks` key, and `candidates.jsonl` has it right before `names`. The value is 40 on every line, a made-up count
  that no recording holds; the wc2022 files do not have the key.
