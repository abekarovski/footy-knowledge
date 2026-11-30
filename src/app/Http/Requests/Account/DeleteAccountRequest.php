<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class DeleteAccountRequest extends FormRequest
{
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
        return [AccountRules::googleConfirmation($this->player(), $this->hasSession() ? $this->session() : null)];
    }

    private function player(): User
    {
        /** @var User */
        return $this->user();
    }
}
