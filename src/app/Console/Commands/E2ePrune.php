<?php

namespace App\Console\Commands;

use App\Accounts\AccountDeleter;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Hard deletes the accounts the browser tests create (email ending in @e2e.test, see e2e/support.ts) with everything
 * App\Accounts\AccountDeleter::purge() removes, their duels included. That covers the accounts a test deleted
 * through the Account page: their soft deleted rows keep the domain (deleted-<id>@e2e.test). e2e.sh runs it after
 * every browser test run.
 */
#[Signature('e2e:prune')]
#[Description('Delete the browser-test accounts (@e2e.test) and everything they played')]
class E2ePrune extends Command
{
    public const string DOMAIN = 'e2e.test';

    public function handle(AccountDeleter $deleter): int
    {
        /** @var list<int> $users */
        $users = User::withTrashed()->where('email', 'like', '%@'.self::DOMAIN)->pluck('id')->all();
        $deleter->purge($users);

        $count = count($users);
        $this->info("Deleted {$count} e2e ".Str::plural('account', $count).'.');

        return self::SUCCESS;
    }
}
