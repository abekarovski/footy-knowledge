<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Changes the password, or sets the first one of a player without a password (Google only). */
class UpdatePasswordRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'current_password' => AccountRules::currentPasswordFor($this->player()),
            'password' => AccountRules::password(),
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [AccountRules::googleConfirmation($this->player(), $this->hasSession() ? $this->session() : null)];
    }

    private function player(): User
    {
        /** @var User */
        return $this->user();
    }
}
