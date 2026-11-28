<?php

use App\Enums\DuelStatus;
use App\Enums\RoundSetKind;
use App\Models\Duel;
use App\Models\Play;
use App\Models\RoundSet;
use App\Models\User;
use Illuminate\Database\QueryException;

it('allows one play per user and round set', function () {
    $user = User::factory()->create();
    $set = RoundSet::query()->create(['kind' => RoundSetKind::Solo]);
    Play::query()->create(['user_id' => $user->id, 'round_set_id' => $set->id, 'started_at' => now()]);

    expect(fn () => Play::query()->create(['user_id' => $user->id, 'round_set_id' => $set->id, 'started_at' => now()]))
        ->toThrow(QueryException::class, 'Duplicate entry');
});

it('allows one daily round set per date', function () {
    RoundSet::query()->create(['kind' => RoundSetKind::Daily, 'daily_date' => '2026-11-28']);

    expect(fn () => RoundSet::query()->create(['kind' => RoundSetKind::Daily, 'daily_date' => '2026-11-28']))
        ->toThrow(QueryException::class, 'Duplicate entry');
});

it('allows one duel per round set', function () {
    [$a, $b] = User::factory()->count(2)->create();
    $set = RoundSet::query()->create(['kind' => RoundSetKind::Duel]);
    Duel::query()->create(['round_set_id' => $set->id, 'challenger_id' => $a->id, 'opponent_id' => $b->id, 'status' => DuelStatus::Pending]);

    expect(fn () => Duel::query()->create(['round_set_id' => $set->id, 'challenger_id' => $b->id, 'status' => DuelStatus::Pending]))
        ->toThrow(QueryException::class, 'Duplicate entry');
});
