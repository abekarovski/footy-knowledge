# Content pack

The live quiz content: every question, puzzle, catalogue entity and Longest Word word that is published. It is
synced into the database by `content:sync` and by `db:seed` on every deploy (`ContentPackSeeder` for the
hand-written files and `quickfire-generated.json`, `GeneratedContentSeeder` for `associations-generated.json`, which
needs the catalogue's entities). Content changes go only through this directory
and a reviewed pull request; never edit puzzles in the database by hand. The generated Step by Step puzzles are here
too (`step-by-step-generated.json`, [below](#generated-step-by-step-puzzles)): `db:seed` syncs them
(`StepByStepGeneratedSeeder`), `content:sync` neither syncs nor validates them.

## Files

All files are UTF-8 JSON, one top-level array, 2-space indent (`step-by-step-generated.json`: 1 space). `content:sync`
reads only the JSON files below, `step-by-step-generated.json` aside (the other generated ones when they exist: a pack
without them is valid); it never reads `drafts/`.

| File | One entry is |
|------|--------------|
| `entities.json` | a catalogue entity: `qid`, `kind`, `type` (competitions only), `name`, `aliases` |
| `quickfire.json` | a hand-written question: `key`, `context`, `question`, 4 `options`, `answer`, `facts_as_of`, `difficulty`, `tags`, `sources` |
| `quickfire-generated.json` | a generated question with the same fields, written only by a command ([Generated Quickfire items](#generated-quickfire-items)) |
| `connections.json` | a set: `key`, `context`, `title`, `category`, 8 `pairs` (`left`, `right`, `sources`), `facts_as_of` |
| `step_by_step.json` | a puzzle: `key`, `context`, `answer`, `extra_aliases`, `difficulty`, `tags`, 7 `steps` (`text`, `sources`), `facts_as_of` |
| `step-by-step-generated.json` | a generated Step by Step puzzle; written by `content:generate-step-by-step`, never by hand |
| `associations.json` | a puzzle: `key`, `context`, `difficulty`, `tags`, 4 `columns` (`clues`, `answer`, `extra_aliases`, `sources`), `final`, `facts_as_of` |
| `associations-generated.json` | a generated Associations puzzle: `key`, `difficulty`, `tags`, 4 `columns` (`answer`, `name`, `clues`, `extra_aliases`, `sources`), `final`, `facts_as_of` (see "Generated items") |
| `words.json` | a Longest Word word, e.g. `"GOAL"` |
| `scopes.json` | a scope: `slug`, `name`, `kind`, `entity`, `from_year` and `to_year` (era only) |
| `drafts/` | output of `content:draft-*` and the hand-written Associations (`associations-<theme>.json`) and Step by Step (`step-by-step-players.json`, `step-by-step-teams.json`) drafts; not live |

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
  the puzzle's identity in the database (`puzzles.label`, per game and source): renaming a key retires the old puzzle
  and creates a new one. The two Quickfire files share one set of keys: a key in both is an error. The prefix `gen-`
  belongs to `quickfire-generated.json`: every key there starts with it, and no key in `quickfire.json` does. A key of
  `associations-generated.json` is not a key of `associations.json` either.
- Every QID used in a puzzle file of the pack or in `scopes.json` exists in `entities.json`. The exceptions are the
  `tags` of a Quickfire or Step by Step item, which may also name an entity of the catalogue snapshot ([Quickfire
  difficulty and tags](#quickfire-difficulty-and-tags)), and `associations-generated.json` (see "Generated items"). A
  Step by Step item's `answer` is in `entities.json`.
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
  question, one Connections pair, one Step by Step step or one Associations column. The one exception: a column of
  `associations-generated.json` needs at least 1 (see "Generated items").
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
- Associations `difficulty` is required: the integer 1 (easy), 2 (medium) or 3 (hard). In `associations.json` the
  reviewer sets it. Quickfire and Step by Step have their own; `connections.json` carries none.
- Associations `tags` is required: a non-empty list of QIDs, none listed twice, naming the entities the puzzle
  involves. In `associations.json` every tag is in `entities.json` (a person, club, nation, stadium or competition).
  The sync stores the QIDs in `puzzles.tags`, and a `puzzle_entities` row with role `tag` is derived for each tag that
  is a stored entity.
  Scope membership counts person, club, national team, competition and edition links, tags like answers and context: a
  puzzle is in a scope when it has at least one such link and every one is in the scope. Nation and stadium tags never
  decide it. The player never sees `difficulty` or `tags`.
- Associations clue A1 (the first clue of the first column) is unique across `associations.json` and
  `associations-generated.json`, compared after normalisation.
- Words: A to Z only, 2 to 12 letters, no duplicates. Longest Word picks its seed words from the 7 to 10 letter
  ones.
- Enough content for every round: at least 10 Quickfire questions (`game.quickfire.questions`, counted over both
  files), at least 1 puzzle in `connections.json`, `step_by_step.json` and `associations.json`, and at least one word
  of 7 to 10 letters.
- A QID already in the database keeps its kind: a pack that changes it is refused (also on `--dry-run` and in
  `db:seed`).
- `facts_as_of` (`YYYY-MM-DD` or `null`) older than `content.stale_after_days` (90) days is a warning, not an error
  (not for `associations-generated.json`: its date is the catalogue's).

### What a change does in the database

- New key: a published puzzle is created (`puzzles.source` `seed` for a hand-written file and for
  `quickfire-generated.json`, `generated` for `associations-generated.json`).
- Only `facts_as_of`, `context`, `difficulty`, `tags` or (Connections) `category` changed: the row is updated in place,
  also on a played puzzle.
- Content or answer changed on a puzzle nobody has played: updated in place. On a played puzzle: a new published row
  supersedes the old one, which is retired.
- Key removed: the puzzle is retired, never deleted (each file retires only the puzzles of its own game and source, so
  never a generated Connections puzzle, which `content:generate-connections` owns; an absent
  `associations-generated.json` retires nothing). Word removed: disabled, row kept. A disabled word of another source
  that the pack lists becomes a seed word, and so does an `entity` word, enabled or not (see below).
- A generated item that names a QID not stored in the database is reported as `skipped`; its existing puzzle, if any,
  stays as it is. The other items are synced.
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

## Generated items

`associations-generated.json` holds Associations puzzles built from the catalogue. Only
`content:generate-associations` writes it, so a hand edit is overwritten by the next run. Nothing is generated at
runtime and nothing is written to `drafts/`.

### Exceptions to the pack rules

Two written exceptions, for generated items only:

1. Sources: 1 `sources` entry per column, taken from catalogue source refs, is enough. The rule of two independent
   sources with one of tier 1 or tier 2 does not apply. Nor is a generated column held to
   `content.primary_domains`.
2. QIDs: a column `answer` and a tag may name any entity of the catalogue snapshot (`src/database/catalogue/`), not
   only one in `entities.json`. `content:sync --check-qids` does not check them.

Besides the column, clue, final and `keyword_groups` rules above, the sync refuses a generated item with a tag or
answer that is not a QID, a column without a `name` (at most 150 characters), a `context`, or a key that
`associations.json` also has.

### Running the generator

```bash
docker compose run --rm artisan db:seed --force                       # the database must hold the committed snapshot
docker compose run --rm artisan content:generate-associations         # rewrite associations-generated.json
```

- Run it on a developer machine after every catalogue snapshot refresh, then review the git diff in a pull request.
- It reads only database tables, the snapshot's `sitelinks.jsonl`, the previous output file, `associations.json` and
  `drafts/associations-*.json` (for their A1 clues). It writes nothing to the database and makes no HTTP request.
- `--snapshot=<dir>` names the snapshot the database was synced from (default `content.catalogue_path`), `--out=<file>`
  the output file (default `associations-generated.json` in `content.path`), which is also the previous output file.
- It exits 1 and writes nothing when the database was not synced from the snapshot ("The database was not synced from
  the catalogue snapshot in <dir>: run catalogue:sync first. Nothing was written."), when the snapshot has no
  `sitelinks.jsonl` ("<dir>/sitelinks.jsonl is missing: … Nothing was written."), and when the previous output file,
  `associations.json` or an Associations draft is not a JSON list ("<path> is not valid JSON (…). Nothing was
  written." or "<path> is not a JSON list. Nothing was written.").
- The file has the pack's JSON layout (`App\Content\Drafting\DraftWriter::encode()`) and its items are sorted by key.
  The same database and files give the same bytes.
- It prints one line per kind (`<kind>: <n> puzzles (<kept> kept, <new> new)`, kept meaning its key was in the previous
  file), then `difficulty 1: a, 2: b, 3: c` and `total: N`.

### Which facts are used

- An entity is eligible when it has a QID and its Wikidata sitelink count is at least the popularity threshold, 30
  (`content.associations.min_sitelinks`). The count is read from `sitelinks.jsonl` of the snapshot directory (the file
  `catalogue:fetch` writes, which `catalogue:sync` does not load); a QID the file lacks counts 0, so it is not
  eligible. Every answer, every link entity and every entity a clue names is eligible.
- A row of `spells` (role player), `squads`, `honours` or `club_stadiums` is used only with `confirmation` empty,
  `single` or `confirmed`, never `conflicting`, and only when the entities it joins are eligible.
- These entity columns carry no confirmation and are used as they are: `people.born_year`, `nation_id`, `position`;
  `clubs.nation_id`, `city`, `founded_year`; `stadiums.nation_id`, `city`, `capacity`, `opened_year`;
  `nations.confederation`, `fifa_code`; `national_teams.nation_id`, `gender`; `editions.competition_id`, `last_year`.
- What football calls a nation is read from the names of its men's national teams, eligible or not ("<name> national
  football team", "<name> men's national soccer team" and the like).

### Link kinds

Every puzzle has one link kind, which is also its key prefix. Its 4 answers are distinct and each satisfies the link.

| Kind | 4 answers | Link | Anchor in the key |
|------|-----------|------|-------------------|
| `club` | people | a player spell, not a loan, at one club | club QID |
| `nation-players` | people | players of one nation (`people.nation_id`) | nation QID |
| `nation-clubs` | clubs | clubs of one nation | nation QID |
| `nation-stadiums` | stadiums | stadiums of one nation | nation QID |
| `winners` | clubs or men's national teams | each won an edition of one competition that has final keys (below) | competition QID |
| `squad` | people | the squad of one club or national team at one edition of such a competition | `<edition QID>-<team QID>` |
| `born` | people | same birth year and position | `<year>-<position>` |
| `two-clubs` | people | player spells, not loans, at both of two clubs | the two club QIDs, sorted |
| `founded` | clubs | founded in the same year | year |
| `shirt` | people | wore the same shirt number in squads of one team | `<team QID>-<number>` |

- Key: `<kind>-<anchor>-<q1>-<q2>-<q3>-<q4>`, lowercase, the four answers sorted by numeric QID, at most 150
  characters.
- Selection: an item of the previous output file stays, under the same key, while its anchor and 4 answers still
  satisfy the link and each answer still carries a column; its clues, final, sources, difficulty and `facts_as_of` are
  built again. Kept items stay whatever the caps say. Then each kind, in the table's order, is filled up to its cap,
  with a limit of puzzles per anchor whose answers don't overlap. The caps and per-anchor limits are
  `content.associations.caps` and `per_anchor` in `src/config/content.php`.
- Anchor order, the most sitelinks first, ties by the key's anchor text: `club`, the nation kinds and `winners` by the
  anchor entity; `squad` champion squads (the team won that edition) first, then by the less known of edition and team;
  `two-clubs` by the less known of the two clubs; `born`, `founded` and `shirt` by their best known answer.
  Answer candidates are taken by sitelinks, then numeric QID. No two answers of a puzzle are shown with the same name.
- The generator repeats its pass until nothing changes, so running it on its own output returns it.

### Clues

A column has exactly 4 distinct clues of at most 24 characters each; a fact with a longer text is skipped. A clue
names a person by name, a club or stadium by its display name and a nation as it is shown (both below). The facts are
tried in this order and the first 4 that pass every filter are used:

| Answer | Clue facts, in order |
|--------|----------------------|
| person | first club, second club (clubs with a player spell that is not a loan, by league appearances, unknown last, then start year, then QID), nation, position (`Goalkeeper`, `Defender`, `Midfielder`, `Forward`), `Born <year>`, third club |
| club | nation, city, `Founded <year>`, home stadium (the current one, else the latest), top player, second player (eligible players by sitelinks with a spell there that is not a loan) |
| stadium | city, nation, `Capacity 81,044`, `Opened <year>`, home club |
| national team | confederation, top player, second player, `Code <FIFA code>`, third player |

- The link fact is never a clue:

  | Kind | Facts left out |
  |------|----------------|
  | `club` | that club |
  | `nation-players`, `nation-clubs`, `nation-stadiums` | that nation |
  | `squad`, `shirt` | the team's nation |
  | `born` | birth year and position |
  | `two-clubs` | both clubs |
  | `founded` | the founding year |

- A clue shares no word, after normalisation, with its column answer's name or aliases, nor with the final's `text`,
  `accept` or keywords. Of two words, the one of 5 or more characters that the other starts with is shared as well
  ("Ankara" for Ankaraspor, "Hamburg" for Hamburger SV). Exempt words, which may repeat: `ac`, `afc`, `and`, `at`, `born`, `cf`, `club`, `de`, `del`,
  `fc`, `football`, `for`, `in`, `la`, `le`, `national`, `of`, `players`, `sc`, `team`, `the`, `who`.
- A column's 4 clue facts, taken together, fit exactly one eligible entity of the answer's kind. Facts are compared by
  the text the player reads, so two players or clubs shown with the same name count as one fact; a loan spell counts
  here although it names no clue. While the 4 fit more than one entity, the fourth fact is replaced by the next ones in
  order, then the third; an answer with no such set is not used.
- A1: no generated item starts with an A1 of `associations.json`, of `drafts/associations-*.json` or of another
  generated item. Items are walked in key order and the first column with an unused clue becomes column A, with that
  clue first. A puzzle that would leave itself or another selected puzzle without an A1 of its own is not selected.

### Column answers

- `name` is the answer shown ("Right, it’s … !"): a person's name; a club's or stadium's display name; for a national
  team, its nation as it is shown.
- A nation is shown by its name, or without a formal start (`Kingdom of the`, `Kingdom of`, `People's Republic of`,
  `Republic of the`, `Republic of`, `The`) when the rest is what its men's national team calls it ("Kingdom of the
  Netherlands" is shown as "Netherlands").
- The display name is the name without its generic words when that short form is one of the entity's aliases, else the
  name. Generic words: `ac`, `acf`, `afc`, `arena`, `as`, `calcio`, `cd`, `cf`, `cfc`, `club`, `ec`, `estadio`, `fc`,
  `fk`, `football`, `futbol`, `futebol`, `fussball`, `jk`, `park`, `rc`, `rcd`, `rsc`, `sc`, `sk`, `sl`, `ss`, `ssc`,
  `stade`, `stadio`, `stadion`, `stadium`, `sv`, `tsg`, `uc`, `us`, `vfb`, `vfl` (accents, dots and case don't count).
  A founding year at the end of a name goes like a generic word ("Bologna F.C. 1909" gives "Bologna"). A particle (`da`, `das`, `de`, `del`, `della`, `den`, `der`, `di`, `do`, `dos`, `du`, `la`, `le`, `ten`,
  `ter`, `van`, `von`) left at either end is dropped too, but only when it stood next to a dropped generic word ("Real
  Madrid Club de Fútbol" gives "Real Madrid", "Le Mans F.C." gives "Le Mans").
- `extra_aliases` add to the answer entity's stored aliases:
  - the `name` itself, so the shown answer is always accepted;
  - a person's family name: the last word with the particles right before it ("Lionel Messi" gives "Messi", "Robin van
    Persie" gives "van Persie", a one-word name gives none), only when no other eligible person has that family name
    and it is not the name or alias of another eligible entity. A name that ends in a suffix (`jr`, `junior`, `sr`,
    `filho`, `neto`, `ii`, `iii`) gives no family-name form. A first name is never added;
  - a club's or stadium's name without its generic words ("Arsenal F.C." gives "Arsenal"), when it has at least 4
    characters and is not the name or alias of another eligible entity (a person's alias doesn't count against it);
  - a well known club's or stadium's short names that no rule gives ("Inter", "Bayern", "Spurs", "PSG", "Riazor"),
    written down by QID in `App\Content\Generation\Associations\AnswerForms::SHORT_NAMES`, when no other eligible entity
    has that name or alias;
  - for a national team, its nation's entity name.
- An answer is not used when what the column would accept takes too much: a person of two or more words whose first
  word alone is accepted (unless it is a particle), or a club or stadium that accepts `FC`, `Club`, `Stadium`,
  `Stadion`, `Estadio`, `Stade`, `Arena` or `Park`.
- An answer is not used either when every form the column would accept has more than four words: a column guess may
  have at most four (`AnswerMatcher::isName`), so nobody could solve it. A club or nation is the link of a puzzle only
  when one of its keys ("Finals") has at most four words.

### Finals

A final guess is right when it has a key of every keyword group, or equals the final `text` or an `accept` entry
after normalisation. Every generated final accepts its plain short answer and rejects a wrong one.

The other names of a club are its name, its aliases, its name without generic words and its short names
(`AnswerForms::SHORT_NAMES`); those of a nation are its
name, its aliases and what its men's national teams call it. Only a name that differs from the shown one and that no
other eligible entity has as a name or alias counts. A person's alias doesn't count against a club, stadium or nation,
and a nation's own national teams don't count against the nation.

A key is a normalised name with a space on each side. A team's keys are its shown name, every other name whose
normalised form has at least 5 characters, a club's name without generic words when that has at least 4, and a club's
short names. A national team is keyed by its nation.

- In the final of `club` and the nation kinds, a name that stands inside a longer name of another eligible club or
  national team (for a club) or nation (for a nation) is no key. It goes to `accept`, as does a name too short to be a
  key: both count only as the whole guess.
- `squad` and `two-clubs` finals take every one of those keys and have no `accept`.

| Kind | `text` | `accept` | `keyword_groups` |
|------|--------|----------|------------------|
| `club`, `nation-players`, `nation-clubs`, `nation-stadiums` | the club's or nation's shown name | the names that count only as the whole guess | the team's keys |
| `winners` | `Won the <competition>` | the competition's name | the competition's keys |
| `squad` | `<team> at the <edition>` | none | the team's keys; ` <year> ` (`editions.last_year`) or a competition key |
| `born` | `Forwards born in 1987` (the position in the plural) | `1987`, `born in 1987` | ` 1987 ` |
| `two-clubs` | `Played for <club A> and <club B>` | none | club A's keys; club B's keys |
| `founded` | `Founded in <year>` | `<year>`, `founded in <year>` | ` <year> ` |
| `shirt` | `Wore number <n> for <team>` | `<n>`, `number <n>` | ` <n> ` |

The `squad` year is the year the edition's season ended: UEFA Euro 2020 has the season `2021`, so its final keys
` 2021 ` and not ` 2020 `; "Scotland Euro 2020" is still right through ` euro `.

Competition keys:

| Competition | Keys |
|-------------|------|
| Champions League (`Q18756`) | `champions league`, `european cup`, ` ucl `, ` cl ` |
| Premier League (`Q9448`) | `premier league` |
| World Cup (`Q19317`) | `world cup` |
| European Championship (`Q260858`) | ` euro `, ` euros `, `european championship` |
| Bundesliga (`Q82595`) | `bundesliga` |
| La Liga (`Q324867`) | `la liga`, `laliga`, `primera division` |
| Serie A (`Q15804`) | ` serie a ` |
| Ligue 1 (`Q13394`) | `ligue 1`, `ligue un` |

### Difficulty and tags

- Difficulty comes from `p`, the lowest sitelink count over the 4 answers and the link entities (the club, nation,
  competition, team and edition, or both clubs; `born` and `founded` have none): 1 when `p` is 60 or more, 2
  when it is 40 or more, else 3 (`content.associations.difficulty`, `[60, 40]`). The threshold keeps every `p` at 30
  or more.
- Tags are the QIDs of the answers and the link entities, sorted by numeric QID.

### Sources and `facts_as_of`

- A column's sources are those of its link facts (two for `two-clubs`; the latest title for `winners`, the latest squad
  with that number for `shirt`), then up to 2 sources of its clue facts, each URL once.
- `facts_as_of` is the newest retrieval date of the fact rows the item uses, `null` when it uses none.

| Catalogue ref | Source URL |
|---------------|------------|
| a Wikidata statement id (`q615$…`) | `https://www.wikidata.org/wiki/<QID>#<ref>` |
| a GitHub line ref (`repo@sha:path#L<n>`) | `https://github.com/<repo>/blob/<sha>/<path>#L<n>`; the sha is the pin in `App\Content\Drafting\Datasets::SHAS` |
| a GitHub file or pointer ref (`repo@sha:path`, `repo@sha:path#/<pointer>`) | the same file URL without a fragment; the `note` holds the ref |
| none (an entity column) | `https://www.wikidata.org/wiki/<QID>`; the `note` names the column |

### Item

```json
{"key": "club-q8682-…", "difficulty": 1, "tags": ["Q…"],
 "columns": [{"answer": "Q…", "name": "…", "clues": ["…", "…", "…", "…"], "extra_aliases": ["…"],
              "sources": [{"url": "https://…", "note": "…"}]}],
 "final": {"text": "…", "accept": [], "keyword_groups": [["…"]]}, "facts_as_of": "2026-12-01"}
```

`columns` holds 4 entries; one is shown.

## Sources

Every published item needs two independent sources, at least one of them primary (tier 1 or tier 2). The only
exceptions are generated items: `quickfire-generated.json` ([Generated Quickfire items](#generated-quickfire-items))
and `associations-generated.json` ("Generated items"): 1 catalogue source per column or item is enough; and the
[generated Step by Step puzzles](#generated-step-by-step-puzzles): 1 per clue.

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

Every content pull request is approved by a second person, who checks each changed hand-written item:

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
- [ ] Associations `difficulty` (1 easy, 2 medium, 3 hard) fits the puzzle, and `tags` name the entities it involves.
- [ ] `content:sync --dry-run` passes and its report shows only the expected changes.

A change to `associations-generated.json` is reviewed as a git diff: it is the unedited output of
`content:generate-associations` on the committed snapshot (a second run changes nothing) and
`content:sync --dry-run` passes. The source, QID and writing rules of the list above are for hand-written items.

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

### Associations drafts

`drafts/associations-<theme>.json` holds hand-written Associations puzzles that are not live: an item is an
`associations.json` item (with `difficulty` and `tags`) plus `new_entities`, the `entities.json` entries (`qid`,
`kind`, `name`, `aliases`) for the QIDs it names that `entities.json` lacks. Each column carries 1 source, a Wikidata
revision, and every QID a draft names is in the catalogue snapshot under the same kind. A1 is unique across
`associations.json` and all drafts.

To move one: add a tier 1 or tier 2 URL to every column as in step 1, check the clues, `difficulty` and `tags`, move
the entries of `new_entities` into `entities.json` (those not there yet), and move the item without its `new_entities`
key into `associations.json` (the sync ignores keys it does not know, so a leftover one is not reported). When a
generated item uses the moved item's A1, the sync refuses the pack: run `content:generate-associations` again in the
same pull request.

## Generated Step by Step puzzles

`step-by-step-generated.json` is written by `content:generate-step-by-step` from the synced catalogue tables and the
content pack, committed, and never edited by hand. Nothing is generated at runtime, the command sends no request, and
the same database and pack give a byte-identical file. It is a JSON list sorted by kind (player, club, nation,
stadium, competition), then QID number. An item has `key` (`<kind>-q<QID number>`, so a regeneration keeps the key of
every puzzle that stays), `kind`, `answer` (QID), `name` (the stored entity name, the round's answer),
`extra_aliases`, `difficulty`, `tags` and 7 `steps` (`type`, `rank`, `fact`, `text`, `sources` of `url` and `note`, in
that key order); no `context` and no `facts_as_of`. A step's `type` is the kind of information it gives, its `rank` its
place in the kind's ladder (1 hardest) and its `fact` the catalogue fact it states (`<name>:<QID or ref>`, lower case
name). All three only drive the generator and the checks of the file: `StepByStepSync` stores `text` only (the
puzzle's `content` is the list of texts), so none of them, nor `difficulty` or `tags`, ever reaches the browser.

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
any generated puzzle is written. Puzzles are matched by key among the Step by Step puzzles of source `generated`: a new
key is published, a change is applied as for a pack puzzle (above), a key that left the file is retired. Pack puzzles
are not touched, and `content:sync` never touches the generated Step by Step ones.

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
difficulty of the others is 1 plus the number of its kind's tiers its rating is below. The rating is the answer's
count, except for a stadium (below). Both are `content.step_by_step` (`src/config/content.php`, `min_sitelinks` and
`tiers`). The player threshold also decides which people a club or nation clue may name.

| Kind | Threshold | 1 (easy) | 2 (medium) | 3 (hard) |
|------|-----------|----------|------------|----------|
| player | 60 | 80 or more | 65 to 79 | 60 to 64 |
| club | 50 | 100 or more | 70 to 99 | 50 to 69 |
| nation | 60 | 90 or more | 75 to 89 | 60 to 74 |
| stadium | 45 | 70 or more | 50 to 69 | below 50 |
| competition | 80 | 100 or more | 80 to 99 | none |

A stadium's rating is the lower of its own count and the highest count among the clubs that call it home
(`content.step_by_step.stadium.rate_by_home_club`; a club without a count is not counted; a stadium without a home
club is rated by its own count; set the key to false to rate by the own count alone). A ground known only through a
small club is not easy. The threshold above is the stadium's own count (45), so a hard stadium can be rated below 45.

A person is a player answer only when they pass `content.step_by_step.player` (`PersonClues::passes()`): their career
reaches `career_from` (2000: the latest end year of a usable spell, the start year of one that has not ended) and they
have a usable club spell at a club that played a match of a competition of one of `club_competition_types` (the
competition types `league` and `continental` of the catalogue, so the five leagues and the Champions League) or
`min_caps` (30) caps in one national team spell; a person with `any_era_sitelinks` (90) sitelinks or more is one in any
era. A spell is usable as for every clue (not longer than 30 years, not conflicting, not before the birth year).

At most `content.step_by_step.max_per_type` (2) steps of one type stand in a puzzle, and no fact twice.

The round picks the difficulty first, by the weights of `config('game.steps.mix')` (`game.php`: easy 50, medium 35, hard
15; a level without a published puzzle in the scope is left out of the draw), then one puzzle of that level at random.
A puzzle without a difficulty counts as medium; when none of the levels left carries a weight, one of them is drawn at random. Neither the difficulty nor the weights reach the browser.

### Clues, hardest first

Every kind has a ladder: each row is a clue `type` at a `rank`; rank 1 is the hardest. "Least known" and "best known"
mean the fewest or most sitelinks of the entity the clue names (ties: lower QID number, then earlier year); where
several facts fit a row, the least known one is taken unless the row says best known. A national team is named by its
nation, a spell of one year reads `in <year>`. The facts a row states are in brackets.

Player (`PersonClues`):

| Rank | Type | Text (fact) |
|------|------|-------------|
| 1 | `born` | `Born in <year>` (`born`) |
| 2 | `position` | `Played as a <position>` (`position`) |
| 3 | `shirt` | `Wore number <n> at the <season> <competition>`: up to 2, the least known editions (`edition:<edition QID>`) |
| 4 | `tournament_goals` | `Scored <n> goals at the <season> <competition>`: up to 2, the least known editions, own goals aside (`edition:<edition QID>`) |
| 5 | `league_goals` | `Scored <n> league goals for <club>`: a club with one spell only (`league_goals:<club QID>`: the best known club clue at rank 11 stays when it is the same club) |
| 6 | `club` | `Played for <club> from <a> to <b>`: the 3 least known clubs, never the best known one (`club:<club QID>`) |
| 8 | `nt_goals` | `Scored <n> goals for <nation>` (`nt_goals:<team QID>`) |
| 9 | `caps` | `Won <n> caps for <nation>` (`caps:<team QID>`) |
| 10 | `title` | `Won the <season> <competition> with <nation>`: the best known edition the national team won with the player in its squad, the winner undisputed and the squad row not conflicting (`title:<edition QID>`) |
| 11 | `club` | `Played for <club> from <a> to <b>`: the best known club (`club:<club QID>`) |

A player's goals and caps for a nation (ranks 8 and 9) come from the national team with the most caps, only when the
player has one spell there.

Club (`ClubClues`):

| Rank | Type | Text (fact) |
|------|------|-------------|
| 1 | `player` | `<person> played for them from <a> to <b>`: least known person (`player:<person QID>`) |
| 2 | `founded` | `Founded in <year>` (`founded`) |
| 3 | `stage` | `Reached the final of the <season> <competition>` (or `semi-finals`): up to 2 it did not win (`edition:<edition QID>`) |
| 4 | `honour` | `Won the <season> <competition>`: up to 2 (`edition:<edition QID>`) |
| 5 | `city` | `Based in <city>` (`city`) |
| 6 | `nation` | `A club from <nation>` (`nation:<QID>`) |
| 7 | `stadium` | `Plays its home games at <stadium>`: current, best known (`stadium:<stadium QID>`) |
| 8 | `player` | `<person> played for them from <a> to <b>`: best known, another person (`player:<person QID>`) |

Nation (`NationClues`; its men's national team), one clue per type but `honour`:

| Rank | Type | Text (fact) |
|------|------|-------------|
| 1 | `scorer` | `<person> scored <n> goals for them`: the least known person with at least one goal in their one spell at the team, never the `caps` person (`scorer:<person QID>`) |
| 2 | `appearance` | `Played at the <season> <competition>`: an edition it did not win (`edition:<edition QID>`) |
| 3 | `stage` | `Reached the final of the <season> <competition>` (or `semi-finals`): an edition it did not win (`edition:<edition QID>`) |
| 4 | `confederation` | `A member of <confederation>` (`confederation`) |
| 5 | `result` | `Beat <opponent> <w>-<l> at the <season> <competition>`: the nation's widest win in a closed, undisputed edition (largest margin, then more goals, then the earlier day, then the source reference); a draw, a defeat, a conflicting match, a match outside an edition and one without a citable source give none (`match:<source reference>`) |
| 6 | `honour` | `Won the <season> <competition>`: up to 2 (`edition:<edition QID>`) |
| 7 | `club` | `Home of <club>`: best known (`club:<club QID>`) |
| 8 | `caps` | `<person> won <n> caps for them`: best known person with one spell at the team (`caps:<person QID>`) |
| 9 | `fifa_code` | `Its FIFA code is <code>` (`fifa_code`) |

When `appearance` would name the edition of the `stage` clue or of the `result` clue, `appearance` takes another
edition: a stage or a win at an edition implies that the nation played at it. A UEFA nation gets no
appearance at the UEFA European Championship (the one competition confined to a confederation) when another edition
exists, since the confederation clue says the same; when the Euro is its only appearance, the appearance stays and the
`confederation` clue is dropped. The `scorer` clue states a goal count only
when `PersonClues::plausibleGoals()` accepts it for the person's position (as the player ladder does); a doubtful count
gives no scorer.

Stadium (`StadiumClues`):

| Rank | Type | Text (fact) |
|------|------|-------------|
| 1 | `capacity` | `Holds <n> spectators` (`capacity`) |
| 2 | `opened` | `Opened in <year>` (`opened`) |
| 3 | `club_founded` | `Home of a club founded in <year>`: up to 2 (`club_founded:<club QID>`) |
| 4 | `confederation` | `Located in a <confederation> country` (`an AFC`, `an OFC`) (`confederation`) |
| 5 | `nation` | `Located in <nation>`: the stored one, else the one all its clubs share (`nation:<QID>`) |
| 6 | `city` | `Located in <city>` (`city`) |
| 7 | `club` | `Home of <club>`: up to 2, best known (`club:<club QID>`) |

Competition (`CompetitionClues`), at most 2 of each of the types:

| Rank | Type | Text (fact) |
|------|------|-------------|
| 1 | `entrant` | `<team> played in it in <season>`: a team that played in an edition of the competition and never won or lost a final of it, in its first such season that no kept `result` clue names it in (a season a result implies is skipped), the 2 least known (`entrant:<team QID>`) |
| 2 | `result` | `<winner> beat <loser> <h>-<a> in it in <season>`: the widest win of an edition (largest margin, then more goals, then the earlier day, then the source reference; a draw and a conflicting match are none), offered by its less known team, the 2 least known (`match:<source reference>`) |
| 3 | `runners_up` | `<team> were runners-up in <season>`: up to 2 (`runners_up:<edition QID>`) |
| 4 | `type` | by type: `Contested by national teams`, `Contested by clubs from across a continent`, `Contested by clubs from <nation>` (league), `A knockout competition for clubs from <nation>` (cup) (`type`); the competition's nation is `competitions.nation_id`, a league or cup without one has no such clue, an award none at all |
| 5 | `winners` | `Won by <team> in <season>`: each team's first win, the 2 least known winners and the best known one (`winner:<team QID>`) |

A team is named by its name when a club or nation and by its nation when a national team. The catalogue stores no stage
of an edition (`edition_teams.stage` is null in every row), so the club and nation `stage` clues and the competition
`runners_up` clue stay empty; nothing is derived in their place.

Assembly (`StepPuzzles`), in this order:

1. The clues of a candidate are ordered by `rank`, equal ranks by the sitelinks of the entity the clue names (fewest
   first), then by text. This is the ordering rule: steps ascend by rank, and the file's check refuses a step whose
   rank is below the one before it.
2. A clue that gives the answer away (a word of its names, or words the round takes as a guess) is dropped; of clues
   with the same words after `TextNormalizer::norm()` one stays.
3. A clue whose `fact` an earlier kept clue states is dropped (a clue without a fact is never dropped).
4. Of a type with more than `max_per_type` clues the first `ceil(max / 2)` and the last `floor(max / 2)` stay (max 2:
   the first, the hardest to name, and the last).
5. Of more than 7 clues the first four and the last three are kept; a candidate with fewer than 7 gets no puzzle
   (`too_few_clues`).

Generated puzzles may open with the same first step (`Born in 1987`); a candidate whose first step is the first step of a
hand-written puzzle is skipped (`same_first_step`).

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
clue of a hand-written puzzle (`same_first_step`), it has too few clues (`too_few_clues`), a player's given name alone would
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
docker compose run --rm artisan content:generate-associations         # local only: rewrite associations-generated.json ("Generated items")
docker compose run --rm artisan lexicon:derive --dry-run              # report the entity words that would change
docker compose run --rm artisan db:seed --force                       # what a deploy runs (includes the sync)
```

`--check-qids` sends requests to Wikidata with the User-Agent `FootyKnowledge/1.0 (<contact>)`: the contact is
`CONTENT_CONTACT_EMAIL` from `docker/env/artisan.env` when set, else `https://github.com/abekarovski/footy-knowledge`.
When Wikidata still fails after the client's retries, it prints `Wikidata check failed: <message>`, syncs nothing
and exits non-zero. `--path=<dir>` syncs another pack directory instead of this one.
