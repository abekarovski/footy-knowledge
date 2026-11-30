<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Two players who are friends, stored once per pair with the lower user id first (pair()).
 *
 * @property int $id
 * @property int $user_one_id
 * @property int $user_two_id
 */
#[Fillable(['user_one_id', 'user_two_id'])]
class Friendship extends Model
{
    /**
     * The two ids in the order a friendship row stores them: lower first.
     *
     * @return array{int, int}
     */
    public static function pair(int $a, int $b): array
    {
        return $a < $b ? [$a, $b] : [$b, $a];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function userOne(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_one_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function userTwo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_two_id');
    }
}
