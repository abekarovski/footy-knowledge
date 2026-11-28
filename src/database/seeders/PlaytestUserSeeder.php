<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * A local account for manual playtests (not called by DatabaseSeeder):
 * docker compose run --rm artisan db:seed --class=PlaytestUserSeeder --force
 */
class PlaytestUserSeeder extends Seeder
{
    public const string EMAIL = 'playtest@footy-knowledge.test';

    public const string PASSWORD = 'playtest-local-only';

    public function run(): void
    {
        User::query()->updateOrCreate(['email' => self::EMAIL], ['name' => 'Playtest', 'password' => self::PASSWORD]);
    }
}
