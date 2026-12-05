<?php

namespace App\Accounts;

use App\Enums\GoogleSignInRefusal;
use App\Enums\IdentityProvider;
use App\Models\User;
use App\Models\UserIdentity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Google sign-in and sign-up. Accounts are matched by the Google sub (it stays when the Google email changes), never
 * by email: an unknown sub with the email of an existing account is refused, because the app does not verify emails
 * and anyone could have registered that address. Google is added to an existing account only by the signed-in player
 * from /account (link()). An unknown sub with a new verified email gets a new account without a password; for a guest
 * the guest row becomes that account (GuestClaim). An account has at most one Google identity. No Google token is
 * stored.
 */
final class GoogleSignIn
{
    /** The unique index on user_identities (user_id, provider): an account has at most one Google identity. */
    public const ONE_PER_PROVIDER_INDEX = 'user_identities_user_id_provider_unique';

    /** The one switch: without both keys the button, the /auth/google routes and the Google confirmation are off. */
    public static function enabled(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    /**
     * The account the Google profile signs in to, or why it signs in to none. $guest is the guest signed in on the
     * browser: only a sign-up uses it, a known sub and every refusal leave it alone.
     */
    public static function resolve(string $sub, string $email, bool $emailVerified, ?string $name, ?User $guest = null): User|GoogleSignInRefusal
    {
        try {
            return self::find($sub, $email, $emailVerified, $name, $guest);
        } catch (UniqueConstraintViolationException) {
            // Two callbacks raced on the same sub or email; the other one has made the rows by now.
            try {
                return self::find($sub, $email, $emailVerified, $name, $guest);
            } catch (UniqueConstraintViolationException) {
                return GoogleSignInRefusal::Failed;
            }
        }
    }

    /**
     * Adds the Google account to the signed-in player's account: taken when the sub belongs to another account,
     * already_linked when the account already has a Google identity (or the sub is this account's own). The value is
     * the /account?google= code.
     *
     * @return 'linked'|'taken'|'already_linked'
     */
    public static function link(User $user, string $sub): string
    {
        try {
            return DB::transaction(function () use ($user, $sub): string {
                // Locks the account so two link callbacks cannot both add an identity to it.
                User::query()->whereKey($user->id)->lockForUpdate()->first();

                $owner = self::googleIdentity($sub)?->user_id;
                if ($owner !== null && $owner !== $user->id) {
                    return 'taken';
                }
                if ($user->identities()->where('provider', IdentityProvider::Google)->exists()) {
                    return 'already_linked';
                }

                $user->identities()->create(['provider' => IdentityProvider::Google, 'provider_user_id' => $sub]);

                return 'linked';
            });
        } catch (UniqueConstraintViolationException $e) {
            // A row written past the lock: on (user_id, provider) the account got a Google identity meanwhile, on
            // (provider, provider_user_id) another account took the sub.
            return $e->index === self::ONE_PER_PROVIDER_INDEX ? 'already_linked' : 'taken';
        }
    }

    private static function find(string $sub, string $email, bool $emailVerified, ?string $name, ?User $guest): User|GoogleSignInRefusal
    {
        return DB::transaction(function () use ($sub, $email, $emailVerified, $name, $guest): User|GoogleSignInRefusal {
            $identity = self::googleIdentity($sub);
            if ($identity !== null) {
                return $identity->user()->firstOrFail();
            }

            if (! $emailVerified) {
                return GoogleSignInRefusal::Unverified;
            }

            // The column's collation makes this ignore case, as the users.email unique index does.
            if (User::query()->where('email', $email)->exists()) {
                return GoogleSignInRefusal::EmailTaken;
            }

            $attributes = ['name' => GoogleName::from($name, $email), 'email' => $email, 'password' => null];
            $user = $guest !== null ? GuestClaim::claim($guest, $attributes, true) : null;
            if ($user === null) {
                $user = new User($attributes);
                $user->email_verified_at = now();
                $user->save();
            }
            $user->identities()->create(['provider' => IdentityProvider::Google, 'provider_user_id' => $sub]);

            return $user;
        });
    }

    private static function googleIdentity(string $sub): ?UserIdentity
    {
        return UserIdentity::query()
            ->where('provider', IdentityProvider::Google)
            ->where('provider_user_id', $sub)
            ->first();
    }
}
