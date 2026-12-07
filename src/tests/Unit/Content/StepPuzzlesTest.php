<?php

use App\Content\Generation\Clue;
use App\Content\Generation\StepCandidate;
use App\Content\Generation\StepPuzzles;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;

/**
 * One clue of a hand-made candidate: its own type, a fact of its own unless $fact says one, no keys unless $keys says
 * some, and a predicate of its own (so it can open a puzzle) unless $match is false (never a first clue) or an array.
 *
 * @param  list<string>  $keys
 * @param  array<string, int|string>|bool  $match
 */
function spClue(int $rank, string $text, int $sitelinks = 0, array $tags = [], ?string $type = null, ?string $fact = null, array $keys = [], array|bool $match = true): Clue
{
    return new Clue(
        $type ?? 'type'.$rank, $rank, $text, $sitelinks, [['url' => 'https://www.wikidata.org/wiki/Q1', 'note' => $text]], $tags,
        fact: $fact ?? 'fact:'.$text, keys: $keys, match: is_array($match) ? $match : ($match ? ['rule' => 'test', 'clue' => $text] : null),
    );
}

/**
 * Clues of the ranks 1 to $count whose texts no other candidate shares.
 *
 * @return list<Clue>
 */
function spClues(string $qid, int $count = 7): array
{
    return array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank for $qid"), range(1, $count));
}

/**
 * @param  list<string>  $aliases
 * @param  list<Clue>|null  $clues
 * @param  list<string>  $tags
 */
function spCandidate(string $kind, string $qid, string $name, ?int $sitelinks = 100, array $aliases = [], ?string $nation = null, ?array $clues = null, array $tags = [], ?int $rating = null): StepCandidate
{
    return new StepCandidate($kind, $qid, $name, $sitelinks, $aliases, $nation, $tags, $clues ?? spClues($qid), rating: $rating);
}

/**
 * @param  list<StepCandidate>  $candidates
 * @param  list<array{answer: string, first: string}>  $hand
 * @param  list<string>  $nations
 * @param  (Closure(string, array<string, int|string>): int)|null  $counter
 * @return array{items: list<array<string, mixed>>, skipped: array<string, int>}
 */
function spBuild(array $candidates, array $hand = [], array $nations = [], int $maxPerType = 1, ?Closure $counter = null, int $maxCandidates = 5): array
{
    $config = [
        'max_per_type' => $maxPerType,
        'first_clue_max_candidates' => $maxCandidates,
        'min_sitelinks' => ['player' => 50, 'club' => 50, 'nation' => 60, 'stadium' => 30, 'competition' => 80],
        'tiers' => ['player' => [100, 70], 'club' => [100, 70], 'nation' => [90, 75], 'stadium' => [60, 45], 'competition' => [100, 80]],
    ];

    return (new StepPuzzles($config, new AnswerMatcher, $counter))->build($candidates, $hand, $nations);
}

/** The one item a single candidate gives. */
function spItem(StepCandidate $candidate): array
{
    $items = spBuild([$candidate])['items'];
    expect($items)->toHaveCount(1);

    return $items[0];
}

/** Whether a round of the item would take the guess: the answer's stored spellings and the item's extra ones. */
function spAccepts(array $item, StepCandidate $candidate, string $guess): bool
{
    $accepted = array_map(TextNormalizer::norm(...), [$candidate->name, ...$candidate->aliases, ...$item['extra_aliases']]);

    return (new AnswerMatcher)->isName(TextNormalizer::norm($guess), array_values(array_unique($accepted)));
}

/** @return list<string> */
function spTexts(array $item): array
{
    return array_column($item['steps'], 'text');
}

/** @return array<string, int> */
function spSkipped(array $counts = []): array
{
    return [...['generic_word' => 0, 'given_name' => 0, 'hand_written' => 0, 'long_name' => 0, 'no_first_clue' => 0, 'repeated_facts' => 0, 'same_first_step' => 0, 'too_few_clues' => 0], ...$counts];
}

it('emits an item with its keys in order', function () {
    $candidate = spCandidate('player', 'Q615', 'Lionel Messi', 150);

    $result = spBuild([$candidate]);

    expect($result['skipped'])->toBe(spSkipped())
        ->and($result['items'])->toBe([[
            'key' => 'player-q615',
            'kind' => 'player',
            'answer' => 'Q615',
            'name' => 'Lionel Messi',
            'extra_aliases' => ['Messi'],
            'difficulty' => 1,
            'tags' => ['Q615'],
            'first' => ['match' => ['rule' => 'test', 'clue' => 'Hint 1 for Q615'], 'candidates' => 1],
            'steps' => array_map(fn (int $rank): array => [
                'type' => "type$rank",
                'rank' => $rank,
                'fact' => "fact:Hint $rank for Q615",
                'keys' => [],
                'text' => "Hint $rank for Q615",
                'sources' => [['url' => 'https://www.wikidata.org/wiki/Q1', 'note' => "Hint $rank for Q615"]],
            ], range(1, 7)),
        ]]);
});

