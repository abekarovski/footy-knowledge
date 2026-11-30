<?php

namespace App\Accounts;

use App\Console\Commands\E2ePrune;
use App\Models\ContentReport;
use App\Models\Duel;
use App\Models\Guess;
use App\Models\LeaderboardEntry;
use App\Models\Play;
use App\Models\PlayRound;
use App\Models\Puzzle;
use App\Models\RoundSet;
use App\Models\User;
use App\Models\WordSuggestion;
use Illuminate\Support\Facades\DB;

/**
 * Deletes user accounts with everything that points at them (no user foreign key cascades). Two paths:
 *
 * - delete(): DELETE /api/account. A soft delete: the users row stays, anonymised (User::DELETED_NAME, an email
 *   that is no address, no password, no remember token, no verification date) with deleted_at set. Every duel the
 *   player took part in stays for the other player: the duels row, its round set, both duel plays with their totals
 *   and both players' play_rounds.score. Only the deleted player's own answers on those plays go (guesses,
 *   play_rounds.state).
 * - purge(): e2e:prune. A hard delete of the browser-test accounts, their duels included.
 *
 * Both remove the rest the player owns: solo and single plays (play_rounds and guesses cascade), the round sets
 * left without plays and without a duel, word suggestions, reports, leaderboard entries and sessions. Rows of
 * other players that only point at the account are kept and the pointer is nulled (word_suggestions.reviewed_by,
 * puzzles.created_by).
 */
class AccountDeleter
{
    public function delete(User $user): void
    {
        DB::transaction(function () use ($user): void {
            // A second request for the same account finds no live row and does nothing.
            $live = User::query()->lockForUpdate()->find($user->id);
            if ($live === null) {
                return;
            }

            /** @var list<int> $duelPlays */
            $duelPlays = Play::query()->where('user_id', $user->id)->whereHas('roundSet.duel')->pluck('id')->all();

            $this->removeOwned([$user->id], keepPlays: $duelPlays);

            // The duel plays keep their scores; the player's answers on them go.
            $rounds = PlayRound::query()->select('id')->whereIn('play_id', $duelPlays);
            Guess::query()->whereIn('play_round_id', $rounds)->delete();
            PlayRound::query()->whereIn('play_id', $duelPlays)->update(['state' => null]);

            // The query builder, not the model: the hashed cast would store a hash of ''. No hash matches ''.
            User::query()->whereKey($live->id)->update([
                'name' => User::DELETED_NAME,
                'email' => $this->deletedEmail($live),
                'password' => '',
                'remember_token' => null,
                'email_verified_at' => null,
                'deleted_at' => now(),
            ]);
        });
    }

    /**
     * @param  list<int>  $userIds
     */
    public function purge(array $userIds): void
    {
        if ($userIds === []) {
            return;
        }

        DB::transaction(function () use ($userIds): void {
            Duel::query()
                ->whereIn('challenger_id', $userIds)
                ->orWhereIn('opponent_id', $userIds)
                ->orWhereIn('winner_id', $userIds)
                ->delete();
            $this->removeOwned($userIds, keepPlays: []);

            // forceDelete(): delete() on a soft deleting model only sets deleted_at.
            User::withTrashed()->whereIn('id', $userIds)->forceDelete();
        });
    }

    /**
     * @param  list<int>  $userIds
     * @param  list<int>  $keepPlays  plays of these users that stay (the duel plays of a soft delete)
     */
    private function removeOwned(array $userIds, array $keepPlays): void
    {
        $sets = Play::query()->whereIn('user_id', $userIds)->pluck('round_set_id')->all();

        WordSuggestion::query()->whereIn('user_id', $userIds)->delete();
        WordSuggestion::query()->whereIn('reviewed_by', $userIds)->update(['reviewed_by' => null]);
        ContentReport::query()->whereIn('user_id', $userIds)->delete();
        LeaderboardEntry::query()->whereIn('user_id', $userIds)->delete();
        // play_rounds and their guesses go with the play.
        Play::query()->whereIn('user_id', $userIds)->whereNotIn('id', $keepPlays)->delete();
        // A round set another player still plays on (or a duel still uses) stays.
        RoundSet::query()->whereIn('id', $sets)->whereDoesntHave('plays')->whereDoesntHave('duel')->delete();
        // Only the pointer: content and solution stay, so this is no content edit (and skips the Puzzle hooks).
        Puzzle::query()->whereIn('created_by', $userIds)->update(['created_by' => null]);

        DB::table('sessions')->whereIn('user_id', $userIds)->delete();
    }

    /**
     * Unique per account (it holds the id) and no part of the old address. Without an @ it fails the email rule, so
     * nobody can register it or switch to it. A browser-test account (the domain in any letter case, as e2e:prune's
     * LIKE matches it) keeps the test domain so e2e:prune finds it; AccountRules::email() refuses that address.
     */
    private function deletedEmail(User $user): string
    {
        $email = "deleted-{$user->id}";

        return str_ends_with(mb_strtolower($user->email), '@'.E2ePrune::DOMAIN) ? "{$email}@".E2ePrune::DOMAIN : $email;
    }
}
