<?php

namespace App\Http\Requests\Game;

use Illuminate\Foundation\Http\FormRequest;

class AcceptWordRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'accept' => ['required', 'boolean'],
        ];
    }
}