it('keeps the order of the candidates', function () {
    $keys = array_column(spBuild([
        spCandidate('player', 'Q9', 'Aldo Berni'),
        spCandidate('player', 'Q10', 'Bruno Carli'),
        spCandidate('club', 'Q2', 'Torvik Falcons'),
        spCandidate('nation', 'Q3', 'Elbonia'),
        spCandidate('stadium', 'Q4', 'Wembley Stadium'),
        spCandidate('competition', 'Q5', 'Northern Shield'),
    ])['items'], 'key');

    expect($keys)->toBe(['player-q9', 'player-q10', 'club-q2', 'nation-q3', 'stadium-q4', 'competition-q5']);
});

it('skips an answer that has a hand-written puzzle', function () {
    $result = spBuild(
        [spCandidate('player', 'Q1', 'Aldo Berni'), spCandidate('player', 'Q2', 'Bruno Carli')],
        [['answer' => 'Q1', 'first' => 'Something else']],
    );

    expect(array_column($result['items'], 'answer'))->toBe(['Q2'])
        ->and($result['skipped'])->toBe(spSkipped(['hand_written' => 1]));
});

it('adds the family name of a player, also when another player shares it', function () {
    $gary = spCandidate('player', 'Q1', 'Gary Neville');
    $phil = spCandidate('player', 'Q2', 'Phil Neville', 60);

    $items = spBuild([$gary, $phil])['items'];

    expect(array_column($items, 'extra_aliases'))->toBe([['Neville'], ['Neville']])
        ->and(spAccepts($items[0], $gary, 'neville'))->toBeTrue()
        ->and(spAccepts($items[1], $phil, 'neville'))->toBeTrue()
        ->and(spAccepts($items[0], $gary, 'gary'))->toBeFalse()
        ->and(spAccepts($items[1], $phil, 'phil'))->toBeFalse();
});

it('takes the first word as the family name for a nation that puts it first', function () {
    $son = spCandidate('player', 'Q1', 'Son Heung-min', nation: 'Q884');

    $item = spItem($son);

    expect($item['extra_aliases'])->toBe(['Son'])
        ->and(spAccepts($item, $son, 'Heung-min'))->toBeFalse();
});

it('adds no extra alias that is already accepted', function () {
    expect(spItem(spCandidate('player', 'Q1', 'Lionel Messi', aliases: ['MESSI']))['extra_aliases'])->toBe([])
        ->and(spItem(spCandidate('player', 'Q2', 'Pelé'))['extra_aliases'])->toBe([])
        ->and(spItem(spCandidate('competition', 'Q260858', 'UEFA European Championship', aliases: ['Euros']))['extra_aliases'])
        ->toBe(['Euro', 'European Championship']);
});

it('adds the short names of a competition in their order', function () {
    expect(spItem(spCandidate('competition', 'Q260858', 'UEFA Nations Trophy'))['extra_aliases'])
        ->toBe(['Euro', 'Euros', 'European Championship'])
        ->and(spItem(spCandidate('competition', 'Q15804', 'Northern Shield'))['extra_aliases'])->toBe([])
        ->and(spItem(spCandidate('nation', 'Q3', 'Elbonia'))['extra_aliases'])->toBe([]);
});

it('gives a shared short form to the candidate of the kind with more sitelinks', function (string $kind, string $low, string $high, string $short) {
    $items = spBuild([
        spCandidate($kind, 'Q1', $low, 60),
        spCandidate($kind, 'Q2', $high, 90),
    ])['items'];

    expect(array_column($items, 'extra_aliases'))->toBe([[], [$short]]);
})->with([
    'clubs' => ['club', 'AFC Torvik', 'Torvik F.C.', 'Torvik'],
    'stadiums' => ['stadium', 'Torvik Stadium', 'Torvik Arena', 'Torvik'],
]);

it('gives a shared short form to the lower QID number on a tie', function () {
    $items = spBuild([
        spCandidate('club', 'Q9', 'AFC Torvik'),
        spCandidate('club', 'Q10', 'Torvik F.C.'),
    ])['items'];

    expect(array_column($items, 'extra_aliases'))->toBe([['Torvik'], []]);
});

