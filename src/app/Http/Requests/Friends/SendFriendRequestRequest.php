<?php

namespace App\Http\Requests\Friends;

use App\Friends\FriendGraph;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Exactly one of email and user_id. Only the shape is checked here: who the player is (and every answer about it,
 * under the key player) comes from App\Friends\FriendGraph, so an unknown email and an unknown id answer the same.
 * email has no format rule: a malformed address is just an unknown player, and so are an email too long for any
 * account and a player id that is no integer (or too big for one): they answer with the unknown player's text.
 */
class SendFriendRequestRequest extends FormRequest
{
    public const string MISSING = 'Enter an email or player id.';

    public const string BOTH = 'Send an email or a player id, not both.';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'email' => ['required_without:user_id', 'prohibits:user_id', 'nullable', 'string', 'max:255'],
            // numeric as well: integer alone lets a JSON true through (filter_var gives 1).
            'user_id' => ['required_without:email', 'nullable', 'integer', 'numeric'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required_without' => self::MISSING,
            'user_id.required_without' => self::MISSING,
            'email.prohibits' => self::BOTH,
            'email.string' => FriendGraph::NO_PLAYER,
            'email.max' => FriendGraph::NO_PLAYER,
            'user_id.integer' => FriendGraph::NO_PLAYER,
            'user_id.numeric' => FriendGraph::NO_PLAYER,
        ];
    }

    public function email(): ?string
    {
        $email = $this->validated('email');

        return is_string($email) ? $email : null;
    }

    public function userId(): ?int
    {
        $id = $this->validated('user_id');

        return $id === null ? null : (int) $id;
    }
}
