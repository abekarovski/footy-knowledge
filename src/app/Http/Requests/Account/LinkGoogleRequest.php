<?php

namespace App\Http\Requests\Account;

use App\Accounts\GoogleSignIn;
use App\Enums\IdentityProvider;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Asks to add Google to the account: the current password proves the player, so a session alone cannot add a Google
 * sign-in. An account has at most one Google identity. 404 without the Google keys.
 */
class LinkGoogleRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Before validation, so a request without the keys never learns whether the password was right.
        abort_unless(GoogleSignIn::enabled(), 404);

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['current_password' => AccountRules::currentPasswordFor($this->player())];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        $user = $this->player();

        return [function (Validator $validator) use ($user): void {
            if ($user->identities()->where('provider', IdentityProvider::Google)->exists()) {
                $validator->errors()->add('google', 'This account is already linked to Google.');
            } elseif ($user->password === null) {
                // Not reached in practice: an account without a password signed up with Google and has it linked.
                $validator->errors()->add('current_password', 'Set a password first.');
            }
        }];
    }

    private function player(): User
    {
        /** @var User */
        return $this->user();
    }
}
