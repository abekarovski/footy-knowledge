<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Account\AccountRules;
use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => AccountRules::name(),
            'email' => AccountRules::email(),
            'password' => AccountRules::password(),
        ];
    }
}
