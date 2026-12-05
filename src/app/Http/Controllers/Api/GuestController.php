<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** POST /api/guest: lets a browser with no session play without signing up. */
class GuestController extends Controller
{
    /**
     * Creates a guest and signs the browser in as it, with the remember cookie so it stays the same guest after the
     * session ends (201). A browser that is signed in already, as a guest or an account, gets its own user back and
     * nothing is created (200).
     */
    public function store(Request $request): JsonResponse
    {
        $current = Auth::guard('web')->user();
        if ($current instanceof User) {
            return response()->json(['user' => new UserResource($current)]);
        }

        $guest = (new User)->forceFill(['name' => '', 'email' => null, 'password' => null, 'guest' => true, 'last_seen_at' => now()]);
        $guest->save();

        Auth::guard('web')->login($guest, true);
        $request->session()->regenerate();

        return response()->json(['user' => new UserResource($guest)], 201);
    }
}
