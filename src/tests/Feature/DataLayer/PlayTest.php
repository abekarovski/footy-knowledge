<?php

use App\Enums\DuelInviteStatus;
use App\Enums\DuelStatus;
use App\Enums\RoundSetKind;
use App\Models\Duel;
use App\Models\DuelInvite;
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
    Duel::query()->create(['round_set_id' => $set->id, 'challenger_id' => $a->id, 'opponent_id' => $b->id, 'status' => DuelStatus::Active]);

    expect(fn () => Duel::query()->create(['round_set_id' => $set->id, 'challenger_id' => $b->id, 'status' => DuelStatus::Active]))
        ->toThrow(QueryException::class, 'Duplicate entry');
});

it('keeps the versus columns of a duel empty until the duel runs', function () {
    [$a, $b] = User::factory()->count(2)->create();
    $set = RoundSet::query()->create(['kind' => RoundSetKind::Duel]);

    $duel = Duel::query()->create(['round_set_id' => $set->id, 'challenger_id' => $a->id, 'opponent_id' => $b->id, 'status' => DuelStatus::Active])->fresh();

    expect($duel->started_at)->toBeNull()
        ->and($duel->finish_deadline_at)->toBeNull()
        ->and($duel->finished_at)->toBeNull()
        ->and($duel->end_reason)->toBeNull()
        ->and($duel->forfeited_by)->toBeNull()
        ->and($duel->challenger_away_until)->toBeNull()
        ->and($duel->opponent_away_until)->toBeNull()
        ->and($duel->challenger_seen_at)->toBeNull()
        ->and($duel->opponent_seen_at)->toBeNull();
});

it('keeps one invite per duel and lets a duel go without hurting its invites', function () {
    [$a, $b] = User::factory()->count(2)->create();
    $set = RoundSet::query()->create(['kind' => RoundSetKind::Duel]);
    $duel = Duel::query()->create(['round_set_id' => $set->id, 'challenger_id' => $a->id, 'opponent_id' => $b->id, 'status' => DuelStatus::Finished]);
    $invite = DuelInvite::query()->create([
        'challenger_id' => $a->id, 'opponent_id' => $b->id, 'status' => DuelInviteStatus::Accepted,
        'expires_at' => now()->addSeconds(15), 'duel_id' => $duel->id,
    ]);

    expect(fn () => DuelInvite::query()->create([
        'challenger_id' => $a->id, 'opponent_id' => $b->id, 'status' => DuelInviteStatus::Accepted,
        'expires_at' => now()->addSeconds(15), 'duel_id' => $duel->id,
    ]))->toThrow(QueryException::class, 'Duplicate entry');

    $duel->delete();
    expect($invite->fresh()->duel_id)->toBeNull();
});
