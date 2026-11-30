<?php

namespace Tests\Support;

use App\Versus\Presence;

/**
 * Presence for tests: everybody is offline unless a test sets them online (or unknown, null).
 */
class FakePresence implements Presence
{
    /** How often a pull was made, so a test can see that none was. */
    public int $pulls = 0;

    /** @var array<int, bool|null> */
    private array $states = [];

    public function isOnline(int $userId): ?bool
    {
        $this->pulls++;

        return array_key_exists($userId, $this->states) ? $this->states[$userId] : false;
    }

    public function online(int ...$userIds): void
    {
        foreach ($userIds as $id) {
            $this->states[$id] = true;
        }
    }

    public function offline(int ...$userIds): void
    {
        foreach ($userIds as $id) {
            $this->states[$id] = false;
        }
    }

    public function unknown(int ...$userIds): void
    {
        foreach ($userIds as $id) {
            $this->states[$id] = null;
        }
    }
}
