<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\User;
use App\Notifications\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The caller's newest 50 notifications with the unread count, and "mark all read". */
class NotificationController extends Controller
{
    private const int LIST = 50;

    public function index(Request $request): JsonResponse
    {
        return $this->list($this->user($request));
    }

    public function read(Request $request, Notifier $notifier): JsonResponse
    {
        $user = $this->user($request);
        $notifier->markAllRead($user);

        // The list comes back with it: a notification created just before the open can't be missed.
        return $this->list($user);
    }

    private function list(User $user): JsonResponse
    {
        return response()->json([
            'data' => Notification::payloads($user->notifications()->limit(self::LIST)->get()),
            'unread' => $user->notifications()->whereNull('read_at')->count(),
        ]);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
