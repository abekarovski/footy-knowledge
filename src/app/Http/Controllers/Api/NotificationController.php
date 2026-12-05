<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\User;
use App\Notifications\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The caller's newest 50 notifications with the unread count, "mark all read", and deleting one or all of them. A
 * notification that is unknown, already deleted or another player's answers the same 404 body.
 */
class NotificationController extends Controller
{
    private const int LIST = 50;

    private const string NOT_FOUND = 'Notification not found.';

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

    public function destroy(Request $request, Notifier $notifier, string $id): Response|JsonResponse
    {
        return $notifier->delete($this->user($request), $id)
            ? response()->noContent()
            : response()->json(['message' => self::NOT_FOUND], 404);
    }

    public function destroyAll(Request $request, Notifier $notifier): Response
    {
        $notifier->deleteAll($this->user($request));

        return response()->noContent();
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
