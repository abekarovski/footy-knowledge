<?php

namespace App\Http\Requests\Versus;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The battle history, optionally only the battles against one player (`opponent`, a positive integer; present but
 * empty is refused). Whether that player exists is never looked up: an unknown id lists no battles.
 */
class VersusHistoryRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'opponent' => ['sometimes', 'required', 'integer', 'min:1'],
        ];
    }

    public function opponent(): ?int
    {
        $opponent = $this->validated('opponent');

        return $opponent === null ? null : (int) $opponent;
    }
}
