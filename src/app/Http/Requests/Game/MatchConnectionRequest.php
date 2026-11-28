<?php

namespace App\Http\Requests\Game;

use Illuminate\Foundation\Http\FormRequest;

class MatchConnectionRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'left_id' => ['required', 'integer', 'min:0', 'max:99'],
            'right_id' => ['required', 'string', 'max:32'],
        ];
    }
}
