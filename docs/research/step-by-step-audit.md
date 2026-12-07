# Step by Step audit (#135)

Audit of `src/database/content/step-by-step-generated.json` before and after #135, produced by
`content:audit-step-by-step --before=<dir with the base file>` (`App\Content\Generation\StepAudit`).

- Before: the file on `origin/main` 2417b8e (516 puzzles, 2026-12-07).
- After: the file written by `content:generate-step-by-step` on the committed catalogue snapshot (273 puzzles).
- The command exits 0 on the new file: 0 rule violations, every `first.candidates` recounted equal and at most 5 (run against a synced
  database; a full snapshot sync inside Pest takes about 10 minutes, so no Pest test does it), no source reference behind a `conflicting` row.
- `db:seed` after the generation: `step_by_step_generated: 14 created, 259 updated, 257 retired`; the published
  generated Step by Step puzzles are 273, equal to the file's count.
- Counts of the Before column of the clue pairs are derived from each old step's type, fact and text (old steps have no
  `keys`); the issue counted 323 player pairs naming the same club or nation, the audit 324 (caps + nt_goals for one
  nation 191, caps + title 87, club + league_goals 46). The difference of one is not tuned away.

## Generator result

```
Wrote 273 puzzles: player 216, club 35, nation 18, stadium 4, competition 0.
Skipped: generic_word 0, given_name 2, hand_written 2, long_name 3, no_first_clue 79, repeated_facts 0, same_first_step 0, too_few_clues 616
```

Candidates per kind (before the skip rules): player 419, club 345, nation 96, stadium 107, competition 8.
Skips are not counted per kind by the command; the sum of the skips is 702 candidates (975 candidates, 273 written).

| Kind | Puzzles before | Puzzles after | Difficulty 1 / 2 / 3 after |
|---|---:|---:|---|
| player | 355 | 216 | 45 / 102 / 69 |
| club | 40 | 35 | 16 / 16 / 3 |
| nation | 27 | 18 | 13 / 2 / 3 |
| stadium | 86 | 4 | 1 / 1 / 2 |
| competition | 8 | 0 | 0 / 0 / 0 |
| total | 516 | 273 | 75 / 121 / 77 |

First clues of the 273 puzzles: 163 player puzzles open with `shirt`, 45 with `two_clubs`, 4 with `tournament_goals`, 4 with
`final_goal`; 34 club puzzles with `result`, 1 with `final`; 17 nation puzzles with `shootout`, 1 with `result`; 4
stadium puzzles with `club_title`. The candidate count of the first clue (`first.candidates`) is 1 for 257 puzzles, 2 for
8, 3 for 5 and 4 for 3.

## Findings

1. **Competition has 0 puzzles.** The competition ladder needs 7 clues of 7 distinct types (one clue per type). The
   8 candidates have 5 or 6 distinct types: the Premier League, Ligue 1, Serie A, Bundesliga and La Liga have `points`,
   `winners`, `result`, `type`, `top_winner` (5); the UEFA Champions League has `final`, `winners`, `result`, `type`,
   `top_winner` (5); the FIFA World Cup and the UEFA European Championship have `final`, `winners`, `result`,
   `top_scorer`, `type`, `top_winner` (6). `runners_up` and `host` are never built: see 4.
2. **Stadium has 4 puzzles (86 before).** Distinct clue types per stadium candidate (107): 4 for 2, 5 for 59, 6 for 37,
   7 for 6, 8 for 3. `club_stage` is never built (4), `club_title` exists for 34 candidates, `in_use` for 23,
   `former_club` for 7. Only candidates with 7 distinct types can be written.
3. **Nation has 18 puzzles (27 before).** Distinct clue types per nation candidate (96): 3 for 38, 4 for 12, 5 for 13, 6
   for 15, 7 for 6, 8 for 6, 9 for 6. `stage`, `exit` and `host` are never built (4). 33 of the 96 candidates
   have no first clue that is true of 1 to 5 nations.
4. **Types with 0 uses in the new file** (their data is empty in the committed snapshot, checked on the synced tables:
   `edition_teams` 8 277 rows, `stage` not null 0; `editions` 511 rows, `host_nation_id` not null 0):
   - club: `stage`
   - nation: `stage`, `exit`, `host`
   - stadium: `club_stage`
   - competition: `runners_up`, `host`, and every other competition type, because there is no competition puzzle
     (`final`, `points`, `winners`, `result`, `top_scorer`, `type`, `top_winner`)
   - player: `caps` (the fallback of `international` for a player without plausible goals)
   The ladders read `edition_teams.stage` (`stage`, `exit`, `club_stage`, `runners_up`) and `editions.host_nation_id`
   (`host`); both columns are empty in the committed snapshot, so those types give no clue.
5. Player: 216 of 355 puzzles remain. `too_few_clues` (616 candidates over all kinds) is the largest skip reason and
   `no_first_clue` (79) the second.
6. "Wore number N at the <year> FIFA World Cup" is used 127 times (479 before), at most once per puzzle.

## Tables

All tables list answer kinds in rows; the Before column is the file on `origin/main`, After the committed file.

#### Puzzles

| | Before | After |
|---|---:|---:|
| player | 355 | 216 |
| club | 40 | 35 |
| nation | 27 | 18 |
| stadium | 86 | 4 |
| competition | 8 | 0 |
| total | 516 | 273 |

#### Puzzles whose first clue is a bare Born in, Played as, Holds or Won caps clue

| | Before | After |
|---|---:|---:|
| player | 355 | 0 |
| club | 0 | 0 |
| nation | 0 | 0 |
| stadium | 86 | 0 |
| competition | 0 | 0 |
| total | 441 | 0 |