it('keeps a short form shared by a club and a stadium on both', function () {
    $items = spBuild([
        spCandidate('club', 'Q1', 'FC Torvik'),
        spCandidate('stadium', 'Q2', 'Torvik Stadium'),
    ])['items'];

    expect(array_column($items, 'extra_aliases'))->toBe([['Torvik'], ['Torvik']]);
});

it('accepts neither FC nor Stadium for a club or a stadium', function () {
    $club = spCandidate('club', 'Q1', 'FC Barcelona', aliases: ['Barça']);
    $stadium = spCandidate('stadium', 'Q2', 'Wembley Stadium');

    $items = spBuild([$club, $stadium])['items'];

    expect(array_column($items, 'extra_aliases'))->toBe([['Barcelona'], ['Wembley']])
        ->and(spAccepts($items[0], $club, 'FC'))->toBeFalse()
        ->and(spAccepts($items[1], $stadium, 'Stadium'))->toBeFalse();
});

it('drops a short form a guess of Stadium would pass', function () {
    $stadium = spCandidate('stadium', 'Q1', 'Stadiumi Park');

    $item = spItem($stadium);

    expect($item['extra_aliases'])->toBe([])
        ->and(spAccepts($item, $stadium, 'Stadium'))->toBeFalse();
});

it('adds no short form that a guess of a generic word would pass', function (string $kind, string $name, string $guess) {
    $candidate = spCandidate($kind, 'Q1', $name);

    $item = spItem($candidate);

    expect($item['extra_aliases'])->toBe([])
        ->and(spAccepts($item, $candidate, $guess))->toBeFalse();
})->with([
    ['stadium', 'University Stadium', 'University'],
    ['stadium', 'Central Stadium', 'Central'],
    ['stadium', 'Memorial Stadium', 'Memorial'],
    ['stadium', 'National Sports Stadium', 'Sports'],
    ['stadium', 'Stadionul Municipal', 'Stadionul'],
    ['stadium', 'County Ground', 'County'],
    ['stadium', 'United Park', 'United'],
    ['stadium', 'International Stadium', 'International'],
    ['stadium', 'Stadion Miejski', 'Miejski'],
    ['stadium', 'Estadio Nacional Dinamo', 'Dinamo'],
    'a typo away from a generic word' => ['stadium', 'Universitary Olympic Stadium', 'University'],
    'generic words only' => ['stadium', 'Central Sports Park', 'Central Sports'],
    ['club', 'Athletic Club', 'Athletic'],
    ['club', 'United F.C.', 'United'],
    ['club', 'FC Dynamo', 'Dynamo'],
]);

it('keeps a short form that names the answer', function (string $kind, string $name, string $short, string $generic) {
    $candidate = spCandidate($kind, 'Q1', $name);

    $item = spItem($candidate);

    expect($item['extra_aliases'])->toBe([$short])
        ->and(spAccepts($item, $candidate, $short))->toBeTrue()
        ->and(spAccepts($item, $candidate, $generic))->toBeFalse();
})->with([
    ['stadium', 'Dignity Health Sports Park', 'Dignity Health Sports', 'Sports'],
    ['stadium', 'Anfield Stadium', 'Anfield', 'Field'],
    ['stadium', 'Estadio Santiago Bernabéu', 'Santiago Bernabéu', 'Estadio'],
    ['club', 'Rangers F.C.', 'Rangers', 'FC'],
    ['club', 'Celtic F.C.', 'Celtic', 'FC'],
    ['club', 'Manchester United F.C.', 'Manchester United', 'United'],
    'a name near a generic word of another language' => ['stadium', 'Madejski Stadium', 'Madejski', 'Stadium'],
    'a name near a generic word' => ['club', 'FC Internacional', 'Internacional', 'FC'],
    ['stadium', 'Estadio Centenario', 'Centenario', 'Estadio'],
    ['stadium', 'Victoria Park', 'Victoria', 'Park'],
    ['club', 'Larne F.C.', 'Larne', 'FC'],
]);

it('skips a club or a stadium whose stored spellings pass a guess of FC or Stadium', function (string $kind, string $name, array $aliases) {
    $result = spBuild([spCandidate($kind, 'Q1', $name, aliases: $aliases)]);

    expect($result['items'])->toBe([])
        ->and($result['skipped'])->toBe(spSkipped(['generic_word' => 1]));
})->with([
    ['club', 'Torvik F.C.', ['FC']],
    ['club', 'Torvik F.C.', ['Stadium']],
    ['stadium', 'Torvik Arena', ['Stadium']],
    ['stadium', 'Stadium 1', []],
    ['stadium', 'Torvik Arena', ['FC']],
]);

