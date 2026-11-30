<?php

namespace App\Accounts;

use App\Models\ContentReport;
use App\Models\Duel;
use App\Models\FriendRequest;
use App\Models\Friendship;
use App\Models\LeaderboardEntry;
use App\Models\Notification;
use App\Models\Play;
use App\Models\Puzzle;
use App\Models\RoundSet;
use App\Models\User;
use App\Models\WordSuggestion;
use Illuminate\Support\Facades\DB;

/**
 * Deletes user accounts with everything that points at them (no user foreign key cascades). Used by the account
 * delete (DELETE /api/account) and by e2e:prune.
 *
 * The player's games, scores, reports and word suggestions go with the account: the leaderboard is built from
 * plays, so the name has to leave with them. Rows of other players that only point at the account are kept and
 * the pointer is nulled (word_suggestions.reviewed_by, puzzles.created_by). Every friendship of the account and
 * every friend request it sent or received go too, so the other players' friend and request lists lose it.
 *
 * The transaction first locks the deleted users rows in id order, the lock every friends write takes first
 * (App\Friends\FriendGraph): a send or accept that touches the account waits until it is gone and then finds no
 * player, instead of inserting a row that points at it between the friends deletes and the users delete.
 */
class AccountDeleter
{
    /**
     * @param  list<int>  $userIds
     */
    public function delete(array $userIds): void
    {
        if ($userIds === []) {
            return;
        }

        // Up to 3 runs: a deadlock or a lock wait timeout rolls the transaction back and runs it again.
        DB::transaction(function () use ($userIds): void {
            User::query()->whereIn('id', $userIds)->orderBy('id')->lockForUpdate()->pluck('id');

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
            Duel::query()
                ->whereIn('challenger_id', $userIds)
                ->orWhereIn('opponent_id', $userIds)
                ->orWhereIn('winner_id', $userIds)
                ->delete();
            // play_rounds and their guesses go with the play.
            Play::query()->whereIn('user_id', $userIds)->delete();
            // A round set another player still plays on (or a duel still uses) stays.
            RoundSet::query()->whereIn('id', $sets)->whereDoesntHave('plays')->whereDoesntHave('duel')->delete();
            // Only the pointer: content and solution stay, so this is no content edit (and skips the Puzzle hooks).
            Puzzle::query()->whereIn('created_by', $userIds)->update(['created_by' => null]);

            FriendRequest::query()->whereIn('sender_id', $userIds)->orWhereIn('receiver_id', $userIds)->delete();
            Friendship::query()->whereIn('user_one_id', $userIds)->orWhereIn('user_two_id', $userIds)->delete();

            DB::table('sessions')->whereIn('user_id', $userIds)->delete();
            User::query()->whereIn('id', $userIds)->delete();
        }, 3);
    }
}
