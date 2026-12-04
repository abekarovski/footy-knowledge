# Content pack

The live quiz content: every question, puzzle, catalogue entity and Longest Word word that is published. It is
synced into the database by `content:sync` (and by `db:seed`, which runs it through `ContentPackSeeder` on every
deploy). Content changes go only through this directory and a reviewed pull request; never edit puzzles in the
database by hand. The generated Step by Step puzzles are here too (`step-by-step-generated.json`,
[below](#generated-step-by-step-puzzles)): `db:seed` syncs them, `content:sync` does not.

## Files

All files are UTF-8 JSON, one top-level array, 2-space indent (`step-by-step-generated.json`: 1 space). `content:sync`
reads only the eight pack files below: not `step-by-step-generated.json`, and never `drafts/`.

| File | One entry is |
|------|--------------|
| `entities.json` | a catalogue entity: `qid`, `kind`, `type` (competitions only), `name`, `aliases` |
| `quickfire.json` | a hand-written question: `key`, `context`, `question`, 4 `options`, `answer`, `facts_as_of`, `difficulty`, `tags`, `sources` |
| `quickfire-generated.json` | a generated question with the same fields, written only by a command ([Generated Quickfire items](#generated-quickfire-items)) |
| `connections.json` | a set: `key`, `context`, `title`, `category`, 8 `pairs` (`left`, `right`, `sources`), `facts_as_of` |
| `step_by_step.json` | a puzzle: `key`, `context`, `answer`, `extra_aliases`, `difficulty`, `tags`, 7 `steps` (`text`, `sources`), `facts_as_of` |
| `step-by-step-generated.json` | a generated Step by Step puzzle; written by `content:generate-step-by-step`, never by hand |
| `associations.json` | a puzzle: `key`, `context`, 4 `columns` (`clues`, `answer`, `extra_aliases`, `sources`), `final`, `facts_as_of` |
| `words.json` | a Longest Word word, e.g. `"GOAL"` |
| `scopes.json` | a scope: `slug`, `name`, `kind`, `entity`, `from_year` and `to_year` (era only) |
| `drafts/` | Phase 2 output of `content:draft-*` and the hand-written Step by Step drafts; not live |

The rules for a Quickfire item hold in both Quickfire files unless one is named. A pack directory without
`quickfire-generated.json` is valid.

### Rules the sync enforces

- `entities.json`: `qid` matches `Q[1-9][0-9]*` and is unique in the file. `kind` is one of `person`, `club`,
  `nation`, `stadium`, `competition`. A `competition` needs a `type` (`competitions.type`): `league`, `cup`,
  `continental`, `international` or `award`; `type` on any other kind is an error. `edition` and `national_team`
  are refused: an edition needs a competition and a season, and a national team a gender, which the pack format
  does not carry (they come from the catalogue snapshot). `name` is at most 150 characters. Each alias has a `type`
  of `nickname`, `short`, `spelling` or `former`; the `name` alias is derived from `name`. No other child
  attributes (no nation, spells, honours or club stadiums).
- `entities.json` owns the name and aliases of its entities. Their child columns (nation, date of birth, position,
  city, capacity...), spells and club stadiums come from the Wikidata catalogue snapshot in
  `src/database/catalogue/` (`catalogue:sync`, run by `db:seed` after this sync), which never renames a pack entity
  or touches its aliases. `catalogue:fetch` puts every person, club, nation and stadium QID here into the snapshot
  under the same kind, and `LiveCatalogueTest` fails until it does: a new entity of those kinds needs a
  `catalogue:fetch` run in the same pull request. The snapshot's `competitions.jsonl` holds only the eight
  competitions of `App\Catalogue\Fetch\Competitions`; for any other (the Ballon d'Or) the pack is the only source.
- Puzzle `key`: kebab-case (`[a-z0-9]+(-[a-z0-9]+)*`), at most 150 characters, unique within its file. The key is
  the puzzle's identity in the database (`puzzles.label`): renaming a key retires the old puzzle and creates a new
  one. The two Quickfire files share one set of keys: a key in both is an error. The prefix `gen-` belongs to
  `quickfire-generated.json`: every key there starts with it, and no key in `quickfire.json` does.
- Every QID used in a puzzle file of the pack or in `scopes.json` exists in `entities.json`. The one exception is
  `tags` (Quickfire and Step by Step), which may also name an entity of the catalogue snapshot ([Quickfire difficulty
  and tags](#quickfire-difficulty-and-tags)); a Step by Step item's `answer` is in `entities.json`.
- `context` (optional, every puzzle file): the QID of what the puzzle is about, e.g.
  `"context": "Q19317"` (FIFA World Cup) on a World Cup question. Its entity is a `competition` or a `club` (a
  context may also be an edition or a national team, which the pack cannot hold); a person, nation or stadium is an
  error, and so is a QID not in `entities.json`. Leave it out (or `null`) when the puzzle is about no one
  competition or club. The sync stores it in `puzzles.context_id` and derives one `puzzle_entities` row with role
  `context`; the player never sees it. Scopes use it: a puzzle whose context is outside a scope is not in it.
- `scopes.json`: `slug` is kebab-case, at most 60 characters and unique; `name` at most 150 characters; `kind` is
  `competition`, `nation`, `club` or `era`; `entity` is the anchor's QID, a competition for `competition` and
  `era`, a nation for `nation`, a club for `club`. An `era` needs `from_year` (an integer year, the first season's
  start year: `1992` takes 1992-93 on) and takes an optional `to_year` of at least `from_year`; the other kinds
  take neither. Which entities and puzzles are in a scope is derived from the catalogue, never listed here.
- Every item has at least 2 `sources`, each `{ "url": "https://...", "note": "optional" }`. An item is one Quickfire
  question, one Connections pair, one Step by Step step or one Associations column.
- Quickfire: a `question` of at most 255 characters; exactly 4 distinct `options`; `answer` is the text of exactly
  one option (compared after normalisation). The sync stores the option's index. No two questions of the two
  Quickfire files are the same after normalisation.
- Quickfire `difficulty` (required): 1, 2 or 3.
- Quickfire `tags` (required): a non-empty list of QIDs, none twice. The sync checks their format only, because it
  does not read the catalogue; `LivePackTest` checks that every live tag is in `entities.json` or in a snapshot
  entity file.
- Connections: exactly 8 pairs and a `category` (one of the six generator categories: `club_stadium`, `club_city`,
  `club_founded`, `player_national_team`, `player_club`, `winner_year`).
- Step by Step: exactly 7 steps. Associations: exactly 4 columns of exactly 4 clues; the column keys A to D follow the
  order in the file.
- Step by Step items: `difficulty` is 1 (easy), 2 (medium) or 3 (hard), set by the reviewer. `tags` is a non-empty
  list of the QIDs of the entities the puzzle involves, each once, the answer among them. The sync checks the tags'
  format only, as for Quickfire; the `answer` and the `context` are in `entities.json`. No two steps of an item are
  equal after `TextNormalizer::norm()`. A key of the form `<kind>-q<number>`, the kind `player`, `club`, `nation`,
  `stadium` or `competition`, is reserved for generated puzzles. The errors name the item: `needs a difficulty`,
  `difficulty must be 1, 2 or 3`, `needs tags`, `tag <value> is not a QID`, `has the tag "<QID>" twice`, `tags must
  include the answer "<QID>"`, `steps <n> and <m> are the same after normalising`, `uses a key reserved for generated
  puzzles`, `needs exactly 7 steps`. Neither `difficulty` nor `tags` is ever sent to the browser.
- Tags decide the scopes of a Step by Step puzzle: each is stored as a `puzzle_entities` row with role `tag`, derived
  from the QIDs in `puzzles.tags` (`App\Puzzles\PuzzleTags`; a tag whose entity is not in the database yet gets its row
  from a later scope resolution). A person, club or national team tag puts the puzzle into every scope that holds that
  entity; a competition tag only into the competition scope of that competition (never an era, club or nation scope);
  nation, stadium and edition tags decide nothing, and the puzzle's other links don't count. A puzzle with a `context`
  is only in scopes that hold the context too. This rule is Step by Step's alone
  (`App\Scopes\ScopeResolver::TAG_DECIDED_GAMES`): a puzzle of another game, tagged or not, and a Step by Step puzzle
  without a tag link is in a scope when it links at least one person, club, national team, competition or edition and
  every one of them is in the scope ([Quickfire tags](#tags)).
- Words: A to Z only, 2 to 12 letters, no duplicates. Longest Word picks its seed words from the 7 to 10 letter
  ones.
- Enough content for every round: at least 10 Quickfire questions (`game.quickfire.questions`, counted over both
  files), at least 1 puzzle in `connections.json`, `step_by_step.json` and `associations.json`, and at least one word
  of 7 to 10 letters.
- A QID already in the database keeps its kind: a pack that changes it is refused (also on `--dry-run` and in
  `db:seed`).
- `facts_as_of` (`YYYY-MM-DD` or `null`) older than `content.stale_after_days` (90) days is a warning, not an error.

### What a change does in the database

- New key: a published puzzle is created.
- Only `facts_as_of`, `context`, `difficulty`, `tags` or (Connections) `category` changed: the row is updated in place,
  also on a played puzzle.
- Content or answer changed on a puzzle nobody has played: updated in place. On a played puzzle: a new published row
  supersedes the old one, which is retired.
- Key removed: the puzzle is retired, never deleted. Word removed: disabled, row kept. A disabled word of another
  source that the pack lists becomes a seed word, and so does an `entity` word, enabled or not (see below).
- Scopes are matched by `slug`: a new slug creates a scope, a changed name, kind, anchor or year updates it in
  place. A scope removed from `scopes.json` is kept in the database (a game may reference it).

## Quickfire difficulty and tags

The player sees neither: both stay on the server.

### Difficulty

1 is easy, 2 is medium, 3 is hard. A round asks 4 easy, 4 medium and 2 hard questions, in that order; when a level
runs short (a scope, a Rematch), another level fills in.

A hand-written item carries the difficulty its author proposes and the reviewer confirms:

| `difficulty` | Who knows the answer |
|---|---|
| 1 | most fans |
| 2 | a regular follower |
| 3 | a dedicated fan |

A generated item's difficulty is computed ([formula](#difficulty-of-a-generated-item)).

### Tags

`tags` lists every entity the question or its answer names: player, club, competition (a league through its
competition), nation, national team, stadium, edition. At least one. A wrong option is never tagged.

A tag is the QID of an entity in `entities.json` or in a snapshot entity file of `src/database/catalogue/`. To find
one:

```bash
grep -lE '"qid": ?"Q615"' src/database/content/entities.json src/database/catalogue/{nations,stadiums,clubs,national_teams,competitions,editions,people}.jsonl
```

Each tag whose entity is in the database gives one `puzzle_entities` row with role `tag`. A tag whose entity is not
there yet gives no row; `scopes:resolve` (also run by `content:sync`, `catalogue:sync` and `db:seed`) adds it once
the entity exists.

Tags place a question in scopes. A question is in a scope when every person, club, national team, competition and
edition it links (tags and `context`) is in that scope; nation and stadium links never decide. So a competition, one
of its editions and a club of that edition put a question in the competition's scope, in its era scope when the
edition's first year is in range, and in the club's scope. A men's national team and its nation put it in that
nation's scope. A match between two national teams is in neither team's nation scope: a France v Argentina result at a
World Cup is in `world-cup` only.

## Generated Quickfire items

`quickfire-generated.json` is written only by `content:generate-quickfire`:

```bash
docker compose run --rm artisan content:generate-quickfire
```

- It runs on a developer machine only (`APP_ENV` `local` or `testing`); servers sync the committed file with
  `content:sync`. It reads the committed catalogue snapshot, `entities.json` and `quickfire.json`, and makes no
  network call. `--catalogue=<dir>` reads another snapshot, `--out=<file>` writes another file. A snapshot with errors
  writes nothing. It prints the number of items per family and per difficulty and of skipped ones per reason.
- Never edit the file by hand. Run the command again after a snapshot refresh and after a change to `entities.json`
  or `quickfire.json`, review the git diff and commit it in a pull request. A wrong item is fixed where it comes from
  (the snapshot or the generator).
- The same snapshot and pack give a byte-identical file: items are sorted by key, options are in a fixed order, and
  there are no timestamps and no randomness. A key is built from the family, QIDs in lowercase and, for a match, its
  date, so a corrected fact changes the item and never its key.
- Only facts with `confirmation` `confirmed` make a question: World Cup and Euro matches with their goals and
  shootouts, edition winners and edition teams. Player careers, clubs and stadiums are not generated: the snapshot has
  no confirmed facts for them.

### Families

| Family | Key | Asks for | Wrong options |
|---|---|---|---|
| result (World Cup and Euro matches) | `gen-result-<date>-<home>-<away>` | the score, after extra time when there was any | nearby scores, never the answer or the 90-minute score |
| winner (an edition) | `gen-winner-<edition>` | who won it | league: the teams placed 2nd to 4th (down to 6th when a position is empty); cup: the losing finalist, then other teams of the edition |
| shootout (World Cup and Euro) | `gen-shootout-<date>-<home>-<away>` | who beat a team on penalties | other teams of the edition, none with a confirmed shootout win over the loser in it |
| scorer (World Cup and Euro) | `gen-scorer-<date>-<team>-<opponent>` | which player scored for a team in a match | players of that team's squad with no goal in the match in either source |
| participant (an edition with a complete team list; not the Champions League) | `gen-participant-<edition>` | which team played in it | teams of the nearest editions of the same competition that neither source lists in this one |

A scorer question is made only when the match's confirmed goals of the team number its score and the match has no
unconfirmed goal of that team. An item is skipped when fewer than 3 wrong options exist, a name is missing, the round
has no phrase, the question is longer than 255 characters or the same question is already asked (a hand-written one
wins, else the lower key). A winner item is also skipped when a hand-written item already covers it: it tags the
edition and has the same answer. In the other families the same answer is another question.

### Fields

- `context` and `facts_as_of` are `null`.
- A club, competition or person has the pack's name, else the snapshot's (a club without a trailing `F.C.` or `FC`).
  A national team is named as `martj42` named it on the date of the match or the edition's start, else after its nation
  in the snapshot.
- `tags`: the competition, the edition, every team and person the question or its answer names, and the nation of each
  national team. Never a wrong option, never a stadium.
- `sources`: one `{url, note}` per catalogue ref of the facts behind the answer, `note` being the ref:

| Ref | URL |
|---|---|
| `<repo>@<sha>:<path>#L<n>` | `https://github.com/<repo>/blob/<sha>/<path>#L<n>` |
| `<repo>@<sha>:<path>#/<pointer>` | `https://github.com/<repo>/blob/<sha>/<path>` |
| `<repo>@<sha>:<path>` (a league table: the whole file) | `https://github.com/<repo>/blob/<sha>/<path>` |
| `Q<n>$<guid>` (a Wikidata statement) | `https://www.wikidata.org/wiki/Q<n>` |

**Exception to the source rule, for generated items only:** their at least 2 `sources` are the catalogue refs above.
They need no tier 1 or tier 2 source, and the two need not be independent in the sense of [Sources](#sources)
(openfootball, `martj42` and Wikidata are one derived group). Every other item, hand-written Quickfire questions
included, follows the full rule.

### Difficulty of a generated item

The score is the sum of four terms (`App\Content\Generation\QuickfireDifficulty`):

| Term | Value |
|---|---|
| Family | winner 0, participant 1, shootout 1, result 2, scorer 2 |
| Competition | World Cup (`Q19317`), Premier League (`Q9448`), Champions League (`Q18756`) 0; any other +1 |
| Age, 2026 minus the year (of the match; for winner and participant the edition's first year) | 0 to 8: 0; 9 to 30: +1; over 30: +2 |
| Wikidata sitelinks of the popularity entity | 100 or more: -1; 40 to 99: 0; under 40: +1; no count: 0 |

| Score | `difficulty` |
|---|---|
| 1 or less | 1 (easy) |
| 2 or 3 | 2 (medium) |
| 4 or more | 3 (hard) |

The popularity entity is the less linked of the two teams (result, shootout; a team without a count is left aside),
the answer (winner, participant) or the scorer (scorer). The counts come from `src/database/catalogue/sitelinks.jsonl`. The year 2026 is fixed in the code
(`REFERENCE_YEAR`), so a rerun gives the same file; raising it is a deliberate regeneration.

### Longest Word: words that are not in `words.json`

`words.json` is not the whole football list. The names of footballers, clubs and nations (family names such as
DELPIERO and one-word names such as BRAZIL or LIVERPOOL) are derived from the catalogue snapshot into `lexicon_words`
with source `entity` (`App\Lexicon\EntityLexicon`, rules in the project's `CLAUDE.md`), after every `content:sync`,
`catalogue:sync` and `db:seed`, and by `lexicon:derive`. Don't add such a name to `words.json` only to have it
accepted. They are accepted answers and can be the computer's word, but never seed a board: add a name here when a
board should be drawn from it. The row then becomes a seed word; removed again, it goes back to being an `entity`
word when the catalogue derives it, and is disabled when not. For a person, club or nation of `entities.json` the
derivation takes the pack's name and aliases, so a new one-word alias of a notable entity is accepted too.

## Sources

Every published item needs two independent sources, at least one of them primary (tier 1 or tier 2). The only
exceptions are `quickfire-generated.json` ([Generated Quickfire items](#generated-quickfire-items)) and the
[generated Step by Step puzzles](#generated-step-by-step-puzzles).

- Tier 1, the organiser: FIFA, UEFA, the league bodies, France Football (Ballon d'Or).
- Tier 2: the club or the national federation.
- Derived group, counts as one source between them because they copy from each other: Wikidata, Wikipedia,
  openfootball, martj42/international_results, the Fjelstul World Cup Database. Link a Wikidata revision
  (`https://www.wikidata.org/w/index.php?title=<QID>&oldid=<revision>`) or a Wikipedia revision
  (`https://en.wikipedia.org/w/index.php?title=<Article>&oldid=<revision>`), not the moving article.
- Facts that are not organiser data (a hairstyle, a nickname in the press) use a dated report from a reliable outlet
  or a dated photo page; say so in the source `note`.

How a source may be used:

- Fetched by script (the source URL is stored): Wikidata (CC0), openfootball and martj42 at a pinned commit (CC0),
  the Fjelstul database's GitHub copy (CC-BY-SA 4.0, attribution required; the worldcups.ai download is
  CC-BY-NC-SA and is not used).
- Read by a person only, URL stored, nothing copied, never fetched by a script or tool: UEFA, FIFA, FBref, RSSSF,
  club and federation sites. A web search may find the URL of such a page; the page itself is opened by a person, and
  the reviewer opens it before approving. A tool checks the fact on a Wikidata or Wikipedia revision instead.
- Never used: Transfermarkt, StatsBomb, Sportmonks, football-data.org, football-data.co.uk, engsoccerdata.
- Hand-written Quickfire items cite no FBref, RSSSF or worldfootball.net page, and no source that is never used.
  Each also has at least one source outside Wikidata, Wikipedia and GitHub (`LivePackTest` checks the hosts).

## Reviewer checklist

Every content pull request is approved by a second person, who checks each changed item:

- [ ] Two independent sources, one of them tier 1 or tier 2. Open the tier 1 or 2 page yourself and confirm it says
      what the item claims; Wikidata and Wikipedia together are one source. (Not for generated Quickfire items or
      generated Step by Step puzzles.)
- [ ] Quickfire: the answer is right and the other three options are wrong.
- [ ] Quickfire: `difficulty` fits the [guidance](#difficulty).
- [ ] Quickfire: `tags` name every entity of the question and the answer, each with the right QID, and no wrong option.
- [ ] A new Quickfire item cites no FBref, RSSSF or worldfootball.net page.
- [ ] `quickfire-generated.json`: it is the unedited output of `content:generate-quickfire`; spot check 20 changed
      items against their sources (question, answer, the three wrong options, difficulty, tags).
- [ ] Aliases are reviewed like answers. An over-broad alias turns a wrong guess into a right one: a one-word alias
      matches any word of a guess, so a short or common alias (`Gigi`, `Kylian`) also accepts other players.
- [ ] Entity QIDs: the Wikidata item's English label and "instance of" fit the name and `kind`
      (`content:sync --check-qids` warns on a mismatch, and on a QID that Wikidata redirects to another item).
- [ ] Clues and questions are written fresh in English. No text copied from Wikipedia (CC BY-SA 4.0) or any other
      site.
- [ ] Facts that can change carry `facts_as_of`: active players' negative facts ("never won ..."), records held by
      active players, current clubs and stadiums, growing counts ("most titles").
- [ ] Associations keyword groups are English, lowercase and as narrow as they can be.
- [ ] `content:sync --dry-run` passes and its report shows only the expected changes.

### Moving an item from `drafts/` into a live file

1. Open the tier 1 or tier 2 page for the item yourself and add its URL to `sources` next to the Wikidata or dataset
   source the draft carries.
2. Write the question, clue or step fresh in English.
3. Review the entity's aliases; add only aliases that can't be mistaken for someone or something else.
4. Add `facts_as_of` when the fact can change, and to a Quickfire item its `difficulty` and `tags`.
5. Move the item into the live file under a new kebab-case key, add any new entity to `entities.json`, and delete
   it from the draft.
6. Run `content:sync --dry-run`, then open a pull request (the template has the checklist).

### Moving a Step by Step draft

`drafts/step-by-step-players.json` (players) and `drafts/step-by-step-teams.json` (clubs, nations, stadiums,
competitions) hold hand-written puzzles that wait for their tier 1 or tier 2 sources: their `sources` are catalogue
pages only, and each step has a `check` note that says what to confirm. An item also has `kind`, `name` and
`entities`, the `entities.json` entries the move needs. To move one:

1. Read the tier 1 or tier 2 page for each step yourself, confirm the `check` note and add the page's URL to the
   step's `sources`. Rewrite or replace a clue the page doesn't bear out. Review `difficulty`, `tags` and
   `extra_aliases`.
2. Drop `kind`, `name` and `entities` from the item and `check` from every step, and move the item into
   `step_by_step.json`.
3. Add its `entities` to `entities.json`, skipping a QID that is already there (another draft may have added it).
   The answer has to be there; a tag may also name an entity that is only in the catalogue snapshot, such as a
   national team, which the pack cannot hold.
4. Run `content:sync --dry-run`, then `content:sync`, `catalogue:sync` and `content:generate-step-by-step`, and
   review the diff: the generator skips a hand-written answer, so the generated puzzle of that answer leaves the
   file, and the next `db:seed` retires it.
5. Open a pull request. `src/tests/Feature/Content/StepByStepPlayerDraftsTest.php` and
   `StepByStepTeamDraftsTest.php` are temporary: they check the number of drafts in each file and the drafts'
   `entities` against `entities.json`, so a partial move changes them, and each goes with its drafts file.

## Generated Step by Step puzzles

`step-by-step-generated.json` is written by `content:generate-step-by-step` from the synced catalogue tables and the
content pack, committed, and never edited by hand. Nothing is generated at runtime, the command sends no request, and
the same database and pack give a byte-identical file. It is a JSON list sorted by kind (player, club, nation,
stadium, competition), then QID number. An item has `key` (`<kind>-q<QID number>`, so a regeneration keeps the key of
every puzzle that stays), `kind`, `answer` (QID), `name` (the stored entity name, the round's answer),
`extra_aliases`, `difficulty`, `tags` and 7 `steps` (`text`, `sources` of `url` and `note`); no `context` and no
`facts_as_of`.

Regenerate in the same pull request after a change to the catalogue snapshot, `entities.json`, `step_by_step.json`,
the generator (`src/app/Content/Generation/`) or `content.step_by_step`:

```bash
docker compose run --rm artisan content:sync                      # the pack's names and aliases
docker compose run --rm artisan catalogue:sync                    # the snapshot's facts
docker compose run --rm artisan content:generate-step-by-step     # --path=<dir> writes the file elsewhere
```

Then review the git diff and commit. The command refuses (non-zero exit, no file) a database whose last catalogue sync
was not of the current snapshot, `entities.json` and sync code, and a pack with errors. It prints the puzzles per kind
and the candidates it skipped per reason.

`db:seed` syncs the file (`StepByStepGeneratedSeeder`, after the pack and catalogue syncs). A format error, an answer
or tag that is not a stored entity, or an answer whose kind or name differs from the stored one stops the seed before
any generated puzzle is written. Puzzles are matched by key among those of source `generated`: a new key is published,
a change is applied as for a pack puzzle (above), a key that left the file is retired. Pack puzzles are not touched,
and `content:sync` never touches generated ones.

### Two exceptions, for generated puzzles only

- Sources: a clue needs one source, built from the catalogue's source references. No second source and no tier 1 or
  tier 2.
- Entities: an answer and its tags may name any entity of `entities.json` or of the catalogue snapshot.

### Facts and sources

- A clue uses only facts with confirmation `single` or `confirmed`, or catalogue columns that carry none. A
  `conflicting` fact is never used, nor a fact a conflicting row contradicts.
- A fact row cites its source and its second source when it has one: a Wikidata statement as the item's page, an
  openfootball or martj42 line as the file at the pinned commit. A plain column (born, founded, city, capacity...)
  cites the subject's Wikidata page, and the note names the property. A count over several rows cites one of them and
  says `(1 of <N> rows)`. A clue nothing can be cited for is dropped.
- A "played for" clue needs a spell with a start and an end year; goals and caps need an ended spell. A clue names an
  edition only when the edition's last year is before the newest retrieval year of the spells, honours, edition teams
  and goals.
- Spells longer than 30 years are not used. Player and club clues also leave out a spell that started before the
  person was born.
- A league or national team goal count is stated only when the row has appearances, the goals do not exceed them, a
  goalkeeper has at most 5 and a defender or midfielder at most half the appearances. A goalkeeper's tournament count
  over 5 is not stated.
- A club's founding year is not given when it is later than an edition the club won or reached the final or
  semi-finals of.
- No clue states a number of titles or a total over a competition's editions: the snapshot misses the 1999-2000
  Champions League.
- A stadium is an answer only with a capacity above 0 or an opened year (some stadium entities are cities).

### Popularity threshold and difficulty

Popularity is the Wikidata sitelink count in `entities.sitelinks`, which `catalogue:sync` loads from the `sitelinks`
key of the snapshot's entity lines (not from `sitelinks.jsonl`, the signal of the Quickfire difficulty); a nation uses
the count of its men's national team. An answer below its kind's threshold, or without a count, gets no puzzle. The
difficulty of the others is 1 plus the number of its kind's tiers the count is below. Both are `content.step_by_step`
(`src/config/content.php`, `min_sitelinks` and `tiers`). The player threshold also decides which people a club or
nation clue may name.

| Kind | Threshold | 1 (easy) | 2 (medium) | 3 (hard) |
|------|-----------|----------|------------|----------|
| player | 50 | 100 or more | 70 to 99 | 50 to 69 |
| club | 50 | 100 or more | 70 to 99 | 50 to 69 |
| nation | 60 | 90 or more | 75 to 89 | 60 to 74 |
| stadium | 30 | 60 or more | 45 to 59 | 30 to 44 |
| competition | 80 | 100 or more | 80 to 99 | none |

### Clues, hardest first

Every kind has a ladder; rank 1 is the hardest. "Least known" and "best known" mean the fewest or most sitelinks of
the entity the clue names (ties: lower QID number, then earlier year); where several facts fit a rank, the least known
one is taken unless the table says best known. A national team is named by its nation, a spell of one year reads
`in <year>`.

| Rank | Player | Club | Nation (its men's national team) | Stadium | Competition |
|------|--------|------|----------------------------------|---------|-------------|
| 1 | `Played for <club> from <a> to <b>`: least known club, never the best known one | `<person> played for them from <a> to <b>`: least known person | `<person> won <n> caps for them`: least known person with one spell at the team | `Holds <n> spectators` | `<team> were runners-up in <season>`: up to 2 |
| 2 | `Born in <year>` | `Founded in <year>` | `Played at the <season> <competition>`: up to 2 it did not win | `Opened in <year>` | `Won by <team> in <season>`: each team's first win, up to 6 together with rank 1 |
| 3 | as rank 1: another club | `Reached the final of the <season> <competition>` (or `semi-finals`): up to 2 it did not win | `Won the <season> <competition>`: up to 2 | `Home of a club founded in <year>`: up to 2 | by type: `Contested by national teams`, `Contested by clubs from across a continent`, `Contested by clubs from <nation>` (league), `A knockout competition for clubs from <nation>` (cup) |
| 4 | `Wore number <n> at the <season> <competition>` | `Won the <season> <competition>`: up to 2 | `A member of <confederation>` | `Located in a <confederation> country` (`an AFC`, `an OFC`) | |
| 5 | `Scored <n> goals at the <season> <competition>`: up to 2, own goals aside | `Based in <city>` | `Home of <club>`: best known | `Located in <nation>`: the stored one, else the one all its clubs share | |
| 6 | `Scored <n> league goals for <club>`: a club with one spell only | `A club from <nation>` | as rank 1: best known, another person | `Located in <city>` | |
| 7 | `Played as a <position>` | `Plays its home games at <stadium>`: current, best known | `Its FIFA code is <code>` | `Home of <club>`: up to 2, best known | |
| 8 | `Scored <n> goals for <nation>` | as rank 1: best known, another person | | | |
| 9 | `Won <n> caps for <nation>` | | | | |
| 10 | as rank 1: best known club | | | | |

A player's goals and caps for a nation (ranks 8 and 9) come from the national team with the most caps, only when the
player has one spell there. The competition type clue's nation is the competition's nation (`competitions.nation_id`;
a league or cup without one has no such clue, an award none at all). The catalogue stores no stage of an edition
(`edition_teams.stage` is null), so the final, semi-final and runners-up clues stay empty; nothing is derived in their
place.

Clues are ordered by rank, then the sitelinks of the entity they name (fewest first), then text; of clues with the
same words after `TextNormalizer::norm()` one stays. Of more than 7 the first four and the last three are kept; a
candidate with fewer than 7 gets no puzzle.

### Accepted answers

A guess is matched as in every Step by Step round (`AnswerMatcher::isName()`), against the name, the stored aliases
and the item's `extra_aliases`:

- player: the family name, also when another player shares it: the last word of the name with the particles right
  before it (`da das de del della den der di do dos du la le ten ter van von`), never the first word; a trailing
  `Júnior`, `Junior`, `Jr`, `Filho`, `Neto` or `Sobrinho` is dropped first. For a player of China, North or South
  Korea, Vietnam, Taiwan, Hong Kong or Macau the first word. A name of one word adds nothing.
- club: the name without legal forms (`FC`, `AC`...), numbers, initials and words such as `Football Club`, at least
  4 letters.
- stadium: the name without stadium words, connectors and particles at its ends: two or more words, or one of at least
  5 letters.
- competition: `World Cup`; `Euro`, `Euros`, `European Championship`; `Champions League`, `European Cup`;
  `English Premier League`; `LaLiga`.
- nation: nothing more.

No short form is added that is accepted already or is a nation's name (club, stadium), nor a club or stadium short
form that is generic: made of generic words only, or taken by a guess of one such as `City` or `Park` (the lists are
in `App\Content\Generation\StepPuzzles`). A short form two clubs or two stadiums share goes to the better known one.
Stored aliases stay accepted as they are, generic words many clubs share (`City`, `United`) included.

A clue never gives the answer away: it is dropped when it shares a word with the answer's name, stored aliases or
extra aliases, or when 1 to 4 words in a row of it would be accepted as the answer (`Seville` for Sevilla). Exempt
from the shared word rule:

- connectors `a an and at by for from in of on the to with`;
- particles and articles `da das de del della der di do dos du e el i la las le les los van von y`;
- club legal forms (`NameForms::CLUB_FORMS`) `fc afc cf fk sk sc ac as ss ssc pfc pae sfp cd sd ud rc rcd us usd asd
  ssd`, and `club`, `football`;
- stadium words `stadium stadion stadio estadio estade stade arena park ground field national nacional olympic
  olimpico olympique municipal`.

A candidate is skipped when the answer is already in `step_by_step.json` (`hand_written`), its first clue is the first
clue of another puzzle (`same_first_step`), it has too few clues (`too_few_clues`), a player's given name alone would
be accepted (`given_name`), a club's or stadium's stored spellings would accept `FC` or `Stadium` (`generic_word`), or
every accepted spelling has more than 4 words, so no guess could be taken (`long_name`).

### Tags

The generator tags the answer, a nation's men's national team, and what the kept clues name: a club, stadium, nation or
national team, and the competition of an edition (a national team goals or caps clue: the national team and its
nation). No person is tagged but the answer.

## Commands

```bash
docker compose run --rm artisan content:sync --dry-run                # validate, print what would change, write nothing
docker compose run --rm artisan content:sync --dry-run --check-qids   # also compare entities with Wikidata
docker compose run --rm artisan content:sync                          # write the changes
docker compose run --rm artisan content:generate-quickfire            # local only: rewrite quickfire-generated.json
docker compose run --rm artisan lexicon:derive --dry-run              # report the entity words that would change
docker compose run --rm artisan db:seed --force                       # what a deploy runs (includes the sync)
```

`--check-qids` sends requests to Wikidata with the User-Agent `FootyKnowledge/1.0 (<contact>)`: the contact is
`CONTENT_CONTACT_EMAIL` from `docker/env/artisan.env` when set, else `https://github.com/abekarovski/footy-knowledge`.
When Wikidata still fails after the client's retries, it prints `Wikidata check failed: <message>`, syncs nothing
and exits non-zero. `--path=<dir>` syncs another pack directory instead of this one.
