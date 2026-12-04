<?php

namespace App\Content\Generation\Associations;

use App\Enums\Position;
use App\Support\TextNormalizer;
use InvalidArgumentException;

/**
 * The final answer of a generated puzzle, per link kind. AssociationsRound::guess() takes a guess that has a key of
 * every keyword group inside " <guess> ", or that equals the text or an `accept` entry after TextNormalizer::norm().
 * A key padded with spaces matches whole words only. No group is ever empty.
 *
 * @phpstan-type FinalAnswer array{text: string, accept: list<string>, keyword_groups: list<list<string>>}
 */
final class FinalBuilder
{
    /** @var array<string, non-empty-list<string>> the keys of the competitions of App\Catalogue\Fetch\Competitions, by QID */
    public const array COMPETITION_KEYS = [
        'Q18756' => ['champions league', 'european cup', ' ucl ', ' cl '],
        'Q9448' => ['premier league'],
        'Q19317' => ['world cup'],
        'Q260858' => [' euro ', ' euros ', 'european championship'],
        'Q82595' => ['bundesliga'],
        'Q324867' => ['la liga', 'laliga', 'primera division'],
        'Q15804' => [' serie a '],
        'Q13394' => ['ligue 1', 'ligue un'],
    ];

    /** A name other than the one shown is a key only when its norm() has this many characters. */
    private const int NAME_KEY_MIN = 5;

    /**
     * The keyword group of a club or nation: the shown name and every long enough other name, each as whole words,
     * unique and sorted.
     *
     * @param  list<string>  $names  only names that mean no other entity
     * @return non-empty-list<string>
     *
     * @throws InvalidArgumentException when nothing is left to key after norm()
     */
    public static function keys(string $display, array $names): array
    {
        $long = array_filter(
            array_map(TextNormalizer::norm(...), $names),
            fn (string $norm) => mb_strlen($norm) >= self::NAME_KEY_MIN,
        );

        return self::group([TextNormalizer::norm($display), ...$long], $display);
    }

    /**
     * A shared club or nation.
     *
     * @param  list<string>  $names  as for keys()
     * @return FinalAnswer
     */
    public static function team(string $display, array $names): array
    {
        return self::answer($display, [], [self::keys($display, $names)]);
    }

    /**
     * @return FinalAnswer
     *
     * @throws InvalidArgumentException for a competition without keys
     */
    public static function winners(string $qid, string $name): array
    {
        return self::answer("Won the {$name}", [$name], [self::competitionKeys($qid)]);
    }

    /**
     * One squad: the guess names the team, and the year or the competition.
     *
     * @param  non-empty-list<string>  $teamKeys  the answer of keys() for the team
     * @return FinalAnswer
     *
     * @throws InvalidArgumentException for a competition without keys
     */
    public static function squad(string $team, array $teamKeys, string $editionName, int $year, string $competitionQid): array
    {
        return self::answer("{$team} at the {$editionName}", [], [$teamKeys, [" {$year} ", ...self::competitionKeys($competitionQid)]]);
    }

    /** @return FinalAnswer */
    public static function born(Position $p, int $y): array
    {
        $players = match ($p) {
            Position::Goalkeeper => 'Goalkeepers',
            Position::Defender => 'Defenders',
            Position::Midfielder => 'Midfielders',
            Position::Forward => 'Forwards',
        };

        return self::answer("{$players} born in {$y}", ["{$y}", "born in {$y}"], [[" {$y} "]]);
    }

    /**
     * Players of both clubs: the guess names each.
     *
     * @param  non-empty-list<string>  $aKeys  the answer of keys() for the first club
     * @param  non-empty-list<string>  $bKeys  the answer of keys() for the second club
     * @return FinalAnswer
     */
    public static function twoClubs(string $a, array $aKeys, string $b, array $bKeys): array
    {
        return self::answer("Played for {$a} and {$b}", [], [$aKeys, $bKeys]);
    }

    /** @return FinalAnswer */
    public static function founded(int $y): array
    {
        return self::answer("Founded in {$y}", ["{$y}", "founded in {$y}"], [[" {$y} "]]);
    }

    /** @return FinalAnswer */
    public static function shirt(int $n, string $team): array
    {
        return self::answer("Wore number {$n} for {$team}", ["{$n}", "number {$n}"], [[" {$n} "]]);
    }

    /**
     * @param  list<string>  $accept
     * @param  list<non-empty-list<string>>  $groups
     * @return FinalAnswer
     */
    private static function answer(string $text, array $accept, array $groups): array
    {
        return ['text' => $text, 'accept' => $accept, 'keyword_groups' => $groups];
    }

    /**
     * @param  list<string>  $norms
     * @return non-empty-list<string>
     */
    private static function group(array $norms, string $of): array
    {
        $keys = array_values(array_unique(array_map(
            fn (string $norm) => " {$norm} ",
            array_filter($norms, fn (string $norm) => $norm !== ''),
        )));
        if ($keys === []) {
            throw new InvalidArgumentException("\"{$of}\" has nothing to key.");
        }
        sort($keys, SORT_STRING);

        return $keys;
    }

    /** @return non-empty-list<string> */
    private static function competitionKeys(string $qid): array
    {
        return self::COMPETITION_KEYS[$qid] ?? throw new InvalidArgumentException("No final keys for the competition {$qid}.");
    }
}
