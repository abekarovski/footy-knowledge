<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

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
}
