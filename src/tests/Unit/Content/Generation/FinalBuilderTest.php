<?php

use App\Catalogue\Fetch\Competitions;
use App\Content\Generation\Associations\FinalBuilder;
use App\Enums\Position;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;

/**
 * Whether a guess solves the final, as App\Game\Rounds\AssociationsRound::guess() decides it.
 *
 * @param  array{text: string, accept: list<string>, keyword_groups: list<list<string>>}  $final
 */
function builtFinalAccepts(array $final, string $guess): bool
{
    $guess = TextNormalizer::norm($guess);

    return (new AnswerMatcher)->hasKeys($guess, $final['keyword_groups'])
        || in_array($guess, array_map(TextNormalizer::norm(...), [$final['text'], ...$final['accept']]), true);
}

it('has keys for exactly the imported competitions', function () {
    $keys = array_keys(FinalBuilder::COMPETITION_KEYS);
    $qids = Competitions::qids();
    sort($keys);
    sort($qids);

    expect($keys)->toBe($qids)
        ->and(FinalBuilder::COMPETITION_KEYS)->toBe([
            'Q18756' => ['champions league', 'european cup', ' ucl ', ' cl '],
            'Q9448' => ['premier league'],
            'Q19317' => ['world cup'],
            'Q260858' => [' euro ', ' euros ', 'european championship'],
            'Q82595' => ['bundesliga'],
            'Q324867' => ['la liga', 'laliga', 'primera division'],
            'Q15804' => [' serie a '],
            'Q13394' => ['ligue 1', 'ligue un'],
        ]);
});

it('keys a team by its display name and every long enough name, unique and sorted', function () {
    expect(FinalBuilder::keys('Real Madrid', ['Real Madrid CF', 'real madrid', 'Real', 'RMA', 'Los Blancos', 'Merengues']))
        ->toBe([' los blancos ', ' merengues ', ' real madrid ', ' real madrid cf '])
        // The display name counts however short it is; another name needs 5 characters after norm().
        ->and(FinalBuilder::keys('PSV', ['PSV', 'Boer', 'Ajax1']))->toBe([' ajax1 ', ' psv ']);
});

it('refuses a team with nothing to key', function () {
    FinalBuilder::keys('???', ['abc']);
})->throws(InvalidArgumentException::class);

it('builds the final of a shared club or nation', function () {
    $final = FinalBuilder::team('Real Madrid', ['Real Madrid CF', 'Real']);

    expect($final)->toBe(['text' => 'Real Madrid', 'accept' => [], 'keyword_groups' => [[' real madrid ', ' real madrid cf ']]])
        ->and(builtFinalAccepts($final, 'Real Madrid'))->toBeTrue()
        ->and(builtFinalAccepts($final, 'they all played for real madrid'))->toBeTrue()
        ->and(builtFinalAccepts($final, 'Barcelona'))->toBeFalse()
        ->and(builtFinalAccepts($final, 'Real'))->toBeFalse()
        ->and(builtFinalAccepts($final, 'Madrid'))->toBeFalse();

    $nation = FinalBuilder::team('Italy', ['Italy', 'Italia']);

    expect(builtFinalAccepts($nation, 'Italy'))->toBeTrue()
        ->and(builtFinalAccepts($nation, 'Italia'))->toBeTrue()
        ->and(builtFinalAccepts($nation, 'Spain'))->toBeFalse();
});

it('builds the final of the winners of a competition', function () {
    $final = FinalBuilder::winners('Q18756', 'UEFA Champions League');

    expect($final)->toBe([
        'text' => 'Won the UEFA Champions League',
        'accept' => ['UEFA Champions League'],
        'keyword_groups' => [['champions league', 'european cup', ' ucl ', ' cl ']],
    ])
        ->and(builtFinalAccepts($final, 'Champions League'))->toBeTrue()
        ->and(builtFinalAccepts($final, 'UCL'))->toBeTrue()
        ->and(builtFinalAccepts($final, 'European Cup winners'))->toBeTrue()
        ->and(builtFinalAccepts($final, 'Europa League'))->toBeFalse()
        ->and(builtFinalAccepts($final, 'Club World Cup'))->toBeFalse();
});

