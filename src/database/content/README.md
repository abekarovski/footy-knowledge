# Content pack

The live quiz content: every question, puzzle, catalogue entity and Longest Word word that is published. It is
synced into the database by `content:sync` and by `db:seed` on every deploy (`ContentPackSeeder` for the
hand-written files and `quickfire-generated.json`). Content changes go only through this directory
and a reviewed pull request; never edit puzzles in the database by hand. The generated Step by Step puzzles are here
too (`step-by-step-generated.json`, [below](#generated-step-by-step-puzzles)): `db:seed` syncs them
(`StepByStepGeneratedSeeder`), `content:sync` neither syncs nor validates them.

## Files

All files are UTF-8 JSON, one top-level array, 2-space indent (`step-by-step-generated.json`: 1 space). `content:sync`
reads only the JSON files below, `step-by-step-generated.json` aside (`quickfire-generated.json` when it exists: a pack
without it is valid); it never reads `drafts/`.

| File | One entry is |
|------|--------------|
| `entities.json` | a catalogue entity: `qid`, `kind`, `type` (competitions only), `name`, `aliases` |
| `quickfire.json` | a hand-written question: `key`, `context`, `question`, 4 `options`, `answer`, `facts_as_of`, `difficulty`, `tags`, `sources` |
| `quickfire-generated.json` | a generated question with the same fields, written only by a command ([Generated Quickfire items](#generated-quickfire-items)) |
| `connections.json` | a set: `key`, `context`, `title`, `category`, 8 `pairs` (`left`, `right`, `sources`), `facts_as_of` |
| `step_by_step.json` | a puzzle: `key`, `context`, `answer`, `extra_aliases`, `difficulty`, `tags`, 7 `steps` (`text`, `sources`), `facts_as_of` |
| `step-by-step-generated.json` | a generated Step by Step puzzle; written by `content:generate-step-by-step`, never by hand |
| `associations.json` | a puzzle: `key`, `context`, `difficulty`, `tags`, 4 `columns` (`clues`, `answer`, `extra_aliases`, `sources`), `final`, `facts_as_of` |
| `words.json` | a Longest Word word, e.g. `"GOAL"` |
| `scopes.json` | a scope: `slug`, `name`, `kind`, `entity`, `from_year` and `to_year` (era only) |
| `drafts/` | output of `content:draft-*` and the hand-written Step by Step (`step-by-step-players.json`, `step-by-step-teams.json`) drafts; not live |

The rules for a Quickfire item hold in both Quickfire files unless one is named. A pack directory without
`quickfire-generated.json` is valid.

Quickfire is trivia only: no match scores, no scorers, no squad or participant lists. A question asks for a nickname,
an origin, a story, a trophy, a stadium, a manager, a transfer or football culture.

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
  belongs to `quickfire-generated.json`: every key there starts with it, and no key in `quickfire.json` does.
- Every QID used in a puzzle file of the pack or in `scopes.json` exists in `entities.json`. The exceptions are the
  `tags` of a Quickfire or Step by Step item, which may also name an entity of the catalogue snapshot ([Quickfire
  difficulty and tags](#quickfire-difficulty-and-tags)). A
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
- Associations `difficulty` is required: the integer 1 (easy), 2 (medium) or 3 (hard). In `associations.json` the
  reviewer sets it. Quickfire and Step by Step have their own; `connections.json` carries none.
- Associations `tags` is required: a non-empty list of QIDs, none listed twice, naming the entities the puzzle
  involves. In `associations.json` every tag is in `entities.json` (a person, club, nation, stadium or competition).
  The sync stores the QIDs in `puzzles.tags`, and a `puzzle_entities` row with role `tag` is derived for each tag that
  is a stored entity.
  Scope membership counts person, club, national team, competition and edition links, tags like answers and context: a
  puzzle is in a scope when it has at least one such link and every one is in the scope. Nation and stadium tags never
  decide it. The player never sees `difficulty` or `tags`.
- Associations clue A1 (the first clue of the first column) is unique across `associations.json`, compared after
  normalisation.
- An Associations clue never starts with "Later", "Then", "Afterwards", "Also" or "Next" and never holds "himself" or
  "herself", in any letter case: a clue must read alone, because the player opens a column's clues in any order.
  `content:sync` refuses the pack with `a clue must read alone`.
- An Associations clue holds no keyword of any group of its puzzle's `final.keyword_groups` (matched as
  `AnswerMatcher::hasKeys()` reads a guess: the key inside the clue after `TextNormalizer::norm()`, between spaces) and,
  after `TextNormalizer::norm()`, is neither the final's `text` nor one of its `accept` forms (#136). `content:sync`
  refuses the pack with `a clue must not give the final away`. The barred words are the final's own, no list is kept by
  hand; a clue that holds a generic keyword ("2", "two", "first", "club") is reworded, the final never changes.
- Words: A to Z only, 2 to 12 letters, no duplicates. Longest Word picks its seed words from the 7 to 10 letter
  ones.
- Enough content for every round: at least 10 Quickfire questions (`game.quickfire.questions`, counted over both
  files), at least 1 puzzle in `connections.json`, `step_by_step.json` and `associations.json`, and at least one word
  of 7 to 10 letters.
- A QID already in the database keeps its kind: a pack that changes it is refused (also on `--dry-run` and in
  `db:seed`).
- `facts_as_of` (`YYYY-MM-DD` or `null`) older than `content.stale_after_days` (90) days is a warning, not an error.

### What a change does in the database

- New key: a published puzzle is created (`puzzles.source` `seed`, for a hand-written file and for
  `quickfire-generated.json`).
- Only `facts_as_of`, `context`, `difficulty`, `tags` or (Connections) `category` changed: the row is updated in place,
  also on a played puzzle.
- Content or answer changed on a puzzle nobody has played: updated in place. On a played puzzle: a new published row
  supersedes the old one, which is retired.
- Key removed: the puzzle is retired, never deleted (each file retires only the puzzles of its own game and source, so
  never a generated Connections puzzle, which `content:generate-connections` owns). Every sync also retires each
  Associations puzzle of source `generated` that is not retired yet: no Associations puzzle is generated any more
  ([Associations: batch 2](#associations-batch-2-122)). Word removed: disabled, row kept. A disabled word of another source
  that the pack lists becomes a seed word, and so does an `entity` word, enabled or not (see below).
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
- Only facts with `confirmation` `confirmed` make a question: edition winners and World Cup and Euro shootouts.
  Match results, scorers and team lists are not generated (Quickfire is trivia only), and neither are player careers,
  clubs and stadiums: the snapshot has no confirmed facts for them.

### Families

| Family | Key | Asks for | Wrong options |
|---|---|---|---|
| winner (an edition) | `gen-winner-<edition>` | who won it | league: the teams placed 2nd to 4th (down to 6th when a position is empty); cup: the losing finalist, then other teams of the edition |
| shootout (World Cup and Euro) | `gen-shootout-<date>-<home>-<away>` | who beat a team on penalties | other teams of the edition, none with a confirmed shootout win over the loser in it |

`winner` and `shootout` are the only families. An item is skipped when fewer than 3 wrong options exist, a name is
missing, the round has no phrase, the question is longer than 255 characters or the same question is already asked (a
hand-written one wins, else the lower key). A winner item is also skipped when a hand-written item already covers it:
it tags the edition and has the same answer. In a shootout item the same answer is another question.

### Fields

- `context` and `facts_as_of` are `null`.
- A club, competition or person has the pack's name, else the snapshot's (a club without a trailing `F.C.` or `FC`).
  A national team is named as `martj42` named it on the date of the match or the edition's start, else after its nation
  in the snapshot.
- `tags`: the competition, the edition, every team the question or its answer names, and the nation of each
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
| Family | winner 0, shootout 1 |
| Competition | World Cup (`Q19317`), Premier League (`Q9448`), Champions League (`Q18756`) 0; any other +1 |
| Age, 2026 minus the year (of the match; for a winner the edition's first year) | 0 to 8: 0; 9 to 30: +1; over 30: +2 |
| Wikidata sitelinks of the popularity entity | 100 or more: -1; 40 to 99: 0; under 40: +1; no count: 0 |

| Score | `difficulty` |
|---|---|
| 1 or less | 1 (easy) |
| 2 or 3 | 2 (medium) |
| 4 or more | 3 (hard) |

The popularity entity is the less linked of the two teams (shootout; a team without a count is left aside) or the
answer (winner). The counts come from `src/database/catalogue/sitelinks.jsonl`. The year 2026 is fixed in the code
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

## Associations: batch 2 (#122)

`associations.json` holds the hand-written off-pitch trivia puzzles of batch 2 (stories, quirks, jobs, films, songs,
stadium names, nicknames) that passed verification and the 40 of [batch 3](#associations-batch-3-143), and nothing
else: of the 100 written for batch 2, 91 passed at #122 (the pull request lists the others with their reasons). No
Associations puzzle is generated:
there is no generated Associations file, no generator command and no seeder for one, and every sync retires the
Associations puzzles of source `generated` that an earlier version of the pack left in a database. The rejected
generated and drafted puzzles are not in the pack or in `drafts/`. A stat may appear in a clue; no puzzle is stats
only.

`src/tests/Feature/Content/LiveAssociationsTest.php` enforces the rules below on the live pack, on top of what the
sync checks (4 columns of 4 clues, `difficulty`, `tags`, 2 `sources` per column, the final fields, a unique A1).

- `key`: the final's text, lowercase, transliterated to ASCII, every run of other characters one `-`, trimmed of `-`
  (`clubs-that-began-as-works-teams`); a clash gets `-2`. No old key (the 2 earlier hand-written puzzles, a generated
  key) is in the file.
- `difficulty`: easy 1, medium 2, hard 3.
- `final.text` is the final as the batch gives it. `final.accept`: 2 to 4 full phrasings a player would type.
  `final.keyword_groups`: lowercase as `TextNormalizer::norm()` stores them, as narrow as possible, no keyword of any
  group held by a clue of the puzzle (#136).
- No `context`.
- `facts_as_of`: the date the batch entered the pack, the same on every puzzle.
- Entities: every column `answer` and every tag is a QID in `entities.json`, found in the catalogue snapshot
  (`people`, `clubs`, `nations` or `stadiums` `.jsonl`) under the kind the puzzle needs and identified by its name plus
  a fact of that line that a clue or a source confirms. An answer that matches no line, or more than one, is not guessed:
  the puzzle is left out. A new `entities.json` entry has `name` byte for byte the snapshot line's `name` and
  `aliases: []`, so the pack never renames a snapshot entity and adds no Longest Word entity word.
- `extra_aliases` hold every form a player types that the entity's name and aliases do not accept: the batch's display
  name without a parenthesis ("Ronaldo" for "Ronaldo (R9)"), a person's family name, a club's short name ("Spurs",
  "PSV"), each at most 4 words (`AnswerMatcher::isName`).
  `LiveAssociationsTest` requires, for every column, the batch's display name, a person's family name (a proper suffix
  of the name; the first word for Park Ji-Sung, Son Heung-min and Ahn Jung-hwan) and a club's name without its affixes
  (F.C., A.F.C., FC, SD, AC, TSG 1899, S.C. ... Paulista and the like) to be accepted. No extra alias is accepted by
  another column of the same puzzle, and no form of an answer appears in another column's clue.
- `tags`: the 4 answer QIDs, then the resolved subjects of the final (clubs, nations, competitions), each once. A subject
  with no QID is left out of `tags`.
- Clues: 4 a column, each confirmed by a source; a clue no source confirms is corrected from the source or replaced by
  another sourced off-pitch clue. No clue contains its own column's answer (name or alias) and no clue gives the
  final away ([below](#no-clue-gives-the-final-away-136)). A1 is unique across the file.
  Every clue is true and unambiguous when it is the first or the only open clue of its column: it never points at
  another clue.
- Sources: at least 2 a column, each `{"url": "https://…", "note": "…"}` with a non-empty `note` that names what it
  confirms. Together they confirm all 4 clues and the column's link to the final, under the tier and independence rules
  of [Sources](#sources), with no exception. `LiveAssociationsTest` requires every column to have a source host outside
  Wikipedia, Wikidata and GitHub (an Internet Archive copy counts as its original host). A Wikipedia source is a revision URL (`…/w/index.php?title=…&oldid=…`).
- A puzzle with an unresolved answer, or a column that cannot reach 4 verified clues and 2 sources, is not in the file;
  the pull request lists it with the reason.

### No clue gives the final away (#136)

The final is found from the four answers, never from a clue. A clue gives the final away when it states, by name, year,
nickname, demonym or paraphrase, something the final names or the property it states. Two rules:

- Keyword rule (enforced by `ContentPack`, tested by `LiveAssociationsTest`): see "Rules the sync enforces".
- Tied-fact rule (editorial, checked by the reviewer): barred in every clue of the puzzle, whatever the wording:

| The final names | Barred in every clue |
|---|---|
| a match, tournament, season or year | that event, any match, round, goal, squad fact or award of it, its year, its host, its opponent in the named match |
| a club or two clubs | each named club under any name or nickname, its stadium, its city or district, a move described as between them |
| a nation or national team | the nation, its demonym ("Danish midfielder."), its league, cup and FA |
| a competition or award | the competition or award and any edition of it, "won the award" |
| a property (one-club men, prison, scored in a World Cup final) | the property and its instance for that answer (the goal, the sentence, the single club), in any wording |

Allowed: any fact about the column's answer that is true without the link. A reworded clue is another fact about the same
answer, covered by the column's `sources` notes or by a source added with a note starting `clue <n>:`. A puzzle with a
clue that no sourced replacement was found for is not in the file. Of the 91 puzzles, 91 remain after #136.

## Associations: batch 3 (#143)

40 hand-written puzzles in the style of PR #141 (specific finals, clues a fan gets at once), appended to
`associations.json` after the 91 of batch 2 (131 in total); no existing puzzle changed. PR #141 is an open draft and is
not merged: its puzzles are not in this pack, and no batch 3 key or A1 repeats one of its.

- Split: 14 easy, 18 medium, 8 hard (the file: 29 easy, 75 medium, 27 hard).
- `facts_as_of` is `2026-12-22` on all 40.
- The rules of [batch 2](#associations-batch-2-122) and of
  [No clue gives the final away](#no-clue-gives-the-final-away-136) apply unchanged.
- The keys, finals, difficulties and answers of the 40 are in `src/tests/Fixtures/associations-batch-3.json`;
  `LiveAssociationsTest` checks the file against it (the batch is contiguous, after batch 2, and no final repeats
  another puzzle's final or accepted phrasing).
- No new `competition` entity. Every answer and tag is a snapshot line (`people`, `clubs`, `nations`, `stadiums`
  `.jsonl`) identified by its name and a fact of that line; no `catalogue:fetch` ran. `entities.json` gains 100
  entities (78 person, 11 club, 8 nation, 3 stadium), each with the snapshot's `name` and `aliases: []`.
- Wikipedia sources are revision permalinks (`LiveAssociationsTest` checks every Wikipedia source of the file).
- Tier 1 and tier 2 pages: the 160 columns cite 273 distinct tier 1 and tier 2 pages (UEFA, FIFA, the league bodies,
  clubs, national federations). Reviewer agents, not the writers, opened each of them (see the exception under
  [Sources](#sources)): of their 275 verdicts (two pages are cited twice and were merged afterwards), 174 confirmed the
  clue as written and 101 were replaced by another tier 1 or tier 2 page. CAF and CONMEBOL are not in the tier 1 and
  tier 2 list above, so their pages count as neither tier; the one `cafonline.com` source of batch 3 (the Ivory Coast
  column of "Nations whose team has an animal nickname") sits next to a tier 1 or tier 2 source in its column.
- The pull request lists the 273 pages as a checklist for the owner.
- The entities that batch 3 added to `entities.json` were removed from the own `entities` lists of the two Step by
  Step drafts (`drafts/step-by-step-players.json`, `drafts/step-by-step-teams.json`), because the drafts' tests require
  those lists to name only entities the pack lacks; their `tags` and answers are unchanged.

## Sources

Every published item needs two independent sources, at least one of them primary (tier 1 or tier 2). The only
exceptions are hand-written Quickfire items that cite only English Wikipedia revision permalinks (below) and generated
items: `quickfire-generated.json` ([Generated Quickfire items](#generated-quickfire-items)): 1 catalogue source per
item is enough; and the [generated Step by Step puzzles](#generated-step-by-step-puzzles): 1 per clue. Associations has
no exception ([Associations: batch 2](#associations-batch-2-122)).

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
  - **Exception (owner decision 2026-12-22, #143):** for the Associations batch 3 puzzles, reviewer agents (not the
    writers) opened each tier 1 and tier 2 page read-only, confirmed the clue it supports, copied nothing and wrote
    the note in their own words. This holds for that batch only; a later batch needs its own decision.
- Never used: Transfermarkt, StatsBomb, Sportmonks, football-data.org, football-data.co.uk, engsoccerdata.
- Hand-written Quickfire items cite no FBref, RSSSF or worldfootball.net page, and no source that is never used.
  Each also has at least one source outside Wikidata, Wikipedia and GitHub (`LivePackTest` checks the hosts), except
  the Wikipedia-only items below.
- **Exception to the two sources and tier rule, hand-written Quickfire items only (owner decision 2026-12-06):** an
  item whose `sources` are all English Wikipedia revision permalinks
  (`https://en.wikipedia.org/w/index.php?title=<Article>&oldid=<digits>`) is valid with 1 or 2 such sources. It needs
  no source outside the derived group and no tier 1 or tier 2 source. Only the permalink with `oldid` qualifies: a
  plain `wikipedia.org` page, another language edition, Wikidata or a mix with another host is held to the full rule
  (at least 2 sources, one outside the derived group; `ContentPack::isWikipediaOnly()`). The answer and the three
  wrong options must be confirmed on that revision. Every pull request that adds such items lists them, so a
  primary source can be added in a follow-up issue.

## Reviewer checklist

Every content pull request is approved by a second person, who checks each changed hand-written item:

- [ ] Two independent sources, one of them tier 1 or tier 2. Open the tier 1 or 2 page yourself and confirm it says
      what the item claims; Wikidata and Wikipedia together are one source. (Not for generated Quickfire items or
      generated Step by Step puzzles, nor for a Quickfire item with only English Wikipedia revision permalinks: open
      the revision and confirm the answer and the wrong options.)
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
- [ ] Associations: every clue is off-pitch trivia confirmed by a source, none holds its column's answer or states the
      final, and the final's `accept` and `keyword_groups` accept the plain answer and reject a wrong one.
- [ ] Associations: no clue gives the final away: no keyword of the final (the sync enforces it) and none of the barred
      tied facts of [No clue gives the final away](#no-clue-gives-the-final-away-136), under any wording.
- [ ] Associations: every clue reads correctly as the first or only open clue of its column. No "Later", "Then",
      "Afterwards", "Also", "Next", "also", "himself", "herself", "too", "another", "same", "after that", "earlier",
      "there", "that <match, final, season>" or "the incident" that needs another clue to make sense; a word that
      refers only to the clue's own subject stays. The sync enforces the line starts and the two pronouns; the rest is
      a judgement a word list cannot make.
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
`extra_aliases`, `difficulty`, `tags`, `first` (`match` and `candidates`, below) and 7 `steps` (`type`, `rank`, `fact`,
`keys`, `text`, `sources` of `url` and `note`, in that key order); no `context` and no `facts_as_of`. A step's `type` is
the kind of information it gives, its `rank` its place in the kind's ladder (1 hardest), its `fact` the catalogue fact it
states (`<name>:<QID or ref>`, lower case name) and its `keys` what its text names: `edition:<edition QID>` for every
edition, `entity:<QID>` for every club, nation (a national team is its nation), person and stadium, and `place` for a
location clue; a clue about an unnamed entity ("Home of a club founded in 1886") has no `entity:` key. A step has
exactly one source. All of `type`, `rank`, `fact` and `keys` only drive the generator and the checks of the file:
`StepByStepSync` stores `text` only (the puzzle's `content` is the list of texts), so none of them, nor `difficulty`,
`tags` or `first`, ever reaches the browser. `first` describes the first step ([The first clue](#the-first-clue)):
`match` is its predicate (a text `rule` of `FirstClueCounter::RULES` and the QIDs and numbers it needs, no database id)
and `candidates` the number of entities of the answer's kind it is true of, 1 to `first_clue_max_candidates`.

Regenerate in the same pull request after a change to the catalogue snapshot, `entities.json`, `step_by_step.json`,
the generator (`src/app/Content/Generation/`) or `content.step_by_step`:

```bash
docker compose run --rm artisan content:sync                      # the pack's names and aliases
docker compose run --rm artisan catalogue:sync                    # the snapshot's facts
docker compose run --rm artisan content:generate-step-by-step     # --path=<dir> writes the file elsewhere
docker compose run --rm artisan content:audit-step-by-step        # --path=<dir>, --before=<dir>, --out=<file>
```

Then review the git diff and commit. The command refuses (non-zero exit, no file) a database whose last catalogue sync
was not of the current snapshot, `entities.json` and sync code, and a pack with errors. It prints the puzzles per kind
and the candidates it skipped per reason.

`content:audit-step-by-step` reads the file (`--path`, default `content.generated_path`) and prints one table per
measure with a row per kind and a total: puzzles, steps whose first type is bare, clue pairs that share a fact, a key,
an edition or an entity, a clue whose keys another clue's contain, more than one location clue, more than
`max_per_type` of a type, puzzles without 7 steps or a step without exactly one source, the uses per type and the
difficulty counts. With `--before=<dir>` (a directory holding an older `step-by-step-generated.json`, also of the
format without `keys`) the table has a Before and an After column; `--out` writes the markdown to a file. For a file
with `first` it also recounts every first clue against the synced catalogue and checks every step's source reference
against the confirmation of its row, and exits 1 on a count that differs from `first.candidates`, one above the
maximum or a `conflicting` row. The committed result of the change that introduced these rules is
`docs/research/step-by-step-audit.md`.

`db:seed` syncs the file (`StepByStepGeneratedSeeder`, after the pack and catalogue syncs). A format error, an answer
or tag that is not a stored entity, or an answer whose kind or name differs from the stored one stops the seed before
any generated puzzle is written. Puzzles are matched by key among the Step by Step puzzles of source `generated`: a new
key is published, a change is applied as for a pack puzzle (above), a key that left the file is retired. Pack puzzles
are not touched, and `content:sync` never touches the generated Step by Step ones.

### Two exceptions, for generated puzzles only

- Sources: a clue needs exactly one source, built from the catalogue's source references. No second source and no tier
  1 or tier 2. A clue that combines several facts cites the first of them.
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

At most `content.step_by_step.max_per_type` (1) step of one type stands in a puzzle, and no fact, key or edition twice
([Assembly](#clues-hardest-first)). The first step is true of at most `content.step_by_step.first_clue_max_candidates`
(5) entities of the answer's kind ([The first clue](#the-first-clue)).

The round picks the difficulty first, by the weights of `config('game.steps.mix')` (`game.php`: easy 50, medium 35, hard
15; a level without a published puzzle in the scope is left out of the draw), then one puzzle of that level at random.
A puzzle without a difficulty counts as medium; when none of the levels left carries a weight, one of them is drawn at random. Neither the difficulty nor the weights reach the browser.

### Clues, hardest first

Every kind has a ladder: each row is a clue `type` at a `rank`; rank 1 is the hardest. A builder offers at most one clue
per type, and the types that name an edition take different editions: each type, in rank order, takes its least known
usable edition that no harder type of the candidate took, unless its row says best known. "Least known" and "best known"
mean the fewest or most sitelinks of the entity the clue names (ties: lower QID number, then earlier year); where
several facts fit a row, the least known one is taken unless the row says best known. A national team is named by its
nation, a spell of one year reads `in <year>`. The facts a row states are in brackets, the catalogue tables it reads in
the third column, and the last column is the rule that counts the entities of the answer's kind the clue is true of
(`-`: the type is never a first clue; [The first clue](#the-first-clue)). A clue may state several facts in one
sentence (`Wore number 6 for Italy at the 2020 UEFA European Championship`).

Player (`PersonClues`). Exactly one clue names the nation: `title` when there is one, else `shirt`, else
`tournament_goals`, else `international`.

| Rank | Type | Text (fact) | Catalogue | First clue |
|------|------|-------------|-----------|------------|
| 1 | `shirt` | `Wore number <n> for <nation> at the <season> <competition>`: the least known edition with a number (`edition:<edition QID>`) | `squads` (`shirt_number`), `editions` | `shirt` |
| 2 | `final_goal` | `Scored in the final of the <season> <competition>`: the best known edition, own goals aside (`final_goal:<edition QID>`) | `goals`, `matches` (round `Final`), `editions` | `final_goal` |
| 3 | `tournament_goals` | `Scored <n> goal(s) for <nation> at the <season> <competition>`: own goals aside (`edition:<edition QID>`) | `goals`, `matches`, `editions` | `tournament_goals` |
| 4 | `two_clubs` | `Played for <club> and <club> in <year>`: the first spell ended and the second started that year, the least known pair, never with the best known club (`two_clubs:<club QID>:<club QID>`) | `spells` | `two_clubs` |
| 5 | `club_goals` | `Scored <n> league goal(s) for <club> from <a> to <b>` (`in <a>` for the only spell there) (`club:<club QID>`) | `spells` (`league_goals`) | `club_goals` |
| 6 | `club` | `Played for <club> from <a> to <b>`: the least known club, never the best known one (`club:<club QID>`) | `spells` | `club_spell` |
| 7 | `born` | `Born in <year>` (`born`) | `people` (born year) | - |
| 8 | `position` | `Played as a <position>` (`position`) | `people` (position) | - |
| 9 | `international` | `Won <n> cap(s) and scored <m> goal(s) for <nation>`; without plausible goals the type is `caps` and the text `Won <n> cap(s) for <nation>` (`caps:<team QID>`) | `spells` (national team: caps, goals) | - |
| 10 | `title` | `Won the <season> <competition> with <nation>, wearing number <n>` (without a number `Won the <season> <competition> with <nation>`): the best known edition the national team won with the player in its squad, the winner undisputed and the squad row not conflicting (`title:<edition QID>`) | `honours`, `squads`, `editions` | `title` |
| 11 | `best_club` | `Played for <club> from <a> to <b>`: the best known club (`club:<club QID>`) | `spells` | `club_spell` |

A player's goals and caps for a nation (rank 9) come from the national team with the most caps, only when the player
has one spell there. A league goal count at a club (rank 5) and the caps and goals of rank 9 need an ended spell with
appearances and plausible goals, as before.

Club (`ClubClues`):

| Rank | Type | Text (fact) | Catalogue | First clue |
|------|------|-------------|-----------|------------|
| 1 | `stage` | `Reached the final of the <season> <competition>` (or `semi-finals`): an edition it did not win (`edition:<edition QID>`) | `edition_teams` (`stage`), `editions` | `stage` |
| 2 | `result` | `Beat <opponent> <w>-<l> in the <season> <competition>`: the club's widest win (largest margin, then more goals, then the earlier day, then the source reference; a draw and a conflicting match are none) (`edition:<edition QID>`) | `matches`, `editions` | `result` |
| 3 | `final` | `Beat <opponent> <w>-<l> in the final of the <season> <competition>` or `Lost the final of the <season> <competition> to <opponent>` (`edition:<edition QID>`) | `matches` (round `Final`), `editions` | `final` |
| 4 | `runner_up` | `Finished second in the <season> <competition>` (`edition:<edition QID>`) | `edition_teams` (`position` 2), `editions` | `runner_up` |
| 5 | `honour` | `Won the <season> <competition>` (`edition:<edition QID>`) | `honours`, `editions` | `honour` |
| 6 | `founded` | `Founded in <year>` (`founded`) | `clubs` (`founded_year`) | `founded` |
| 7 | `top_scorer` | `<person> scored <n> league goals for them from <a> to <b>`: the most plausible league goal count in one usable ended spell (`scorer:<person QID>`) | `spells` (`league_goals`) | - |
| 8 | `place` | `Based in <city>, <nation>`; without a city `A club from <nation>`; without a nation `Based in <city>` (`place`) | `clubs` (`city`, nation) | `place` (with a city only) |
| 9 | `stadium` | `Plays its home games at <stadium>`: current, best known (`stadium:<stadium QID>`) | `club_stadiums` | `stadium` |
| 10 | `player` | `<person> played for them from <a> to <b>`: best known, not the top scorer (`player:<person QID>`) | `spells` | - |

A club has no clue that names a little known former player first. Keys: the edition types name their edition (and the
opponent), `top_scorer`, `player` and `stadium` their person or stadium, `place` the `place` key and the nation.

Nation (`NationClues`; its men's national team):

| Rank | Type | Text (fact) | Catalogue | First clue |
|------|------|-------------|-----------|------------|
| 1 | `stage` | `Reached the final of the <season> <competition>` (or `semi-finals`): an edition it did not win (`edition:<edition QID>`) | `edition_teams` (`stage`), `editions` | `stage` |
| 2 | `shootout` | `Won a penalty shoot-out against <opponent> at the <season> <competition>` | `shootouts`, `matches`, `editions` | `shootout` |
| 3 | `result` | `Beat <opponent> <w>-<l> at the <season> <competition>`: the nation's widest win in a closed, undisputed edition (largest margin, then more goals, then the earlier day, then the source reference; a draw, a defeat, a conflicting match, a match outside an edition and one without a citable source give none) (`match:<source reference>`) | `matches`, `editions` | `result` |
| 4 | `exit` | `Went out in the quarter-finals` (or `round of 16`, `group stage`) `of the <season> <competition>` | `edition_teams` (`stage`), `editions` | `exit` |
| 5 | `host` | `Hosted the <season> <competition>` | `editions` (`host_nation_id`) | `host` |
| 6 | `final` | `Beat <opponent> <w>-<l> in the final of the <season> <competition>` or `Lost the final of the <season> <competition> to <opponent>` | `matches` (round `Final`), `editions` | `final` |
| 7 | `honour` | `Won the <season> <competition>`: one, the best known edition (`edition:<edition QID>`) | `honours`, `editions` | `honour` |
| 8 | `confederation` | `A member of <confederation>` (`confederation`) | `nations` (confederation) | - |
| 9 | `scorer` | `<person> scored <n> goals for them`: the least known person with at least one goal in their one spell at the team, never the `caps` person (`scorer:<person QID>`) | `spells` (national team) | - |
| 10 | `club` | `Home of <club>`: best known (`club:<club QID>`) | `clubs` | - |
| 11 | `caps` | `<person> won <n> caps for them`: best known person with one spell at the team (`caps:<person QID>`) | `spells` (national team) | - |
| 12 | `fifa_code` | `Its FIFA code is <code>` (`fifa_code`) | `nations` (`fifa_code`) | - |

There is no "Played at the <competition>" clue: `exit`, `stage` and `honour` say it with more. The `scorer` clue states a
goal count only when `PersonClues::plausibleGoals()` accepts it for the person's position (as the player ladder does);
a doubtful count gives no scorer. A UEFA nation whose edition clues (`stage`, `shootout`, `result`, `exit`, `host`,
`final`, `honour`) name no edition but the UEFA European Championship (the one competition confined to a confederation)
gets no `confederation` clue, since it says the same; with any other edition it keeps it.

Stadium (`StadiumClues`; `capacity` is the only bare type, and one `place` clue replaces the separate confederation,
nation and city clues):

| Rank | Type | Text (fact) | Catalogue | First clue |
|------|------|-------------|-----------|------------|
| 1 | `club_stage` | `Home of a finalist of the <season> <competition>` (or `semi-finalist`): the home club's stage, not won; where the tenancy years are known they cover the edition | `club_stadiums`, `edition_teams` (`stage`), `editions` | `club_stage` |
| 2 | `club_title` | `Home of the winners of the <season> <competition>`: the same tenancy rule | `club_stadiums`, `honours`, `editions` | `club_title` |
| 3 | `club_founded` | `Home of a club founded in <year>` (`club_founded:<club QID>`) | `club_stadiums`, `clubs` (`founded_year`) | `club_founded` |
| 4 | `in_use` | `A home ground since <year>`: the earliest `from_year` of its rows | `club_stadiums` (`from_year`) | `in_use` |
| 5 | `opened` | `Opened in <year>` (`opened`) | `stadiums` (`opened_year`) | `opened` |
| 6 | `capacity` | `Holds <n> spectators` (`capacity`) | `stadiums` (`capacity`) | - |
| 7 | `former_club` | `Former home of <club>`: a row with `to_year`, the club has no open row here | `club_stadiums` | - |
| 8 | `place` | `Located in <city>, <nation>`; else `Located in <nation>`; else `Located in <city>` (`place`) | `stadiums` (`city`, nation) | `place` (with a city only) |
| 9 | `club` | `Home of <club>`: best known home club with an open row (`club:<club QID>`) | `club_stadiums` | - |

Competition (`CompetitionClues`; there is no `entrant` clue):

| Rank | Type | Text (fact) | Catalogue | First clue |
|------|------|-------------|-----------|------------|
| 1 | `runners_up` | `<team> were runners-up in <season>`: the least known | `edition_teams` (`stage`), `editions` | `runner_up` |
| 2 | `final` | `<winner> beat <loser> <h>-<a> in its <season> final` | `matches` (round `Final`), `editions` | `final` |
| 3 | `points` | `<team> won it with <points> points in <season>`: `position` 1 with points | `edition_teams` (`position`, points), `editions` | `points` |
| 4 | `host` | `Hosted by <nation> in <season>` | `editions` (`host_nation_id`) | `host` |
| 5 | `winners` | `Won by <team> in <season>`: the least known winner (`winner:<team QID>`) | `honours`, `editions` | `winner` |
| 6 | `result` | `<winner> beat <loser> <h>-<a> in it in <season>`: the widest win of an edition (largest margin, then more goals, then the earlier day, then the source reference; a draw and a conflicting match are none) (`match:<source reference>`) | `matches`, `editions` | - |
| 7 | `top_scorer` | `<person> scored <n> goals in it in <season>`: the person with the most goals of an edition, own goals aside, no conflicting goal of theirs in it | `goals`, `matches`, `editions` | - |
| 8 | `type` | by type: `Contested by national teams`, `Contested by clubs from across a continent`, `Contested by clubs from <nation>` (league), `A knockout competition for clubs from <nation>` (cup) (`type`); the competition's nation is `competitions.nation_id`, a league or cup without one has no such clue, an award none at all | `competitions` (`type`, `nation_id`) | `type` |
| 9 | `top_winner` | `Won by <team> in <season>`: the best known winner, another team and edition than rank 5 (`winner:<team QID>`) | `honours`, `editions` | - |

A team is named by its name when a club or nation and by its nation when a national team. The catalogue stores no stage
of an edition (`edition_teams.stage` is null in every row), so the types that read it (club and nation `stage`, nation
`exit`, stadium `club_stage`, competition `runners_up`) stay empty until a refresh of the snapshot stores one; nothing is
derived in their place. A type no row of any candidate supports is still built, and the audit lists the types with no
use.

Assembly (`StepPuzzles`), in this order:

1. The clues of a candidate are ordered by `rank`, equal ranks by the sitelinks of the entity the clue names (fewest
   first), then by text. This is the ordering rule: steps ascend by rank, and the file's check refuses a step whose
   rank is below the one before it.
2. A clue that gives the answer away (a word of its names, or words the round takes as a guess) is dropped; of clues
   with the same words after `TextNormalizer::norm()` one stays.
3. The first clue is chosen ([The first clue](#the-first-clue)); every clue before it is dropped. A candidate without
   one gets no puzzle (`no_first_clue`).
4. From the first clue on, a clue is kept unless a kept clue has the same `fact`, shares a key with it (the same
   edition, the same club, nation, person or stadium, a second `place`), or has its type: a type keeps its first clue
   (`max_per_type` 1). A clue whose keys another clue's contain shares a key with it, so it is dropped too; to say
   several things about one edition or entity, a builder writes them as one clue ("Wore number 6 for Italy at the 2020
   UEFA European Championship"). A clue without a fact or without keys is never dropped for it.
5. Fewer than 7 clues left: no puzzle, `repeated_facts` when 7 or more clues were left before step 4, else
   `too_few_clues`.
6. Of more than 7 clues the first four and the last three are kept.

A step is written with exactly one source, the first of its clue, and the item with the `first` of its first clue.

### The first clue

The first clue of a puzzle is true of at most `content.step_by_step.first_clue_max_candidates` (5) entities of the
answer's kind, counted against the synced catalogue tables (every entity of the kind, whatever its popularity; a
`conflicting` row never counts). A clue that can be counted carries a `match`: a `rule` and the QIDs and numbers it
needs. `App\Content\Generation\FirstClueCounter` counts it (`FirstClueCounter::RULES`; the last column of the ladder
tables names the rule of each type), for example `shirt` counts the people with a `squads` row of that edition, team and
shirt number, `final` the clubs or nations that played the `Final` match of that edition against that opponent with that
outcome, `club_founded` the stadiums with a `club_stadiums` row of a club founded that year. `StepPuzzles` walks the
ordered clues and takes the first one that is not `born`, `position`, `capacity` or `caps` (a bare "Born in 1987",
"Played as a forward", "Holds 40 000 spectators" or "Won 90 caps" is never a first clue), has a `match` and has a count
of at most the maximum. A clue that names a person (a club's, nation's, stadium's or competition's `top_scorer`,
`scorer`, `player` clues) has no `match` and is never a first clue. The count is stored as `first.candidates`; the audit
recounts it.

Generated puzzles may still open with the same first step when it is true of a few entities; a candidate whose first
step is the first step of a hand-written puzzle is skipped (`same_first_step`).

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
clue of a hand-written puzzle (`same_first_step`), it has no first clue ([The first clue](#the-first-clue), `no_first_clue`), repeated facts leave it fewer than 7 clues (`repeated_facts`), it has too few clues (`too_few_clues`), a player's given name alone would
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
docker compose run --rm artisan content:audit-step-by-step        # repeats, first clues and clue types of step-by-step-generated.json
docker compose run --rm artisan lexicon:derive --dry-run              # report the entity words that would change
docker compose run --rm artisan db:seed --force                       # what a deploy runs (includes the sync)
```

`--check-qids` sends requests to Wikidata with the User-Agent `FootyKnowledge/1.0 (<contact>)`: the contact is
`CONTENT_CONTACT_EMAIL` from `docker/env/artisan.env` when set, else `https://github.com/abekarovski/footy-knowledge`.
When Wikidata still fails after the client's retries, it prints `Wikidata check failed: <message>`, syncs nothing
and exits non-zero. `--path=<dir>` syncs another pack directory instead of this one.
