<?php

namespace App\Support;

/**
 * Port of the original quiz's lev(), near(), isName() and hasKeys(). Every guess is normalized with
 * TextNormalizer::norm() first; aliases and keys are used as stored, exactly like the original.
 */
class AnswerMatcher
{
    public function lev(string $a, string $b): int
    {
        $a = mb_str_split($a);
        $b = mb_str_split($b);
        $prev = range(0, count($b));
        foreach ($a as $i => $ca) {
            $cur = [$i + 1];
            foreach ($b as $j => $cb) {
                $cur[$j + 1] = min($prev[$j + 1] + 1, $cur[$j] + 1, $prev[$j] + ($ca === $cb ? 0 : 1));
            }
            $prev = $cur;
        }

        return $prev[count($b)];
    }

    /** Typos allowed: 2 for targets of 8+ characters, 1 for 5+, none below. */
    public function near(string $guess, string $target): bool
    {
        $length = mb_strlen($target);
        $allowed = $length >= 8 ? 2 : ($length >= 5 ? 1 : 0);

        return $this->lev($guess, $target) <= $allowed;
    }

    /**
     * A guess of at most 4 words that is near a whole alias, or that has one word near a one-word alias.
     *
     * @param  list<string>  $aliases
     */
    public function isName(string $guess, array $aliases): bool
    {
        $words = explode(' ', $guess);
        if (count($words) > 4) {
            return false;
        }
        foreach ($aliases as $alias) {
            if ($this->near($guess, $alias)) {
                return true;
            }
            if (! str_contains($alias, ' ')) {
                foreach ($words as $word) {
                    if ($this->near($word, $alias)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Every key group has a key inside " guess " (keys may carry spaces to match whole words).
     *
     * @param  list<list<string>>  $keys
     */
    public function hasKeys(string $guess, array $keys): bool
    {
        $s = ' '.$guess.' ';
        foreach ($keys as $group) {
            $hit = false;
            foreach ($group as $key) {
                if (str_contains($s, $key)) {
                    $hit = true;
                    break;
                }
            }
            if (! $hit) {
                return false;
            }
        }

        return true;
    }
}
