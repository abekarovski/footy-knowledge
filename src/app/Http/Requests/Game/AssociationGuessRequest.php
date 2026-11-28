<?php

namespace App\Http\Requests\Game;

use Illuminate\Foundation\Http\FormRequest;

class AssociationGuessRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'target' => ['required', 'string', 'in:A,B,C,D,F'],
            'guess' => ['required', 'string', 'max:100'],
        ];
    }
}
