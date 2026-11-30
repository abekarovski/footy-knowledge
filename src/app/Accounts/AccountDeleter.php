<?php

namespace App\Accounts;

use App\Console\Commands\E2ePrune;
use App\Models\ContentReport;
use App\Models\Duel;
use App\Models\DuelInvite;
use App\Models\FriendRequest;
use App\Models\Friendship;
use App\Models\Guess;
use App\Models\LeaderboardEntry;
use App\Models\Notification;
use App\Models\Play;
use App\Models\PlayRound;
use App\Models\Puzzle;
use App\Models\RoundSet;
use App\Models\User;
use App\Models\UserIdentity;
use App\Models\WordSuggestion;
use App\Versus\VersusService;
use Illuminate\Support\Facades\DB;

/**
 * Deletes user accounts with everything that points at them (no user foreign key cascades). Two paths:
 *
 * - delete(): DELETE /api/account. A soft delete: the users row stays, anonymised (User::DELETED_NAME, an email
 *   that is no address, no password, no remember token, no verification date) with deleted_at set. Every duel the
 *   player took part in stays for the other player: the duels row, its round set, both duel plays with their totals
 *   and both players' play_rounds.score. A running battle ends first as a forfeit by the player and the pending
 *   invites close (VersusService::leave()). Only the deleted player's own answers on those plays go (guesses,
 *   play_rounds.state).
 * - purge(): e2e:prune. A hard delete of the browser-test accounts, their duels included.
 *
 * Both remove the rest the player owns: solo and single plays (play_rounds and guesses cascade), the round sets
 * left without plays and without a duel, word suggestions, reports, leaderboard entries, notifications, sessions
 * and linked Google identities (user_identities). Rows of other players that only point at the account are kept and
 * the pointer is nulled (word_suggestions.reviewed_by, puzzles.created_by). Every friendship of the account and
 * every friend request it sent or received go too, so the other players' friend and request lists lose it.
 *
 * Both transactions first lock the deleted users rows in id order, the lock every friends write takes first
 * (App\Friends\FriendGraph): a send or accept that touches the account waits until it is gone (trashed rows are out
 * of the default scope) and then finds no player, instead of inserting a row that points at it.
 */
class AccountDeleter
{
    public function __construct(private readonly VersusService $versus) {}

    public function delete(User $user): void
    {
        // Up to 3 runs: a deadlock or a lock wait timeout rolls the transaction back and runs it again.
        DB::transaction(function () use ($user): void {
            // A second request for the same account finds no live row and does nothing.
            $live = User::query()->lockForUpdate()->find($user->id);
            if ($live === null) {
                return;
            }

            // Pending invites close and a running battle ends as a forfeit by the player. Before the anonymisation below,
            // in this transaction, so what the other player is told after the commit reads Deleted player.
            $this->versus->leave($live);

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
        }, 3);
    }

    /**
     * @param  list<int>  $userIds
     */
    public function purge(array $userIds): void
    {
        if ($userIds === []) {
            return;
        }

        // Up to 3 runs: a deadlock or a lock wait timeout rolls the transaction back and runs it again.
        DB::transaction(function () use ($userIds): void {
            User::withTrashed()->whereIn('id', $userIds)->orderBy('id')->lockForUpdate()->pluck('id');

            // Invites first: they point at duels (duel_id, rematch_of_duel_id) and at the users.
            DuelInvite::query()->whereIn('challenger_id', $userIds)->orWhereIn('opponent_id', $userIds)->delete();
            Duel::query()
                ->whereIn('challenger_id', $userIds)
                ->orWhereIn('opponent_id', $userIds)
                ->orWhereIn('winner_id', $userIds)
                ->orWhereIn('forfeited_by', $userIds)
                ->delete();
            $this->removeOwned($userIds, keepPlays: []);

            // forceDelete(): delete() on a soft deleting model only sets deleted_at.
            User::withTrashed()->whereIn('id', $userIds)->forceDelete();
        }, 3);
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
        // Polymorphic, so no foreign key cascades.
        Notification::query()
            ->where('notifiable_type', (new User)->getMorphClass())
            ->whereIn('notifiable_id', $userIds)
            ->delete();
        // play_rounds and their guesses go with the play.
        Play::query()->whereIn('user_id', $userIds)->whereNotIn('id', $keepPlays)->delete();
        // A round set another player still plays on (or a duel still uses) stays.
        RoundSet::query()->whereIn('id', $sets)->whereDoesntHave('plays')->whereDoesntHave('duel')->delete();
        // Only the pointer: content and solution stay, so this is no content edit (and skips the Puzzle hooks).
        Puzzle::query()->whereIn('created_by', $userIds)->update(['created_by' => null]);

        FriendRequest::query()->whereIn('sender_id', $userIds)->orWhereIn('receiver_id', $userIds)->delete();
        Friendship::query()->whereIn('user_one_id', $userIds)->orWhereIn('user_two_id', $userIds)->delete();

        DB::table('sessions')->whereIn('user_id', $userIds)->delete();
        // A deleted account can no longer be reached through Google: the next sign-in with it starts a new account.
        UserIdentity::query()->whereIn('user_id', $userIds)->delete();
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
