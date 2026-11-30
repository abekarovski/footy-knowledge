<?php

namespace App\Enums;

/**
 * The kinds of notification a player gets. The text is rendered when the payload is built, never stored, so a new
 * wording applies to old rows. `data` holds scalars only; a type that names a player stores the id in `data`,
 * lists it in userIds() and gets the names at read time through text().
 */
enum NotificationType: string
{
    case Test = 'test';

    /**
     * The ids of the users this notification's text names (read at payload time, so a rename shows).
     *
     * @param  array<string, scalar|null>  $data
     * @return list<int>
     */
    public function userIds(array $data): array
    {
        return match ($this) {
            self::Test => [],
        };
    }

    /**
     * The text the client shows as plain text.
     *
     * @param  array<string, scalar|null>  $data
     * @param  array<int, string>  $names  user id => name, for the ids userIds() returned
     */
    public function text(array $data, array $names = []): string
    {
        return match ($this) {
            self::Test => 'Test notification: the live connection works.',
        };
    }
}
