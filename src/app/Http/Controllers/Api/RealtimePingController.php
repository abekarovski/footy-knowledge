<?php

namespace App\Http\Controllers\Api;

use App\Enums\NotificationType;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\Notifier;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The proof event: stores a test notification for the caller and broadcasts it on their private channel. */
class RealtimePingController extends Controller
{
    public function __invoke(Request $request, Notifier $notifier): Response
    {
        /** @var User $user */
        $user = $request->user();
        $notifier->send($user, NotificationType::Test);

        return response()->noContent(202);
    }
}
