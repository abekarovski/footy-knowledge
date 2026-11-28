<?php

namespace App\Console\Commands;

use App\Models\Duel;
use App\Models\LeaderboardEntry;
use App\Models\Play;
use App\Models\RoundSet;
use App\Models\User;
use App\Models\WordSuggestion;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Deletes the accounts the browser tests create (email ending in @e2e.test, see e2e/support.ts) with their plays,
 * round sets, word suggestions, leaderboard entries and sessions. e2e.sh runs it after every browser test run.
 */
#[Signature('e2e:prune')]
#[Description('Delete the browser-test accounts (@e2e.test) and everything they played')]
class E2ePrune extends Command
{
    public const string DOMAIN = 'e2e.test';

    public function handle(): int
    {
        $count = DB::transaction(function () {
            $users = User::query()->where('email', 'like', '%@'.self::DOMAIN)->pluck('id')->all();
            if ($users === []) {
                return 0;
            }

            $sets = Play::query()->whereIn('user_id', $users)->pluck('round_set_id')->all();
            WordSuggestion::query()->whereIn('user_id', $users)->delete();
            LeaderboardEntry::query()->whereIn('user_id', $users)->delete();
            Duel::query()->whereIn('challenger_id', $users)->orWhereIn('opponent_id', $users)->delete();
            Play::query()->whereIn('user_id', $users)->delete();
            // A round set another player still plays on stays.
            RoundSet::query()->whereIn('id', $sets)->whereDoesntHave('plays')->delete();
            DB::table('sessions')->whereIn('user_id', $users)->delete();
            User::query()->whereIn('id', $users)->delete();

            return count($users);
        });

        $this->info("Deleted {$count} e2e ".Str::plural('account', $count).'.');

        return self::SUCCESS;
    }
}
