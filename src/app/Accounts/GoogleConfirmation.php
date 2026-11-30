<?php

namespace App\Accounts;

use App\Models\User;
use Illuminate\Contracts\Session\Session;

/**
 * A player without a password confirms with Google instead: a Google round trip whose sub matches one of the
 * player's linked identities is kept in the session and, for WINDOW seconds, takes the place of the current password
 * on the email change, setting a password and deleting the account. A request does not use it up. Without the Google
 * keys no confirmation counts.
 */
final class GoogleConfirmation
{
    /** Seconds a confirmation stays valid. */
    public const WINDOW = 300;

    private const KEY = 'auth.google_confirmed';

    public static function mark(Session $session, User $user): void
    {
        $session->put(self::KEY, ['user_id' => $user->id, 'at' => now()->timestamp]);
    }

    public static function isFresh(Session $session, User $user): bool
    {
        if (! GoogleSignIn::enabled()) {
            return false;
        }

        $confirmed = $session->get(self::KEY);
        if (! is_array($confirmed) || ($confirmed['user_id'] ?? null) !== $user->id || ! is_int($confirmed['at'] ?? null)) {
            return false;
        }

        return now()->timestamp - $confirmed['at'] <= self::WINDOW;
    }
}