it('keeps a club whose catalogue nickname is a word many names share', function () {
    expect(spItem(spCandidate('club', 'Q1', 'Torvik City F.C.', aliases: ['City']))['extra_aliases'])->toBe(['Torvik City']);
});

it('skips a player whose given name would be accepted', function (string $name, array $aliases, ?string $nation) {
    $result = spBuild([spCandidate('player', 'Q1', $name, aliases: $aliases, nation: $nation)]);

    expect($result['items'])->toBe([])
        ->and($result['skipped'])->toBe(spSkipped(['given_name' => 1]));
})->with([
    'a stored alias' => ['Ronaldo Nazário', ['Ronaldo'], null],
    'a typo away from the family name' => ['Marcos Marcus', [], null],
    'the family name comes first' => ['Park Ji-sung', ['Ji Sung'], 'Q884'],
]);

it('rejects the first name of a player it emits', function () {
    $messi = spCandidate('player', 'Q1', 'Lionel Messi', aliases: ['Leo Messi']);

    expect(spAccepts(spItem($messi), $messi, 'Lionel'))->toBeFalse();
});

it('skips a candidate no guess can solve: every spelling it accepts has more than four words', function () {
    // The short form "Torvik of the Northern Coast" has five words as well.
    $result = spBuild([spCandidate('stadium', 'Q1', 'Arena Torvik of the Northern Coast', aliases: ['The Torvik Bowl by the Sea'])]);

    expect($result['items'])->toBe([])
        ->and($result['skipped'])->toBe(spSkipped(['long_name' => 1]));
});

it('keeps a candidate one of whose spellings a guess can reach', function (string $kind, string $qid, string $name, array $aliases, string $guess) {
    $candidate = spCandidate($kind, $qid, $name, aliases: $aliases);

    expect(spAccepts(spItem($candidate), $candidate, $guess))->toBeTrue();
})->with([
    'an alias of four words' => ['stadium', 'Q1', 'Arena Torvik of the Northern Coast', ['Torvik by the Sea'], 'Torvik by the Sea'],
    'an extra alias' => ['competition', 'Q18756', 'The Union of European Football Champion Clubs Cup', [], 'Champions League'],
]);

it('drops a clue that holds a word of the answer', function () {
    $club = spCandidate('club', 'Q1', 'Real Madrid CF', aliases: ['Los Blancos'], clues: [
        spClue(1, 'Based in Madrid'),
        spClue(2, 'Known as the BLANCOS'),
        spClue(3, 'A football club from Spain'),
        spClue(4, 'Plays in the Liga'),
        ...array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank"), range(5, 9)),
    ]);

    expect(spTexts(spItem($club)))->toBe(['A football club from Spain', 'Plays in the Liga', 'Hint 5', 'Hint 6', 'Hint 7', 'Hint 8', 'Hint 9']);
});

it('drops a clue that holds a word of an extra alias', function () {
    $competition = spCandidate('competition', 'Q260858', 'Nations Trophy', clues: [spClue(1, 'Also called the Euros'), ...spClues('Q1')]);

    expect(spTexts(spItem($competition)))->not->toContain('Also called the Euros');
});

it('drops a clue that holds a guess the round would take', function (string $kind, string $name, ?string $nation, string $clue, string $guess) {
    $candidate = spCandidate($kind, 'Q1', $name, nation: $nation, clues: [spClue(1, $clue), ...spClues('Q1')]);

    $item = spItem($candidate);

    expect(spAccepts($item, $candidate, $guess))->toBeTrue()
        ->and(spTexts($item))->toBe(array_map(fn (int $rank): string => "Hint $rank for Q1", range(1, 7)));
})->with([
    'a city one letter from the club' => ['club', 'Sevilla FC', null, 'Based in Seville', 'Seville'],
    'a club one letter from the stadium' => ['stadium', 'Mineirão', null, 'Home of Clube Atlético Mineiro', 'Mineiro'],
    // "Park" is an exempt stadium word, here it is the family name.
    'a family name that is an exempt word' => ['player', 'Park Ji-Sung', 'Q884', 'Played for Queens Park Rangers from 2012 to 2014', 'Park'],
    'the answer written in two words' => ['club', 'Torvik', null, 'Based in Tor Vik', 'Tor Vik'],
]);

