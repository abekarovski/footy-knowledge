<?php

namespace App\Policies;

use App\Models\Play;
use App\Models\User;

class PlayPolicy
{
    public function view(User $user, Play $play): bool
    {
        return $play->user_id === $user->id;
    }

    public function play(User $user, Play $play): bool
    {
        return $play->user_id === $user->id;
    }
}
