# Content pack

The live quiz content: every question, puzzle, catalogue entity and Longest Word word that is published. It is
synced into the database by `content:sync` and by `db:seed` on every deploy (`ContentPackSeeder` for the
hand-written files, `GeneratedContentSeeder` for the generated one). Content changes go only through this directory
and a reviewed pull request; never edit puzzles in the database by hand.

## Files

All files are UTF-8 JSON, 2-space indent, one top-level array. `content:sync` reads only the seven hand-written JSON
files below and, when it exists, `associations-generated.json`; it never reads `drafts/`. A missing generated file is
no error.

| File | One entry is |
|------|--------------|
| `entities.json` | a catalogue entity: `qid`, `kind`, `type` (competitions only), `name`, `aliases` |
| `quickfire.json` | a question: `key`, `context`, `question`, 4 `options`, `answer`, `facts_as_of`, `sources` |
| `connections.json` | a set: `key`, `context`, `title`, 10 `pairs` (`left`, `right`, `sources`), `facts_as_of` |
| `step_by_step.json` | a puzzle: `key`, `context`, `answer`, `extra_aliases`, 7 `steps` (`text`, `sources`), `facts_as_of` |
| `associations.json` | a puzzle: `key`, `context`, `difficulty`, `tags`, 4 `columns` (`clues`, `answer`, `extra_aliases`, `sources`), `final`, `facts_as_of` |
| `associations-generated.json` | a generated Associations puzzle: `key`, `difficulty`, `tags`, 4 `columns` (`answer`, `name`, `clues`, `extra_aliases`, `sources`), `final`, `facts_as_of` (see "Generated items") |
| `words.json` | a Longest Word word, e.g. `"GOAL"` |
| `scopes.json` | a scope: `slug`, `name`, `kind`, `entity`, `from_year` and `to_year` (era only) |
| `drafts/` | output of `content:draft-*` and the hand-written Associations drafts (`associations-<theme>.json`); not live |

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
- Puzzle `key`: kebab-case (`[a-z0-9]+(-[a-z0-9]+)*`), at most 150 characters, unique within its file. A key of
  `associations-generated.json` is not a key of `associations.json` either. The key is the puzzle's identity in the
  database (`puzzles.label`, per game and source): renaming a key retires the old puzzle and creates a new one.
- Every QID used in a puzzle file or in `scopes.json` exists in `entities.json`. The one exception is
  `associations-generated.json` (see "Generated items").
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
- Quickfire: exactly 4 `options`; `answer` is the text of exactly one option (compared after normalisation). The
  sync stores the option's index.
- Connections: exactly 10 pairs. Step by Step: exactly 7 steps. Associations: exactly 4 columns of exactly 4 clues;
  the column keys A to D follow the order in the file.
- Associations `difficulty` is required: the integer 1 (easy), 2 (medium) or 3 (hard). In `associations.json` the
  reviewer sets it. The other games' files carry none.
- Associations `tags` is required: a non-empty list of QIDs, none listed twice, naming the entities the puzzle
  involves. In `associations.json` every tag is in `entities.json` (a person, club, nation, stadium or competition).
  The sync stores the entity ids in `puzzles.tags` and derives one `puzzle_entities` row with role `tag` per entity.
  Scope membership counts person, club, national team, competition and edition links, tags like answers and context: a
  puzzle is in a scope when it has at least one such link and every one is in the scope. Nation and stadium tags never
  decide it. The player never sees `difficulty` or `tags`.
- Associations clue A1 (the first clue of the first column) is unique across `associations.json` and
  `associations-generated.json`, compared after normalisation.
- Words: A to Z only, 2 to 12 letters, no duplicates. Longest Word picks its seed words from the 7 to 10 letter
  ones.
- Enough content for every round: at least 10 Quickfire questions (`game.quickfire.questions`), at least 1 puzzle in
  `connections.json`, `step_by_step.json` and `associations.json`, and at least one word of 7 to 10 letters.
- A QID already in the database keeps its kind: a pack that changes it is refused (also on `--dry-run` and in
  `db:seed`).
- `facts_as_of` (`YYYY-MM-DD` or `null`) older than `content.stale_after_days` (90) days is a warning, not an error
  (hand-written files only; the generated file gets no such warning).

### What a change does in the database

