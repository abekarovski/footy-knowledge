<?php

namespace App\Models;

use App\Enums\NotificationType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;

/**
 * A stored message for one player (the table of Laravel's database notifications, written only by
 * App\Notifications\Notifier). `payload()` is the only shape that leaves the server.
 *
 * @property string $id
 * @property NotificationType $type
 * @property string $notifiable_type
 * @property int $notifiable_id
 * @property array<string, scalar|null> $data
 * @property Carbon|null $read_at
 * @property Carbon $created_at
 */
class Notification extends DatabaseNotification
{
    use HasUuids;

    /**
     * The payloads of several rows, with one query for all the names they need (none when they need none).
     *
     * @param  iterable<Notification>  $notifications
     * @return list<array{id: string, type: string, text: string, data: object, actions: list<string>, link: string|null, created_at: string, read_at: string|null}>
     */
    public static function payloads(iterable $notifications): array
    {
        $rows = [];
        $ids = [];
        foreach ($notifications as $notification) {
            $rows[] = $notification;
            array_push($ids, ...$notification->type->userIds($notification->data));
        }

        $names = self::namesOf($ids);

        return array_map(fn (Notification $notification) => $notification->payloadWith($names), $rows);
    }

    /**
     * The item the list endpoints and the live events carry. The text is rendered here with the current names
     * of the users it names.
     *
     * @return array{id: string, type: string, text: string, data: object, actions: list<string>, link: string|null, created_at: string, read_at: string|null}
     */
    public function payload(): array
    {
        return $this->payloadWith(self::namesOf($this->type->userIds($this->data)));
    }

    protected function casts(): array
    {
        return [
            'type' => NotificationType::class,
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private static function namesOf(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var array<int, string> */
        return User::query()->whereIn('id', array_values(array_unique($ids)))->pluck('name', 'id')->all();
    }

    /**
     * @param  array<int, string>  $names
     * @return array{id: string, type: string, text: string, data: object, actions: list<string>, link: string|null, created_at: string, read_at: string|null}
     */
    private function payloadWith(array $names): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'text' => $this->type->text($this->data, $names),
            'data' => (object) $this->data,
            'actions' => $this->type->actions($this->data),
            'link' => $this->type->link($this->data),
            'created_at' => $this->created_at->toIso8601String(),
            'read_at' => $this->read_at?->toIso8601String(),
        ];
    }
}
