<?php

namespace App\Http\Requests\Account;

use App\Accounts\GoogleConfirmation;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

/** The rules for a player's name, email and password: registration and the account page use the same ones. */
final class AccountRules
{
    /**
     * @return list<string>
     */
    public static function name(): array
    {
        return ['required', 'string', 'max:20'];
    }

    /**
     * @return list<string|ValidationRule>
     */
    public static function email(?User $ignore = null): array
    {
        return ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($ignore?->id)];
    }

    /**
     * @return list<string|Password>
     */
    public static function password(): array
    {
        return ['required', 'string', 'confirmed', Password::min(8)];
    }

    /**
     * @return list<string>
     */
    public static function currentPassword(): array
    {
        return ['required', 'string', 'current_password:web'];
    }

    /**
     * The current password rule for this player: a player without a password (Google only) has none to give and
     * confirms with Google instead (googleConfirmation()).
     *
     * @return list<string>
     */
    public static function currentPasswordFor(User $user): array
    {
        return $user->password !== null ? self::currentPassword() : [];
    }

    /**
     * The after() hook of the requests that ask for the current password: a player without a password needs a fresh
     * Google confirmation in its place. A player with a password always gives the password.
     *
     * @return Closure(Validator): void
     */
    public static function googleConfirmation(User $user, ?Session $session): Closure
    {
        return function (Validator $validator) use ($user, $session): void {
            if ($user->password !== null) {
                return;
            }
            if ($session === null || ! GoogleConfirmation::isFresh($session, $user)) {
                $validator->errors()->add('current_password', 'Confirm with Google first.');
            }
        };
    }
}
