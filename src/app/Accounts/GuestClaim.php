<?php

namespace App\Accounts;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * Sign-up from a guest session: the guest row itself becomes the account. Its id stays, so everything the guest owns
 * (plays, finished and in progress, and word suggestions) is the account's without a move; the plays stay unranked.
 * Logging in to an existing account claims nothing.
 */
final class GuestClaim
{
    /**
     * Turns the guest row into an account, under a row lock: runs inside the caller's transaction. Null, with nothing
     * written, when the row is no longer a guest (another request claimed or deleted it): the caller then creates a
     * new user. The remember token is replaced, so the guest's remember cookie signs nobody in.
     *
     * @param  array<string, mixed>  $attributes  name, email and password (null for a Google account)
     */
    public static function claim(User $guest, array $attributes, bool $emailVerified = false): ?User
    {
        $row = User::query()->whereKey($guest->id)->where('guest', true)->lockForUpdate()->first();
        if ($row === null) {
            return null;
        }

        $row->forceFill([
            'name' => $attributes['name'],
            'email' => $attributes['email'],
            'password' => $attributes['password'],
            'guest' => false,
            'last_seen_at' => null,
            'remember_token' => Str::random(60),
            'email_verified_at' => $emailVerified ? now() : null,
            // The account is as old as the sign-up, not as the first visit.
            'created_at' => now(),
        ])->save();

        return $row;
    }
}
