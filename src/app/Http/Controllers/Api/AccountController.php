<?php

namespace App\Http\Controllers\Api;

use App\Accounts\AccountDeleter;
use App\Accounts\GoogleLink;
use App\Enums\IdentityProvider;
use App\Http\Controllers\Controller;
use App\Http\Requests\Account\DeleteAccountRequest;
use App\Http\Requests\Account\LinkGoogleRequest;
use App\Http\Requests\Account\UpdateEmailRequest;
use App\Http\Requests\Account\UpdateNameRequest;
use App\Http\Requests\Account\UpdatePasswordRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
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
        $user = $this->user($request);
        $user->update(['name' => $request->validated('name')]);

        return $this->answer($user);
    }

    public function updateEmail(UpdateEmailRequest $request): JsonResponse
    {
        $user = $this->user($request);
        $user->email = $request->validated('email');
        // A new address is unverified. Nothing reads email_verified_at yet; verification needs a mail transport.
        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }
        $user->save();

        return $this->answer($user);
    }

    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        $user = $this->user($request);
        $user->password = $request->validated('password');
        $user->save();
        $this->keepOnlyThisDevice($request, $user);

        return $this->answer($user);
    }

    public function logoutOtherDevices(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $this->keepOnlyThisDevice($request, $user);

        return $this->answer($user);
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
        $deleter->delete([$user->id]);

        // Not logout(): it rewrites remember_token on a row that is gone. This also forgets the recaller cookie.
        Auth::guard('web')->logoutCurrentDevice();
        // auth:sanctum made sanctum the default guard: its cached user would stamp the deleted id on the session
        // row that is saved when the request ends.
        $sanctum = Auth::guard('sanctum');
        assert($sanctum instanceof RequestGuard);
        $sanctum->forgetUser();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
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
