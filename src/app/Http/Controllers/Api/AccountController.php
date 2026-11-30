<?php

namespace App\Http\Controllers\Api;

use App\Accounts\AccountDeleter;
use App\Accounts\GoogleLink;
use App\Enums\IdentityProvider;
use App\Events\Realtime\SessionsEnded;
use App\Http\Controllers\Controller;
use App\Http\Requests\Account\DeleteAccountRequest;
use App\Http\Requests\Account\LinkGoogleRequest;
use App\Http\Requests\Account\UpdateEmailRequest;
use App\Http\Requests\Account\UpdateNameRequest;
use App\Http\Requests\Account\UpdatePasswordRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\RequestGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The signed-in player's own account: name, email, password, other devices, Google, deletion. Answers carry id, name,
 * email, has_password. A player without a password (Google only) confirms with Google instead of giving the current
 * password (App\Accounts\GoogleConfirmation); setting the first password goes through updatePassword(). A player
 * with a password adds Google with linkGoogle() and then the Google round trip (App\Accounts\GoogleLink).
 */
class AccountController extends Controller
{
    public function updateName(UpdateNameRequest $request): JsonResponse
    {
        return $this->onLiveAccount($request, function (User $user) use ($request): void {
            $user->update(['name' => $request->validated('name')]);
        });
    }

    public function updateEmail(UpdateEmailRequest $request): JsonResponse
    {
        return $this->onLiveAccount($request, function (User $user) use ($request): void {
            $user->email = $request->validated('email');
            // A new address is unverified. Nothing reads email_verified_at yet; verification needs a mail transport.
            if ($user->isDirty('email')) {
                $user->email_verified_at = null;
            }
            $user->save();
        });
    }

    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        return $this->onLiveAccount($request, function (User $user) use ($request): void {
            $user->password = $request->validated('password');
            $user->save();
            $this->keepOnlyThisDevice($request, $user);
        });
    }

    public function logoutOtherDevices(Request $request): JsonResponse
    {
        return $this->onLiveAccount($request, fn (User $user) => $this->keepOnlyThisDevice($request, $user));
    }

    /** Whether the account has a Google sign-in; nothing about the Google account itself. */
    public function google(Request $request): JsonResponse
    {
        $linked = $this->user($request)->identities()->where('provider', IdentityProvider::Google)->exists();

        return response()->json(['linked' => $linked]);
    }

    /** Opens the link window; the SPA then goes to /auth/google/redirect, whose callback links the Google account. */
    public function linkGoogle(LinkGoogleRequest $request): Response
    {
        GoogleLink::mark($request->session(), $this->user($request));

        return response()->noContent();
    }

    public function destroy(DeleteAccountRequest $request, AccountDeleter $deleter): Response
    {
        $user = $this->user($request);
        $deleter->delete($user);

        $this->signOutThisDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    /**
     * Runs $change on the player's row, re-read under a lock. AccountDeleter::delete() locks the same row, so a request
     * that signed in before a delete committed finds no live account (the soft delete scope) and answers 401 instead
     * of writing the real name, email or password back on the anonymised row or signing the deleted account in.
     *
     * @param  Closure(User): void  $change
     *
     * @throws AuthenticationException
     */
    private function onLiveAccount(Request $request, Closure $change): JsonResponse
    {
        $id = $this->user($request)->id;
        $user = DB::transaction(function () use ($id, $change): ?User {
            $user = User::query()->lockForUpdate()->find($id);
            if ($user !== null) {
                $change($user);
            }

            return $user;
        });

        if ($user === null) {
            $this->signOutThisDevice();

            throw new AuthenticationException;
        }

        return $this->answer($user);
    }

    /** Ends the sign-in of this request without writing to the users row. */
    private function signOutThisDevice(): void
    {
        // Not logout(): it writes a new remember_token on the user row. This also forgets the recaller cookie.
        Auth::guard('web')->logoutCurrentDevice();
        // auth:sanctum made sanctum the default guard: its cached user would stamp the deleted account's id on the
        // session row that is saved when the request ends.
        $sanctum = Auth::guard('sanctum');
        assert($sanctum instanceof RequestGuard);
        $sanctum->forgetUser();
    }

    /**
     * Every other session of the player ends, this one stays: the other devices' remember cookies stop working
     * (new remember_token), their sessions rows go, and this device gets a fresh session id.
     */
    private function keepOnlyThisDevice(Request $request, User $user): void
    {
        $guard = Auth::guard('web');
        $remember = $request->cookies->has($guard->getRecallerName());

        $user->setRememberToken(Str::random(60));
        $user->save();
        // New session id, fresh password hash in the session, a new recaller cookie only if this device had one.
        $guard->login($user, $remember);

        DB::table('sessions')
            ->where('user_id', $user->id)
            ->where('id', '!=', $request->session()->getId())
            ->delete();

        // The other devices' open tabs stay subscribed to users.{id} (Reverb checks it only when they subscribe):
        // tell them to check their session. After the response, so this device holds its new session cookie before
        // its own tab gets the event and checks.
        defer(fn () => event(new SessionsEnded($user->id)));
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }

    private function answer(User $user): JsonResponse
    {
        return response()->json(['user' => new UserResource($user)]);
    }
}
