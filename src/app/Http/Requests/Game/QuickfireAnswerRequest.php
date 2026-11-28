<?php

namespace App\Http\Requests\Game;

use Illuminate\Foundation\Http\FormRequest;

class QuickfireAnswerRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'index' => ['required', 'integer', 'min:0'],
            // null is a skip.
            'option' => ['present', 'nullable', 'integer', 'between:0,3'],
        ];
    }
}
