<?php

namespace App\Models;

use App\Enums\IdentityProvider;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A sign-in account at a provider linked to a user, matched by the provider's user id (Google: sub), never by email.
 * No provider tokens are stored.
 *
 * @property int $id
 * @property int $user_id
 * @property IdentityProvider $provider
 * @property string $provider_user_id
 */
#[Fillable(['user_id', 'provider', 'provider_user_id'])]
class UserIdentity extends Model
{
    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'provider' => IdentityProvider::class,
        ];
    }
}
