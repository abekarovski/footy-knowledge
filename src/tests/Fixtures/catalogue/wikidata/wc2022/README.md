# wc2022

Output of the real `CatalogueFetcher` + `SnapshotWriter` against live Wikidata on 2026-12-01 (wbgetentities with
`languages=en|mul`, SPARQL), narrowed to the 2022 FIFA World Cup so it stays small. Not a test input: it is the
reference for what a real run writes for a tournament edition (editions.jsonl row with a winner and 32 teams from the
group items, national team spells, candidates).

How it was produced: a throwaway wrapper (not committed) subclassed `WikidataClient::sparql()` and answered
- the editions query of the World Cup (Q19317) with Q284163 only, the other competitions' editions queries with no row;
- the people queries (`wdt:P106 ...`, one per sitelink range) with Lionel Messi (Q615) only;
- the members query of a national team with the persons that have P1344 (participant in) Q284163 and a P54 at that
  team.
Everything else (every entity, the national team lookups, the group items of Q284163) came from live Wikidata.
Pass 1 ran against an empty pack directory and found 124 candidates. Pass 2 ran with a temporary
`openfootball/squads.jsonl` that referenced those 124 persons (`{"person": "<qid>"}`), as the GitHub fetch will, so
they are written to `people.jsonl` and `names.jsonl`. Files are the SnapshotWriter output of pass 2.

Issue #88 added `sitelinks` (the last key of every line of the entity files) after that run: `"sitelinks":40` was
appended to every line by hand, it is no Wikidata count. The byte sizes below are those of the run, without it.

| File | Rows | Bytes |
| --- | --- | --- |
| people.jsonl | 124 | 146859 |
| clubs.jsonl | 264 | 45279 |
| stadiums.jsonl | 284 | 33645 |
| nations.jsonl | 47 | 3492 |
| national_teams.jsonl | 34 | 3299 |
| competitions.jsonl | 8 | 589 |
| editions.jsonl | 1 | 2645 |
| team_names.jsonl | 111 | 17538 |
| names.jsonl | 158 | 16541 |

Peak memory of the run: 317 MB. Wikidata answered HTTP 429 with a 120 s Retry-After once (the wrapper waited and
retried the query).