it('keeps one of two clues with the same words, the harder one', function () {
    $club = spCandidate('club', 'Q1', 'Torvik Falcons', clues: [
        spClue(9, 'founded, in 1900!'),
        ...array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank"), range(2, 7)),
        spClue(1, 'Founded in 1900'),
    ]);

    expect(spTexts(spItem($club)))->toBe(['Founded in 1900', 'Hint 2', 'Hint 3', 'Hint 4', 'Hint 5', 'Hint 6', 'Hint 7']);
});

it('orders clues by rank, then sitelinks, then text', function () {
    $club = spCandidate('club', 'Q1', 'Torvik Falcons', clues: [
        spClue(4, 'Zeta', 5, type: 'a'),
        spClue(2, 'Gamma', 80, type: 'b'),
        spClue(4, 'Alpha', 9, type: 'c'),
        spClue(1, 'Beta', 200, type: 'd'),
        spClue(2, 'Delta', 10, type: 'e'),
        spClue(4, 'Eta', 5, type: 'f'),
        spClue(3, 'Theta', type: 'g'),
    ]);

    expect(spTexts(spItem($club)))->toBe(['Beta', 'Delta', 'Gamma', 'Theta', 'Eta', 'Zeta', 'Alpha']);
});

it('keeps the four hardest and the three easiest of more than seven clues', function () {
    $club = spCandidate('club', 'Q1', 'Torvik Falcons', clues: array_reverse(spClues('Q1', 10)));

    expect(spTexts(spItem($club)))->toBe(array_map(fn (int $rank): string => "Hint $rank for Q1", [1, 2, 3, 4, 8, 9, 10]));
});

it('skips a candidate with fewer than seven usable clues', function () {
    $result = spBuild([
        spCandidate('club', 'Q1', 'Torvik Falcons', clues: spClues('Q1', 6)),
        spCandidate('club', 'Q2', 'Elbon Hawks', clues: [...spClues('Q2', 6), spClue(7, 'Home of the Hawks')]),
    ]);

    expect($result['items'])->toBe([])
        ->and($result['skipped'])->toBe(spSkipped(['too_few_clues' => 2]));
});

it('grades the difficulty by the sitelinks and the tiers of the kind', function (string $kind, ?int $sitelinks, int $difficulty) {
    expect(spItem(spCandidate($kind, 'Q1', 'Torvik Falcons', $sitelinks))['difficulty'])->toBe($difficulty);
})->with([
    ['player', 100, 1],
    ['player', 99, 2],
    ['player', 70, 2],
    ['player', 69, 3],
    ['player', null, 3],
    ['nation', 90, 1],
    ['nation', 75, 2],
    ['stadium', 60, 1],
    ['stadium', 44, 3],
    ['competition', 80, 2],
]);

it('tags the answer, its own tags and what the kept clues name, in QID order', function () {
    $clues = spClues('Q5', 8);
    $clues[0] = spClue(1, 'Hint one', tags: ['Q100', 'Q20']);
    $clues[4] = spClue(5, 'Hint five', tags: ['Q999']);
    $clues[7] = spClue(8, 'Hint eight', tags: ['Q20', 'Q3', 'Q5']);

    expect(spItem(spCandidate('nation', 'Q5', 'Elbonia', clues: $clues, tags: ['Q1000']))['tags'])
        ->toBe(['Q3', 'Q5', 'Q20', 'Q100', 'Q1000']);
});

it('skips a candidate whose first step a hand-written puzzle has, and keeps equal first steps of generated puzzles', function () {
    $first = fn (string $qid, string $text): array => [spClue(1, $text), ...array_slice(spClues($qid), 1)];

    $result = spBuild(
        [
            spCandidate('club', 'Q1', 'Torvik Falcons', clues: $first('Q1', 'Won the 1900 Cup!')),
            spCandidate('club', 'Q2', 'Elbon Hawks', clues: $first('Q2', 'Opened in 1923')),
            spCandidate('club', 'Q3', 'Marden Rooks', clues: $first('Q3', 'opened in 1923.')),
        ],
        [['answer' => 'Q99', 'first' => 'won the 1900 cup']],
    );

    // Q1 opens like the hand-written puzzle; Q2 and Q3 open alike and both stay.
    expect(array_column($result['items'], 'answer'))->toBe(['Q2', 'Q3'])
        ->and($result['skipped'])->toBe(spSkipped(['same_first_step' => 1]));
});

