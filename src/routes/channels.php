<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

// One private channel per player; the client sees it as private-users.{id}. The id arrives as the raw string of the
// channel name: only the player's own id, written exactly as the digits of it, is let in (no int declaration, so
// private-users.abc is refused with 403 instead of raising a TypeError).
Broadcast::channel('users.{id}', fn (User $user, string $id) => (string) $user->id === $id);
