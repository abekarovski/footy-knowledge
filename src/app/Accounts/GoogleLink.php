<?php

namespace App\Accounts;

use App\Models\User;
use Illuminate\Contracts\Session\Session;

/**
 * A signed-in player's request to add Google to the account, made with the current password on /account. For WINDOW
 * seconds the next Google callback of that player links the Google account (its sub) instead of confirming. The first
 * callback that gets a Google profile uses it up, whatever its outcome; an error from Google (a cancel or a
 * failure), a failed state check or Google unreachable leaves it until it expires (GoogleController::link). The first
 * callback of that player after it expired forgets it and answers link_expired. Without the Google keys no request
 * counts.
 */
final class GoogleLink
{
    /** Seconds a link request stays valid. */
    public const WINDOW = 300;

    private const KEY = 'auth.google_link';

    public static function mark(Session $session, User $user): void
    {
        $session->put(self::KEY, ['user_id' => $user->id, 'at' => now()->timestamp]);
    }

    public static function isFresh(Session $session, User $user): bool
    {
        if (! GoogleSignIn::enabled()) {
            return false;
        }

        $at = self::madeAt($session, $user);

        return $at !== null && now()->timestamp - $at <= self::WINDOW;
    }

    /** Whether the session holds a request of this player that is older than WINDOW seconds. */
    public static function isExpired(Session $session, User $user): bool
    {
        $at = self::madeAt($session, $user);

        return $at !== null && now()->timestamp - $at > self::WINDOW;
    }

    public static function forget(Session $session): void
    {
        $session->forget(self::KEY);
    }

    /** When this player's request was made, or null when the session holds none of theirs. */
    private static function madeAt(Session $session, User $user): ?int
    {
        $request = $session->get(self::KEY);
        if (! is_array($request) || ($request['user_id'] ?? null) !== $user->id || ! is_int($request['at'] ?? null)) {
            return null;
        }

        return $request['at'];
    }
}