it('gives the same result for the same input', function () {
    $candidates = [spCandidate('player', 'Q1', 'Aldo Berni'), spCandidate('club', 'Q2', 'FC Torvik', clues: spClues('Q2', 10))];

    expect(spBuild($candidates, nations: ['Italy']))->toBe(spBuild($candidates, nations: ['Italy']));
});

it('adds no short form that names a nation', function () {
    $items = spBuild([spCandidate('club', 'Q1', 'FC Andorra'), spCandidate('stadium', 'Q2', 'Stade de France')], nations: ['Andorra', 'France'])['items'];

    expect(array_column($items, 'extra_aliases'))->toBe([[], []]);
});

it('writes each step as type, rank, fact, keys, text and one source', function () {
    $club = spCandidate('club', 'Q1', 'Torvik Falcons', clues: [
        spClue(1, 'Founded in 1900', 5, type: 'founded', fact: 'founded', keys: ['edition:Q5', 'entity:Q6']),
        ...array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank"), range(2, 7)),
    ]);

    $step = spItem($club)['steps'][0];

    expect(array_keys($step))->toBe(['type', 'rank', 'fact', 'keys', 'text', 'sources'])
        ->and($step['type'])->toBe('founded')
        ->and($step['rank'])->toBe(1)
        ->and($step['fact'])->toBe('founded')
        ->and($step['keys'])->toBe(['edition:Q5', 'entity:Q6'])
        ->and($step['text'])->toBe('Founded in 1900');
});

it('keeps the first of two clues that state the same fact', function () {
    $club = spCandidate('club', 'Q1', 'Torvik Falcons', clues: [
        spClue(1, 'Hint 1'),
        spClue(2, 'Hint 2', fact: 'club:Q5'),
        spClue(3, 'Hint 3'),
        spClue(4, 'Hint 4', fact: 'club:Q5'),
        spClue(5, 'Hint 5'),
        spClue(6, 'Hint 6'),
        spClue(7, 'Hint 7'),
        spClue(8, 'Hint 8'),
    ]);

    $item = spItem($club);

    expect(spTexts($item))->toBe(['Hint 1', 'Hint 2', 'Hint 3', 'Hint 5', 'Hint 6', 'Hint 7', 'Hint 8'])
        ->and(array_column($item['steps'], 'fact'))->toBe(['fact:Hint 1', 'club:Q5', 'fact:Hint 3', 'fact:Hint 5', 'fact:Hint 6', 'fact:Hint 7', 'fact:Hint 8']);
});

it('keeps the first clue of a type and drops the later ones', function () {
    $clues = [
        spClue(1, 'Hint 1', type: 'club'),
        spClue(2, 'Hint 2', type: 'club'),
        spClue(3, 'Hint 3', type: 'club'),
        ...array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank"), range(4, 10)),
    ];

    $items = spBuild([spCandidate('club', 'Q1', 'Torvik Falcons', clues: $clues)])['items'];

    expect(spTexts($items[0]))->toBe(array_map(fn (int $rank): string => "Hint $rank", [1, 4, 5, 6, 8, 9, 10]));
});

it('keeps as many clues of a type as the limit says, the first ones', function () {
    $clues = [
        ...array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank", type: 'club'), range(1, 4)),
        ...array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank"), range(5, 10)),
    ];

    $items = spBuild([spCandidate('club', 'Q1', 'Torvik Falcons', clues: $clues)], maxPerType: 2)['items'];

    expect(spTexts($items[0]))->toBe(array_map(fn (int $rank): string => "Hint $rank", [1, 2, 5, 6, 8, 9, 10]));
});

it('skips a candidate whose clues the cap per type leaves under seven, as repeated facts', function () {
    $clues = array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank", type: 'club'), range(1, 7));

    $result = spBuild([spCandidate('club', 'Q1', 'Torvik Falcons', clues: $clues)]);

    expect($result['items'])->toBe([])
        ->and($result['skipped'])->toBe(spSkipped(['repeated_facts' => 1]));
});

it('applies the fact rule and the cap before it cuts to seven', function () {
    // 13 clues: a fact twice (-1), five of one type (-4) leave 8, cut to the first four and the last three.
    $clues = [
        spClue(1, 'Hint 1', fact: 'x'),
        spClue(2, 'Hint 2', fact: 'x'),
        ...array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank", type: 'club'), range(3, 7)),
        ...array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank"), range(8, 13)),
    ];

    expect(spTexts(spItem(spCandidate('club', 'Q1', 'Torvik Falcons', clues: $clues))))->toBe(['Hint 1', 'Hint 3', 'Hint 8', 'Hint 9', 'Hint 11', 'Hint 12', 'Hint 13']);
});

