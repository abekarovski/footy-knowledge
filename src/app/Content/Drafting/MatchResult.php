<?php

namespace App\Content\Drafting;

/** One match as a dataset records it. Scores are goals at the end of play, extra time included, shoot-outs not. */
final readonly class MatchResult
{
    public function __construct(
        public string $date,
        public string $team1,
        public string $team2,
        public int $score1,
        public int $score2,
        public string $stage = '',
        public bool $extraTime = false,
    ) {}

    /** The key two datasets share for the same match: the date and both teams, in any order. */
    public function key(): string
    {
        $teams = [TeamNames::key($this->team1), TeamNames::key($this->team2)];
        sort($teams);

        return $this->date.'|'.implode('|', $teams);
    }

    public function title(): string
    {
        return "{$this->team1} v {$this->team2}";
    }

    public function score(): string
    {
        return "{$this->score1}-{$this->score2}";
    }

    /** The other's score, read in this match's team order ("4-1"). */
    public function scoreOf(self $other): string
    {
        return TeamNames::same($this->team1, $other->team1)
            ? "{$other->score1}-{$other->score2}"
            : "{$other->score2}-{$other->score1}";
    }

    /** The winner's name, or null for a draw. */
    public function winner(): ?string
    {
        return match ($this->score1 <=> $this->score2) {
            1 => $this->team1,
            -1 => $this->team2,
            default => null,
        };
    }
}
