<?php

namespace App\Http\Requests\Game;

use Illuminate\Foundation\Http\FormRequest;

class OpenFieldRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'field' => ['required', 'string', 'regex:/^[A-D][1-4]$/'],
        ];
    }
}
