# Content pack

The live quiz content: every question, puzzle, catalogue entity and Longest Word word that is published. It is
synced into the database by `content:sync` (and by `db:seed`, which runs it through `ContentPackSeeder` on every
deploy). Content changes go only through this directory and a reviewed pull request; never edit puzzles in the
database by hand.

## Files

All files are UTF-8 JSON, 2-space indent, one top-level array. `content:sync` reads only the eight JSON files below;
it never reads `drafts/`.

| File | One entry is |
|------|--------------|
| `entities.json` | a catalogue entity: `qid`, `kind`, `type` (competitions only), `name`, `aliases` |
| `quickfire.json` | a hand-written question: `key`, `context`, `question`, 4 `options`, `answer`, `facts_as_of`, `difficulty`, `tags`, `sources` |
| `quickfire-generated.json` | a generated question with the same fields, written only by a command ([Generated Quickfire items](#generated-quickfire-items)) |
| `connections.json` | a set: `key`, `context`, `title`, `category`, 8 `pairs` (`left`, `right`, `sources`), `facts_as_of` |
| `step_by_step.json` | a puzzle: `key`, `context`, `answer`, `extra_aliases`, 7 `steps` (`text`, `sources`), `facts_as_of` |
| `associations.json` | a puzzle: `key`, `context`, 4 `columns` (`clues`, `answer`, `extra_aliases`, `sources`), `final`, `facts_as_of` |
| `words.json` | a Longest Word word, e.g. `"GOAL"` |
| `scopes.json` | a scope: `slug`, `name`, `kind`, `entity`, `from_year` and `to_year` (era only) |
| `drafts/` | Phase 2 output of `content:draft-*`; not live |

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
  `catalogue:fetch` run in the same pull request. Competitions have no snapshot file; the pack is their only source.
- Puzzle `key`: kebab-case (`[a-z0-9]+(-[a-z0-9]+)*`), at most 150 characters, unique within its file. The key is
  the puzzle's identity in the database (`puzzles.label`): renaming a key retires the old puzzle and creates a new
  one. The two Quickfire files share one set of keys: a key in both is an error. The prefix `gen-` belongs to
  `quickfire-generated.json`: every key there starts with it, and no key in `quickfire.json` does.
- Every QID used in a puzzle file or in `scopes.json` exists in `entities.json`. The one exception is a Quickfire
  item's `tags`, which may also name an entity of the catalogue snapshot ([Quickfire difficulty and
  tags](#quickfire-difficulty-and-tags)).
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

Every published item needs two independent sources, at least one of them primary (tier 1 or tier 2). The one
exception is `quickfire-generated.json` ([Generated Quickfire items](#generated-quickfire-items)).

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
      what the item claims; Wikidata and Wikipedia together are one source. (Not for generated Quickfire items.)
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
