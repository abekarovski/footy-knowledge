<?php

namespace App\Http\Requests\Versus;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A challenge: the account email or the player id of the player to challenge. Only the shape is checked here; who the
 * player is (and every refusal) comes from App\Versus\VersusService.
 */
class ChallengeRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'player' => ['required', 'string', 'max:255'],
        ];
    }

    public function player(): string
    {
        return (string) $this->validated('player');
    }
}