it('builds a final for every imported competition that accepts its name', function (string $qid, string $name, string $right, string $wrong) {
    $final = FinalBuilder::winners($qid, $name);

    expect(builtFinalAccepts($final, $name))->toBeTrue()
        ->and(builtFinalAccepts($final, $right))->toBeTrue()
        ->and(builtFinalAccepts($final, $wrong))->toBeFalse();
})->with([
    ['Q9448', 'Premier League', 'won the premier league', 'La Liga'],
    ['Q19317', 'FIFA World Cup', 'World Cup', 'Euro'],
    ['Q260858', 'UEFA European Championship', 'Euros', 'European Cup'],
    ['Q82595', 'Bundesliga', 'the Bundesliga', 'Serie A'],
    ['Q324867', 'La Liga', 'LaLiga', 'Ligue 1'],
    ['Q15804', 'Serie A', 'Serie A', 'Serie B'],
    ['Q13394', 'Ligue 1', 'Ligue Un', 'Ligue 2'],
]);

it('refuses a competition without keys', function () {
    FinalBuilder::winners('Q1', 'Intertoto Cup');
})->throws(InvalidArgumentException::class, 'Q1');

it('builds the final of one squad, which needs the team and the tournament', function () {
    $final = FinalBuilder::squad('Scotland', [' scotland '], '2021 UEFA European Championship', 2021, 'Q260858');

    expect($final)->toBe([
        'text' => 'Scotland at the 2021 UEFA European Championship',
        'accept' => [],
        'keyword_groups' => [[' scotland '], [' 2021 ', ' euro ', ' euros ', 'european championship']],
    ])
        ->and(builtFinalAccepts($final, 'Scotland Euro 2020'))->toBeTrue()
        ->and(builtFinalAccepts($final, 'Scotland 2021'))->toBeTrue()
        ->and(builtFinalAccepts($final, 'Scotland at the 2021 UEFA European Championship'))->toBeTrue()
        ->and(builtFinalAccepts($final, 'Scotland'))->toBeFalse()
        ->and(builtFinalAccepts($final, 'Euro 2020'))->toBeFalse()
        ->and(builtFinalAccepts($final, 'England Euro 2020'))->toBeFalse();
});

it('builds the final of players born in one year', function (Position $position, string $plural) {
    $final = FinalBuilder::born($position, 1987);

    expect($final)->toBe(['text' => "{$plural} born in 1987", 'accept' => ['1987', 'born in 1987'], 'keyword_groups' => [[' 1987 ']]])
        ->and(builtFinalAccepts($final, '1987'))->toBeTrue()
        ->and(builtFinalAccepts($final, 'all born in 1987'))->toBeTrue()
        ->and(builtFinalAccepts($final, '1988'))->toBeFalse()
        ->and(builtFinalAccepts($final, $plural))->toBeFalse();
})->with([
    [Position::Goalkeeper, 'Goalkeepers'],
    [Position::Defender, 'Defenders'],
    [Position::Midfielder, 'Midfielders'],
    [Position::Forward, 'Forwards'],
]);

it('builds the final of players of two clubs, which needs both', function () {
    $final = FinalBuilder::twoClubs('Arsenal', [' arsenal '], 'Barcelona', [' barca ', ' barcelona ']);

    expect($final)->toBe([
        'text' => 'Played for Arsenal and Barcelona',
        'accept' => [],
        'keyword_groups' => [[' arsenal '], [' barca ', ' barcelona ']],
    ])
        ->and(builtFinalAccepts($final, 'Arsenal and Barcelona'))->toBeTrue()
        ->and(builtFinalAccepts($final, 'barca, arsenal'))->toBeTrue()
        ->and(builtFinalAccepts($final, 'Arsenal'))->toBeFalse()
        ->and(builtFinalAccepts($final, 'Arsenal and Chelsea'))->toBeFalse();
});

it('builds the final of clubs founded in one year', function () {
    $final = FinalBuilder::founded(1899);

    expect($final)->toBe(['text' => 'Founded in 1899', 'accept' => ['1899', 'founded in 1899'], 'keyword_groups' => [[' 1899 ']]])
        ->and(builtFinalAccepts($final, '1899'))->toBeTrue()
        ->and(builtFinalAccepts($final, 'clubs from 1899'))->toBeTrue()
        ->and(builtFinalAccepts($final, '1900'))->toBeFalse();
});

it('builds the final of one shirt number of a team', function () {
    $final = FinalBuilder::shirt(10, 'Brazil');

    expect($final)->toBe(['text' => 'Wore number 10 for Brazil', 'accept' => ['10', 'number 10'], 'keyword_groups' => [[' 10 ']]])
        ->and(builtFinalAccepts($final, '10'))->toBeTrue()
        ->and(builtFinalAccepts($final, 'the number 10 shirt'))->toBeTrue()
        ->and(builtFinalAccepts($final, '100'))->toBeFalse()
        ->and(builtFinalAccepts($final, '9'))->toBeFalse()
        ->and(builtFinalAccepts($final, 'Brazil'))->toBeFalse();
});