it('drops a clue that names what a kept clue names, the later one', function () {
    $clues = [
        spClue(1, 'Hint 1', keys: ['edition:Q10', 'entity:Q20']),
        spClue(2, 'Hint 2', keys: ['entity:Q20']),
        spClue(3, 'Hint 3', keys: ['edition:Q10']),
        spClue(4, 'Hint 4', keys: ['edition:Q11', 'entity:Q20']),
        spClue(5, 'Hint 5', keys: ['edition:Q11']),
        spClue(6, 'Hint 6', keys: ['entity:Q21']),
        spClue(7, 'Hint 7'),
        spClue(8, 'Hint 8'),
        spClue(9, 'Hint 9', keys: ['entity:Q21']),
        spClue(10, 'Hint 10'),
        spClue(11, 'Hint 11'),
    ];

    $item = spItem(spCandidate('club', 'Q1', 'Torvik Falcons', clues: $clues));

    // Hint 4 is dropped for Q20, so its edition Q11 is not taken and Hint 5 stays.
    expect(spTexts($item))->toBe(['Hint 1', 'Hint 5', 'Hint 6', 'Hint 7', 'Hint 8', 'Hint 10', 'Hint 11'])
        ->and(array_column($item['steps'], 'keys'))->toBe([['edition:Q10', 'entity:Q20'], ['edition:Q11'], ['entity:Q21'], [], [], [], []]);
});

it('drops a second location clue', function () {
    $clues = [
        spClue(1, 'Hint 1'),
        spClue(2, 'Located in Portville, Testland', type: 'place', keys: ['place', 'entity:Q5']),
        spClue(3, 'Located in Testland', type: 'nation', keys: ['place']),
        ...array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank"), range(4, 9)),
    ];

    expect(spTexts(spItem(spCandidate('stadium', 'Q1', 'Torvik Arena', clues: $clues))))
        ->toBe(['Hint 1', 'Located in Portville, Testland', 'Hint 4', 'Hint 5', 'Hint 7', 'Hint 8', 'Hint 9']);
});

it('skips a candidate whose clues name the same things over and over, as repeated facts', function () {
    $clues = array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank", keys: ['edition:Q10']), range(1, 8));

    $result = spBuild([spCandidate('player', 'Q1', 'Aldo Berni', clues: $clues)]);

    expect($result['items'])->toBe([])
        ->and($result['skipped'])->toBe(spSkipped(['repeated_facts' => 1]));
});

