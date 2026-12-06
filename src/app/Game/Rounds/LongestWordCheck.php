<?php

namespace App\Game\Rounds;

use App\Enums\Game;
use App\Enums\RoundSetKind;
use App\Game\RoundActionException;
use App\Game\Support\Dictionary;
use App\Models\Duel;
use App\Models\Play;
use App\Models\PlayRound;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The Check button of Longest Word: whether a typed word is on the board and in the list. Reads only: no
 * transaction, no row lock, no tick, no battle event, no guess and no word suggestion. The answer names no word but
 * the one asked about.
 */
final class LongestWordCheck
{
    public function __construct(private readonly Dictionary $dictionary) {}

    /**
     * @return array{ok: bool, reason: 'board'|'list'|null}
     *
     * @throws RoundActionException when no word can be locked any more
     */
    public function check(Play $play, string $word): array
    {
        if ($play->loadMissing('roundSet')->roundSet->kind === RoundSetKind::Duel) {
            $duel = Duel::query()->where('round_set_id', $play->round_set_id)->first();
            if ($duel === null || ! $duel->isActive()) {
                throw RoundActionException::conflict('This battle is over.');
            }
        }
        if ($play->isFinished()) {
            throw RoundActionException::conflict('This game is finished. Start a new one.');
        }

        $round = $play->playRounds()->with('round')->get()
            ->first(fn (PlayRound $r) => $r->round->game === Game::LongestWord)
            ?? throw (new ModelNotFoundException)->setModel(PlayRound::class);

        $state = $round->state;
        $grace = config('game.longest_word.grace_seconds') * 1000;
        if ($state['phase'] !== 'play' || now()->getTimestampMs() > $state['play_ends_at'] + $grace) {
            throw RoundActionException::conflict('The round is over.');
        }

        $word = mb_strtoupper($word);
        if (! $this->dictionary->canMake($word, $round->round->payload['letters'])) {
            return ['ok' => false, 'reason' => 'board'];
        }
        if (! $this->dictionary->has($word)) {
            return ['ok' => false, 'reason' => 'list'];
        }

        return ['ok' => true, 'reason' => null];
    }
}
