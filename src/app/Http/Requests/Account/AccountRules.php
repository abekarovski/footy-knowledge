<?php

namespace App\Http\Requests\Account;

use App\Accounts\GoogleConfirmation;
use App\Console\Commands\E2ePrune;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;
use Normalizer;

/** The rules for a player's name, email and password: registration and the account page use the same ones. */
final class AccountRules
{
    /** The most characters a player's name may have, counted in code points (Laravel's max uses mb_strlen). */
    public const int NAME_MAX = 30;

    /**
     * At most NAME_MAX characters. A deleted account reads User::DELETED_NAME, so no live account may take that
     * name, in any letter case, spacing, invisible format characters or compatibility form (see comparableName()).
     * Anything else, punctuation included, makes another name.
     *
     * @return list<string|Closure>
     */
    public static function name(): array
    {
        return ['required', 'string', 'max:'.self::NAME_MAX, function (string $attribute, mixed $value, Closure $fail): void {
            $reserved = self::comparableName(User::DELETED_NAME);
            if (is_string($value) && in_array($reserved, [self::comparableName($value), self::comparableName($value, ' ')], true)) {
                $fail('That name is reserved for deleted accounts.');
            }
        }];
    }

    /**
     * A deleted browser-test account keeps the address deleted-<id>@e2e.test (App\Accounts\AccountDeleter), so no
     * live account may take an address of that form, in any letter case (users.email compares case-insensitively).
     *
     * @return list<string|ValidationRule|Closure>
     */
    public static function email(?User $ignore = null): array
    {
        return ['required', 'string', 'email', 'max:255', function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && preg_match('/^deleted-\d+@'.preg_quote(E2ePrune::DOMAIN, '/').'$/iD', $value) === 1) {
                $fail('That address is reserved for deleted accounts.');
            }
        }, Rule::unique('users', 'email')->ignore($ignore?->id)];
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

    /**
     * The name as compared with User::DELETED_NAME: NFKC-normalised (fullwidth letters and spaces become their plain
     * forms), every format character (\p{Cf}, the zero-width space among them) replaced by $formatCharacter (removed
     * by default; name() also compares the reading with a space, so "Deleted<ZWSP>player" counts too), every run of
     * whitespace and separators (\p{Z}, the no-break and ideographic spaces among them) made one space, trimmed and
     * lower-cased. Only letter case, spacing, invisible format characters and compatibility forms (fullwidth) are
     * folded; look-alike letters from other scripts, such as Cyrillic, are not.
     */
    private static function comparableName(string $name, string $formatCharacter = ''): string
    {
        $normalized = Normalizer::normalize($name, Normalizer::FORM_KC);
        $name = is_string($normalized) ? $normalized : $name;
        $name = (string) preg_replace('/\p{Cf}+/u', $formatCharacter, $name);

        return mb_strtolower(mb_trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $name)));
    }
}
