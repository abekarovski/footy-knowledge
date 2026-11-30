<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * An event for one player, broadcast on their private channel `users.{id}` through the queue, after the
 * surrounding transaction commits.
 *
 * The payload is built only in broadcastWith(), never from public properties: its values are scalars written out
 * by hand, never a model or a resource, and never an answer (Puzzle::$solution, Round::$secret).
 */
abstract class UserEvent implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    public function __construct(public readonly int $userId) {}

    /**
     * @return array<string, mixed>
     */
    abstract public function broadcastWith(): array;

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('users.'.$this->userId)];
    }
}
