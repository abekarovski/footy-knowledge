<?php

namespace App\Http\Controllers\Api;

use App\Accounts\GuestClaim;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /** A guest signing up keeps its row, and with it every play (GuestClaim); anyone else gets a new user. */
    public function register(RegisterRequest $request): JsonResponse
    {
        $attributes = $request->safe()->only(['name', 'email', 'password']);
        $guest = $this->guest();
        $user = DB::transaction(fn (): User => ($guest !== null ? GuestClaim::claim($guest, $attributes) : null)
            ?? User::query()->create($attributes));

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        if ($guest !== null) {
            // A newly registered player has no remember cookie; the guest's one carries the replaced token.
            $this->forgetRememberCookie();
        }

        return response()->json(['user' => new UserResource($user)], 201);
    }

    /** Logging in to an account moves nothing: a guest's plays stay on the guest row until it is pruned. */
    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = $request->safe()->only(['email', 'password']);
        $remember = $request->boolean('remember');
        $guest = $this->guest();
        if (! Auth::guard('web')->attempt($credentials, $remember)) {
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }
        $request->session()->regenerate();
        if ($guest !== null && ! $remember) {
            // Else the browser turns back into the guest once the account's session ends.
            $this->forgetRememberCookie();
        }

        return response()->json(['user' => new UserResource($request->user())]);
    }

    public function logout(Request $request): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => new UserResource($request->user())]);
    }

    /** The guest signed in on this browser, or null: nobody, or an account. */
    private function guest(): ?User
    {
        $current = Auth::guard('web')->user();

        return $current instanceof User && $current->guest ? $current : null;
    }

    private function forgetRememberCookie(): void
    {
        Cookie::queue(Cookie::forget(Auth::guard('web')->getRecallerName()));
    }
}
