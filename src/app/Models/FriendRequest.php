<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A pending friend request. Only pending requests are stored: accept, decline and cancel delete the row.
 *
 * @property int $id
 * @property int $sender_id
 * @property int $receiver_id
 * @property Carbon|null $created_at
 */
#[Fillable(['sender_id', 'receiver_id'])]
class FriendRequest extends Model
{
    /**
     * @return BelongsTo<User, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'receiver_id');
    }
}
