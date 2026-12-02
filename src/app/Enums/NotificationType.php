<?php

namespace App\Enums;

use App\Models\User;

/**
 * The kinds of notification a player gets. The text is rendered when the payload is built, never stored, so a new
 * wording applies to old rows. `data` holds scalars only; a type that names a player stores the id in `data`,
 * lists it in userIds() and gets the names at read time through text().
 */
enum NotificationType: string
{
    case Test = 'test';

    /** A versus challenge. data: invite_id, challenger_id, outcome (null while open, then the invite's outcome). */
    case Invite = 'invite';

    /** A friend request to the player. data: request_id, user_id (the sender). */
    case FriendRequest = 'friend_request';

    /** The player's friend request was accepted. data: request_id, user_id (the player who accepted). */
    case FriendAccepted = 'friend_accepted';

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
            self::Invite => [(int) $data['challenger_id']],
            self::FriendRequest, self::FriendAccepted => [(int) $data['user_id']],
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
            self::Invite => self::inviteText($data, $names),
            self::FriendRequest => self::nameOf($data, $names).' sent you a friend request.',
            self::FriendAccepted => self::nameOf($data, $names).' accepted your friend request.',
        };
    }

    /**
     * "<name> challenged you." and, once the invite is answered, its outcome. A name that is not in $names (a purged
     * account) reads as User::DELETED_NAME.
     *
     * @param  array<string, scalar|null>  $data
     * @param  array<int, string>  $names
     */
    private static function inviteText(array $data, array $names): string
    {
        $name = $names[(int) $data['challenger_id']] ?? User::DELETED_NAME;
        $outcome = match ($data['outcome'] ?? null) {
            'accepted' => ' Accepted.',
            'declined' => ' Declined.',
            'expired' => ' Expired.',
            'withdrawn' => ' Withdrawn.',
            default => '',
        };

        return "{$name} challenged you.{$outcome}";
    }

    /**
     * The name of the player in data's user_id; one that is not in $names (a deleted or purged account) reads as
     * User::DELETED_NAME.
     *
     * @param  array<string, scalar|null>  $data
     * @param  array<int, string>  $names
     */
    private static function nameOf(array $data, array $names): string
    {
        return $names[(int) $data['user_id']] ?? User::DELETED_NAME;
    }
}
