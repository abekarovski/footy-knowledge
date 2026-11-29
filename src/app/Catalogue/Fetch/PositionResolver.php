<?php

namespace App\Catalogue\Fetch;

use App\Content\Drafting\WikidataItems;
use App\Enums\Position;
use Closure;

/**
 * Maps P413 (position played on team) values to the four position groups by walking P279 (subclass of) up to
 * MAX_DEPTH levels, breadth first. A value maps when exactly one group is reached at the smallest depth it reaches
 * one; else it stays null and the fetch reports it. Checked on Wikidata on 2026-11-29: every common value (centre-back,
 * full-back, wing half, winger, attacking, defensive and central midfielder, centre-forward, right-back, right
 * winger...) reaches its group within two levels; a fixed table would have to be extended for every new value.
 * Values with no usable P279 chain are on the small reviewed OVERRIDES table, which wins over the walk.
 */
final class PositionResolver
{
    public const string SUBCLASS_OF = 'P279';

    public const int MAX_DEPTH = 3;

    /** The group classes: association football positions on Wikidata. */
    public const array GROUPS = [
        'Q201330' => Position::Goalkeeper,
        'Q336286' => Position::Defender,
        'Q193592' => Position::Midfielder,
        'Q280658' => Position::Forward,
    ];

    /**
     * Reviewed P413 values whose P279 chain reaches no group, mapped by hand: the general positions footballers'
     * items use for one of the four. Only unambiguous ones, each checked on Wikidata (English label and
     * description) on 2026-11-29; grown from the "map to no group" table of catalogue:fetch. Left out on purpose:
     * Q1369558 "winger" (a "sports position": a wide midfielder or a forward), Q21707087 "inverted winger" (the
     * same), Q1109563 "centerhalf" (no English description; its labels say centre-back in Asturian and midfielder
     * in Catalan, the German item is the historic centre half of the 2-3-5), Q65658786 "left-back" and Q179789
     * "goalkeeper" (handball positions), Q2827965 "winger" and Q543457 "forward" (ice hockey positions).
     *
     * @var array<string, Position>
     */
    public const array OVERRIDES = [
        'Q172964' => Position::Goalkeeper, // goalkeeper: "sports position played in defense of one's own goal"
        'Q3446915' => Position::Forward, // attacker: "type of sports player usually involved in aggressive play"
        'Q3522468' => Position::Defender, // libero: "position in association football and volleyball", the sweeper
    ];

    /** @var array<string, list<string>> P279 parents of each class fetched so far */
    private array $parents = [];

    /**
     * @param  Closure(list<string>): array<string, array<string, mixed>>  $fetch  the entities of the given QIDs
     */
    public function __construct(private readonly Closure $fetch) {}

    /**
     * The group of each position QID, null when none or several are reached first. One fetch per level for all
     * positions together.
     *
     * @param  list<string>  $positions
     * @return array<string, Position|null>
     */
    public function resolve(array $positions): array
    {
        $groups = [];
        /** @var array<string, array<string, true>> $frontier the classes reached at the current depth, by position */
        $frontier = [];
        /** @var array<string, array<string, true>> $seen */
        $seen = [];
        foreach (array_values(array_unique($positions)) as $position) {
            if (isset(self::OVERRIDES[$position])) {
                $groups[$position] = self::OVERRIDES[$position];

                continue;
            }
            $groups[$position] = null;
            $frontier[$position] = [$position => true];
            $seen[$position] = [$position => true];
        }

        for ($depth = 0; $frontier !== []; $depth++) {
            foreach ($frontier as $position => $classes) {
                $reached = array_values(array_unique(array_map(
                    fn (string $class) => self::GROUPS[$class]->value,
                    array_keys(array_intersect_key($classes, self::GROUPS)),
                )));
                if ($reached !== []) {
                    $groups[$position] = count($reached) === 1 ? Position::from($reached[0]) : null;
                    unset($frontier[$position]);
                }
            }
            if ($depth === self::MAX_DEPTH || $frontier === []) {
                break;
            }

            $this->load(array_keys(array_merge(...array_values($frontier))));
            foreach ($frontier as $position => $classes) {
                $next = [];
                foreach (array_keys($classes) as $class) {
                    foreach ($this->parents[$class] ?? [] as $parent) {
                        if (! isset($seen[$position][$parent])) {
                            $seen[$position][$parent] = true;
                            $next[$parent] = true;
                        }
                    }
                }
                if ($next === []) {
                    unset($frontier[$position]);
                } else {
                    $frontier[$position] = $next;
                }
            }
        }

        return $groups;
    }

    /** @param  list<string>  $classes */
    private function load(array $classes): void
    {
        $missing = array_values(array_filter($classes, fn (string $class) => ! array_key_exists($class, $this->parents)));
        if ($missing === []) {
            return;
        }
        $entities = ($this->fetch)($missing);
        foreach ($missing as $class) {
            $parents = [];
            foreach (WikidataItems::statements($entities[$class] ?? [], self::SUBCLASS_OF) as $statement) {
                if (($parent = WikidataItems::item($statement)) !== null) {
                    $parents[] = $parent;
                }
            }
            $this->parents[$class] = array_values(array_unique($parents));
        }
    }
}