#### Pairs of clues stating the same fact

| | Before | After |
|---|---:|---:|
| player | 0 | 0 |
| club | 0 | 0 |
| nation | 0 | 0 |
| stadium | 0 | 0 |
| competition | 0 | 0 |
| total | 0 | 0 |

#### Pairs of clues sharing a key

| | Before | After |
|---|---:|---:|
| player | 394 | 0 |
| club | 0 | 0 |
| nation | 0 | 0 |
| stadium | 183 | 0 |
| competition | 14 | 0 |
| total | 591 | 0 |

#### Pairs of clues where one clue's keys contain the other's

| | Before | After |
|---|---:|---:|
| player | 157 | 0 |
| club | 0 | 0 |
| nation | 0 | 0 |
| stadium | 124 | 0 |
| competition | 0 | 0 |
| total | 281 | 0 |

#### Pairs of clues naming the same edition

| | Before | After |
|---|---:|---:|
| player | 70 | 0 |
| club | 0 | 0 |
| nation | 0 | 0 |
| stadium | 0 | 0 |
| competition | 5 | 0 |
| total | 75 | 0 |

#### Pairs of clues naming the same club, nation, person or stadium

| | Before | After |
|---|---:|---:|
| player | 324 | 0 |
| club | 0 | 0 |
| nation | 0 | 0 |
| stadium | 0 | 0 |
| competition | 9 | 0 |
| total | 333 | 0 |

#### Puzzles with more than one location clue

| | Before | After |
|---|---:|---:|
| player | 0 | 0 |
| club | 0 | 0 |
| nation | 0 | 0 |
| stadium | 65 | 0 |
| competition | 0 | 0 |
| total | 65 | 0 |

#### Puzzles with more clues of one type than allowed

| | Before | After |
|---|---:|---:|
| player | 288 | 0 |
| club | 40 | 0 |
| nation | 0 | 0 |
| stadium | 27 | 0 |
| competition | 8 | 0 |
| total | 363 | 0 |

#### Puzzles without 7 clues

| | Before | After |
|---|---:|---:|
| player | 0 | 0 |
| club | 0 | 0 |
| nation | 0 | 0 |
| stadium | 0 | 0 |
| competition | 0 | 0 |
| total | 0 | 0 |

#### Puzzles with a clue that has not exactly one source

| | Before | After |
|---|---:|---:|
| player | 103 | 0 |
| club | 4 | 0 |
| nation | 27 | 0 |
| stadium | 86 | 0 |
| competition | 3 | 0 |
| total | 223 | 0 |

#### Uses of "Wore number N ... World Cup"

| | Before | After |
|---|---:|---:|
| player | 479 | 127 |
| club | 0 | 0 |
| nation | 0 | 0 |
| stadium | 0 | 0 |
| competition | 0 | 0 |
| total | 479 | 127 |

#### Difficulty 1

| | Before | After |
|---|---:|---:|
| player | 87 | 45 |
| club | 16 | 16 |
| nation | 15 | 13 |
| stadium | 11 | 1 |
| competition | 7 | 0 |
| total | 136 | 75 |

#### Difficulty 2

| | Before | After |
|---|---:|---:|
| player | 152 | 102 |
| club | 19 | 16 |
| nation | 8 | 2 |
| stadium | 27 | 1 |
| competition | 1 | 0 |
| total | 207 | 121 |

#### Difficulty 3

| | Before | After |
|---|---:|---:|
| player | 116 | 69 |
| club | 5 | 3 |
| nation | 4 | 3 |
| stadium | 48 | 2 |
| competition | 0 | 0 |
| total | 173 | 77 |

#### Clue types

| | Before | After |
|---|---:|---:|
| player best_club | 0 | 216 |
| player born | 355 | 212 |
| player caps | 304 | 0 |
| player club | 441 | 211 |
| player club_goals | 0 | 216 |
| player final_goal | 0 | 10 |
| player international | 0 | 7 |
| player league_goals | 107 | 0 |
| player nt_goals | 191 | 0 |
| player position | 355 | 216 |
| player shirt | 608 | 163 |
| player title | 100 | 42 |
| player tournament_goals | 24 | 4 |
| player two_clubs | 0 | 215 |
| club city | 5 | 0 |
| club final | 0 | 10 |
| club founded | 40 | 27 |
| club honour | 76 | 34 |
| club nation | 40 | 0 |
| club place | 0 | 20 |
| club player | 80 | 35 |
| club result | 0 | 34 |
| club runner_up | 0 | 24 |
| club stadium | 39 | 33 |
| club top_scorer | 0 | 28 |
| nation appearance | 27 | 0 |
| nation caps | 27 | 18 |
| nation club | 27 | 18 |
| nation confederation | 26 | 10 |
| nation fifa_code | 27 | 18 |
| nation final | 0 | 14 |
| nation honour | 1 | 7 |
| nation result | 27 | 18 |
| nation scorer | 27 | 6 |
| nation shootout | 0 | 17 |
| stadium capacity | 86 | 3 |
| stadium city | 81 | 0 |
| stadium club | 107 | 3 |
| stadium club_founded | 113 | 4 |
| stadium club_title | 0 | 4 |
| stadium confederation | 62 | 0 |
| stadium former_club | 0 | 2 |
| stadium in_use | 0 | 4 |
| stadium nation | 67 | 0 |
| stadium opened | 86 | 4 |
| stadium place | 0 | 4 |
| competition entrant | 16 | 0 |
| competition result | 16 | 0 |
| competition type | 8 | 0 |
| competition winners | 16 | 0 |

