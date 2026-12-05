<?php

namespace App\Console\Commands;

use App\Accounts\AccountDeleter;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Hard deletes the guests whose last request (users.last_seen_at, App\Http\Middleware\TouchGuestActivity) is more than
 * 30 days old, with everything App\Accounts\AccountDeleter::purge() removes. A guest that signed up is an account and
 * stays. Scheduled daily (routes/console.php).
 */
#[Signature('guests:prune')]
#[Description('Delete guest players not seen for 30 days and everything they played')]
class GuestsPrune extends Command
{
    public const int DAYS = 30;

    /** Guests per purge, so one transaction never holds the locks of all of them. */
    private const int CHUNK = 500;

    public function handle(AccountDeleter $deleter): int
    {
        /** @var list<int> $guests */
        $guests = User::query()->where('guest', true)->where('last_seen_at', '<', now()->subDays(self::DAYS))
            ->pluck('id')->all();
        foreach (array_chunk($guests, self::CHUNK) as $chunk) {
            $deleter->purge($chunk);
        }

        $count = count($guests);
        $this->info("Deleted {$count} guest ".Str::plural('player', $count).'.');

        return self::SUCCESS;
    }
}
