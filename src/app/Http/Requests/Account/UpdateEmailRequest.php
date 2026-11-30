<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateEmailRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $user = $this->player();

        return [
            'email' => AccountRules::email($user),
            'current_password' => AccountRules::currentPasswordFor($user),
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