it('skips a candidate with fewer than seven clues as too few clues, not as repeated facts', function () {
    $clues = [spClue(1, 'Hint 1', keys: ['entity:Q9']), spClue(2, 'Hint 2', keys: ['entity:Q9']), ...array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank"), range(3, 6))];

    expect(spBuild([spCandidate('player', 'Q1', 'Aldo Berni', clues: $clues)])['skipped'])->toBe(spSkipped(['too_few_clues' => 1]));
});

it('opens with the first clue whose count is within the limit and drops the clues before it', function () {
    $counts = ['Hint 1' => 12, 'Hint 2' => 6, 'Hint 3' => 5, 'Hint 4' => 1];
    $asked = [];
    $counter = function (string $kind, array $match) use ($counts, &$asked): int {
        $asked[] = [$kind, $match['clue']];

        return $counts[$match['clue']];
    };
    $clues = array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank"), range(1, 9));

    $item = spBuild([spCandidate('player', 'Q1', 'Aldo Berni', clues: $clues)], counter: $counter)['items'][0];

    expect(spTexts($item))->toBe(array_map(fn (int $rank): string => "Hint $rank", range(3, 9)))
        ->and($item['first'])->toBe(['match' => ['rule' => 'test', 'clue' => 'Hint 3'], 'candidates' => 5])
        // The count is asked only as far as the first clue, with the kind of the answer.
        ->and($asked)->toBe([['player', 'Hint 1'], ['player', 'Hint 2'], ['player', 'Hint 3']]);
});

it('takes the limit of the first clue from the config', function () {
    $counter = fn (string $kind, array $match): int => 3;
    $candidates = [spCandidate('club', 'Q1', 'Torvik Falcons')];

    expect(spBuild($candidates, counter: $counter, maxCandidates: 3)['items'])->toHaveCount(1)
        ->and(spBuild($candidates, counter: $counter, maxCandidates: 2)['skipped'])->toBe(spSkipped(['no_first_clue' => 1]));
});

it('never opens with a bare type, a clue without a predicate or a clue true of nobody', function (string $type) {
    $clues = [
        spClue(1, 'Bare clue', type: $type),
        spClue(2, 'No predicate', match: false),
        spClue(3, 'True of nobody', match: ['rule' => 'test', 'clue' => 'nobody']),
        ...array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank"), range(4, 10)),
    ];
    $counter = fn (string $kind, array $match): int => $match['clue'] === 'nobody' ? 0 : 1;

    $item = spBuild([spCandidate('player', 'Q1', 'Aldo Berni', clues: $clues)], counter: $counter)['items'][0];

    expect($item['first']['match']['clue'])->toBe('Hint 4')
        ->and(spTexts($item))->toBe(array_map(fn (int $rank): string => "Hint $rank", range(4, 10)));
})->with(['born', 'position', 'capacity', 'caps']);

it('keeps a bare clue that comes after the first clue', function () {
    $clues = [spClue(1, 'Hint 1'), spClue(2, 'Born in 1987', type: 'born', match: false), ...array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank"), range(3, 7))];

    expect(spTexts(spItem(spCandidate('player', 'Q1', 'Aldo Berni', clues: $clues)))[1])->toBe('Born in 1987');
});

it('skips a candidate with no first clue', function () {
    $clues = [spClue(1, 'Born in 1987', type: 'born'), ...array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank", match: false), range(2, 9))];

    $result = spBuild([spCandidate('player', 'Q1', 'Aldo Berni', clues: $clues)]);

    expect($result['items'])->toBe([])
        ->and($result['skipped'])->toBe(spSkipped(['no_first_clue' => 1]));
});

it('skips a candidate whose clues after the first clue are fewer than seven, also with more clues before it', function () {
    $clues = array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank", match: $rank === 5), range(1, 10));

    $result = spBuild([spCandidate('player', 'Q1', 'Aldo Berni', clues: $clues)]);

    expect($result['items'])->toBe([])
        ->and($result['skipped'])->toBe(spSkipped(['too_few_clues' => 1]));
});

it('does not ask the counter about a clue that holds a word of the answer', function () {
    $asked = [];
    $counter = function (string $kind, array $match) use (&$asked): int {
        $asked[] = $match['clue'];

        return 1;
    };
    $clues = [spClue(1, 'Based in Torvik'), ...array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank"), range(2, 8))];

    $item = spBuild([spCandidate('club', 'Q1', 'Torvik Falcons', clues: $clues)], counter: $counter)['items'][0];

    expect($asked)->toBe(['Hint 2'])
        ->and($item['first']['match']['clue'])->toBe('Hint 2');
});

it('counts a first clue as 1 without a counter', function () {
    expect(spItem(spCandidate('club', 'Q1', 'Torvik Falcons'))['first']['candidates'])->toBe(1);
});

it('writes only the first source of a clue and the predicate of the first clue', function () {
    $sources = [['url' => 'https://www.wikidata.org/wiki/Q1', 'note' => 'Wikidata P1: Q1'], ['url' => 'https://github.com/martj42/international_results', 'note' => 'martj42 results.csv#L1']];
    $clues = [
        new Clue('shirt', 1, 'Wore number 6 for Italy at the 2020 UEFA European Championship', 40, $sources, [], fact: 'edition:Q9', keys: ['edition:Q9', 'entity:Q38'], match: ['rule' => 'shirt', 'edition' => 'Q9', 'team' => 'Q38', 'number' => 6]),
        ...array_map(fn (int $rank): Clue => spClue($rank, "Hint $rank"), range(2, 7)),
    ];

    $item = spItem(spCandidate('player', 'Q1', 'Aldo Berni', clues: $clues));

    expect($item['steps'][0]['sources'])->toBe([$sources[0]])
        ->and($item['first'])->toBe(['match' => ['rule' => 'shirt', 'edition' => 'Q9', 'team' => 'Q38', 'number' => 6], 'candidates' => 1]);
});

it('reads the difficulty from the rating when there is one, else from the sitelinks', function () {
    expect(spItem(spCandidate('stadium', 'Q1', 'Torvik Falcons', 100, rating: 40))['difficulty'])->toBe(3)
        ->and(spItem(spCandidate('stadium', 'Q2', 'Elbon Hawks', 40, rating: 100))['difficulty'])->toBe(1)
        ->and(spItem(spCandidate('stadium', 'Q3', 'Marden Rooks', 100))['difficulty'])->toBe(1)
        ->and(spItem(spCandidate('stadium', 'Q4', 'Orsk Kites', null, rating: 55))['difficulty'])->toBe(2);
});