- New key: a published puzzle is created (`puzzles.source` `seed` for a hand-written file, `generated` for the
  generated one).
- Only `facts_as_of`, `context`, `difficulty` or `tags` changed: the row is updated in place, also on a played puzzle.
- Content or answer changed on a puzzle nobody has played: updated in place. On a played puzzle: a new published row
  supersedes the old one, which is retired.
- Key removed: the puzzle is retired, never deleted (each file retires only the puzzles of its own source; an absent
  `associations-generated.json` retires nothing). Word removed: disabled, row kept. A disabled word of another source
  that the pack lists becomes a seed word, and so does an `entity` word, enabled or not (see below).
- A generated item that names a QID not stored in the database is reported as `skipped`; its existing puzzle, if any,
  stays as it is. The other items are synced.
- Scopes are matched by `slug`: a new slug creates a scope, a changed name, kind, anchor or year updates it in
  place. A scope removed from `scopes.json` is kept in the database (a game may reference it).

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
- It reads only database tables, the previous output file, `associations.json` and `drafts/associations-*.json` (for
  their A1 clues). It writes nothing to the database and makes no HTTP request.
- `--snapshot=<dir>` names the snapshot the database was synced from (default `content.catalogue_path`), `--out=<file>`
  the output file (default `associations-generated.json` in `content.path`), which is also the previous output file.
- It exits 1 and writes nothing when the database was not synced from the snapshot ("The database was not synced from
  the catalogue snapshot in <dir>: run catalogue:sync first. Nothing was written."), and when the previous output file,
  `associations.json` or an Associations draft is not a JSON list ("<path> is not valid JSON (…). Nothing was
  written." or "<path> is not a JSON list. Nothing was written.").
- The file has the pack's JSON layout (`App\Content\Drafting\DraftWriter::encode()`) and its items are sorted by key.
  The same database and files give the same bytes.
- It prints one line per kind (`<kind>: <n> puzzles (<kept> kept, <new> new)`, kept meaning its key was in the previous
  file), then `difficulty 1: a, 2: b, 3: c` and `total: N`.

### Which facts are used

- An entity is eligible when it has a QID and its Wikidata sitelink count (`entities.sitelinks`) is at least the
  popularity threshold, 30 (`content.associations.min_sitelinks`). An entity without a count is not eligible. Every
  answer, every link entity and every entity a clue names is eligible.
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

Every published item needs two independent sources, at least one of them primary (tier 1 or tier 2). The one
exception is a generated item ("Generated items"): 1 catalogue source per column is enough.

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
  club and federation sites.
- Never used: Transfermarkt, StatsBomb, Sportmonks, football-data.org, football-data.co.uk, engsoccerdata.

## Reviewer checklist

Every content pull request is approved by a second person, who checks each changed hand-written item:

- [ ] Two independent sources, one of them tier 1 or tier 2. Open the tier 1 or 2 page yourself and confirm it says
      what the item claims; Wikidata and Wikipedia together are one source.
- [ ] Quickfire: the answer is right and the other three options are wrong.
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
4. Add `facts_as_of` when the fact can change.
5. Move the item into the live file under a new kebab-case key, add any new entity to `entities.json`, and delete
   it from the draft.
6. Run `content:sync --dry-run`, then open a pull request (the template has the checklist).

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

## Commands

```bash
docker compose run --rm artisan content:sync --dry-run                # validate, print what would change, write nothing
docker compose run --rm artisan content:sync --dry-run --check-qids   # also compare entities with Wikidata
docker compose run --rm artisan content:sync                          # write the changes
docker compose run --rm artisan content:generate-associations         # rewrite associations-generated.json ("Generated items")
docker compose run --rm artisan lexicon:derive --dry-run              # report the entity words that would change
docker compose run --rm artisan db:seed --force                       # what a deploy runs (includes the sync)
```

`--check-qids` sends requests to Wikidata with the User-Agent `FootyKnowledge/1.0 (<contact>)`: the contact is
`CONTENT_CONTACT_EMAIL` from `docker/env/artisan.env` when set, else `https://github.com/abekarovski/footy-knowledge`.
When Wikidata still fails after the client's retries, it prints `Wikidata check failed: <message>`, syncs nothing
and exits non-zero. `--path=<dir>` syncs another pack directory instead of this one.
