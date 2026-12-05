<?php

namespace App\Http\Controllers\Auth;

use App\Accounts\GoogleConfirmation;
use App\Accounts\GoogleLink;
use App\Accounts\GoogleSignIn;
use App\Enums\GoogleSignInRefusal;
use App\Enums\IdentityProvider;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Contracts\User as GoogleUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\InvalidStateException;
use RuntimeException;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;
use Throwable;

/**
 * Google sign-in and sign-up (web routes, so the OAuth state lives in the SPA's session). Both answer 404 without
 * the Google keys. The callback signs a visitor in and always lands on / (next is not carried through Google), with
 * the remember cookie set as for password login with "Keep me logged in". A guest (users.guest) counts as signed out
 * here: a sign-up from a guest session turns the guest row into the account (App\Accounts\GuestClaim), a sign-in to
 * an existing account moves nothing off the guest row. A signed-in player's callback links Google
 * to the account when the player asked for it with the current password (App\Accounts\GoogleLink), and is a
 * confirmation otherwise: it takes the place of the current password for GoogleConfirmation::WINDOW seconds. Neither
 * signs in or switches accounts. A player with a password gets no confirmation (not_needed, straight from redirect()
 * without Google unless a fresh link request is open): the password is always asked for. Failures go back to
 * /login?error=… or /account?google=… (a link has its own codes: linked, taken, already_linked, link_cancelled,
 * link_failed, link_expired). Only Google's error=access_denied is a cancel; any other error is a failure, reported.
 * A round trip a signed-in player started (STARTED_BY) that comes back signed out, or to a guest, ends in
 * google_failed: it never signs in or creates an account.
 */
class GoogleController extends Controller
{
    /** The prompt of a signed-in player's round trip (confirm or link), never of a guest's. */
    public const SIGNED_IN_PROMPT = 'select_account consent';

    /** The session key of the player who started the round trip signed in; the callback pulls it in every outcome. */
    private const STARTED_BY = 'auth.google_started_by';

    public function redirect(Request $request): SymfonyRedirectResponse
    {
        abort_unless(GoogleSignIn::enabled(), 404);

        $current = Auth::guard('web')->user();
        if ($current instanceof User && $current->guest) {
            $current = null;
        }
        // A player with a password needs no Google confirmation (confirm() would answer not_needed after Google's
        // picker and consent), so only a fresh link request of theirs goes to Google.
        if ($current instanceof User && $current->password !== null && ! GoogleLink::isFresh($request->session(), $current)) {
            return redirect()->to('/account?google=not_needed');
        }

        if ($current instanceof User) {
            $request->session()->put(self::STARTED_BY, $current->id);
        } else {
            $request->session()->forget(self::STARTED_BY);
        }

        $google = Socialite::driver('google');
        if ($current instanceof User && $google instanceof AbstractProvider) {
            // Google never approves a confirm or link silently: the player picks the account and approves on Google's
            // page. Google offers nothing stronger ("Google does not support Google Account reauth requests",
            // https://developers.google.com/identity/siwg/security-bundle), and a Google-only account's credential is
            // the browser's Google session itself, which signs in to the account anyway.
            $google->with(['prompt' => self::SIGNED_IN_PROMPT]);
        }

        return $google->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        abort_unless(GoogleSignIn::enabled(), 404);

        $startedBy = $request->session()->pull(self::STARTED_BY);
        $guard = Auth::guard('web');
        $current = $guard->user();
        $guest = $current instanceof User && $current->guest ? $current : null;
        if ($guest !== null) {
            $current = null;
        }
        if ($current instanceof User) {
            if (GoogleLink::isFresh($request->session(), $current)) {
                return $this->link($request, $current);
            }
            // The player asked to link but took longer than GoogleLink::WINDOW on Google: nothing is linked, and the
            // callback says so instead of answering as a confirmation.
            if (GoogleLink::isExpired($request->session(), $current)) {
                GoogleLink::forget($request->session());

                return redirect()->to('/account?google=link_expired');
            }
            // A request made for another account never counts.
            GoogleLink::forget($request->session());

            return $this->confirm($request, $current);
        }

        // Started by a signed-in player whose sign-in ended meanwhile while the session stayed: the round trip was a
        // confirmation or a link, never a sign-in or a sign-up.
        if ($startedBy !== null) {
            return redirect()->to('/login?error=google_failed');
        }

        $error = $this->googleError($request);
        if ($error !== null) {
            return redirect()->to('/login?error=google_'.$error);
        }

        $google = $this->googleUser();
        $sub = $this->sub($google);
        $email = $google?->getEmail();
        if ($google === null || $sub === '' || ! is_string($email) || $email === '') {
            return redirect()->to('/login?error=google_failed');
        }

        // Declared a string, but the name is whatever the provider's JSON held.
        $name = $google->getName();
        $user = GoogleSignIn::resolve($sub, $email, $this->emailVerified($google), is_string($name) ? $name : null, $guest);
        if ($user instanceof GoogleSignInRefusal) {
            return redirect()->to('/login?error='.$user->value);
        }

        $guard->login($user, true);
        $request->session()->regenerate();

        return redirect()->to('/');
    }

    /**
     * Anyone can send the signed-in player to the callback (a cross-site link), so only a callback that gets a Google
     * profile (past the state check: the round trip the player started) uses the link request up. An error from
     * Google (a cancel or a failure), a failed state check or Google unreachable leaves it for the real return until it
     * expires.
     */
    private function link(Request $request, User $user): RedirectResponse
    {
        $error = $this->googleError($request);
        if ($error !== null) {
            return redirect()->to('/account?google=link_'.$error);
        }

        $google = $this->googleUser();
        if ($google === null) {
            return redirect()->to('/account?google=link_failed');
        }
        GoogleLink::forget($request->session());

        $sub = $this->sub($google);
        if ($sub === '') {
            return redirect()->to('/account?google=link_failed');
        }

        return redirect()->to('/account?google='.GoogleSignIn::link($user, $sub));
    }

    private function confirm(Request $request, User $user): RedirectResponse
    {
        // A confirmation never replaces an existing password (AccountRules::currentPasswordFor), so it would unlock
        // nothing: none is marked, and Google is not asked.
        if ($user->password !== null) {
            return redirect()->to('/account?google=not_needed');
        }

        $error = $this->googleError($request);
        if ($error !== null) {
            return redirect()->to('/account?google='.$error);
        }

        $sub = $this->sub($this->googleUser());
        if ($sub === '') {
            return redirect()->to('/account?google=failed');
        }

        $linked = $user->identities()
            ->where('provider', IdentityProvider::Google)
            ->where('provider_user_id', $sub)
            ->exists();
        if (! $linked) {
            return redirect()->to('/account?google=mismatch');
        }

        GoogleConfirmation::mark($request->session(), $user);

        return redirect()->to('/account?google=confirmed');
    }

    /**
     * How the callback's `error` ends, or null without one: Google's access_denied (the player said no) is cancelled,
     * anything else (server_error, temporarily_unavailable, a broken request) is failed and reported with the value.
     */
    private function googleError(Request $request): ?string
    {
        if (! $request->has('error')) {
            return null;
        }

        $error = $request->input('error');
        if ($error === 'access_denied') {
            return 'cancelled';
        }

        $value = is_string($error) ? $error : 'a non-string value';
        report(new RuntimeException('Google answered the callback with error='.$value.'.'));

        return 'failed';
    }

    /**
     * The Google profile, or null when anything on the way failed, so every caller redirects with its failed code: the
     * state check (expected: a stale or forged callback, not reported), Google unreachable, or an answer Socialite
     * cannot read (a TypeError in the mapping, broken JSON or JWT; reported).
     */
    private function googleUser(): ?GoogleUser
    {
        try {
            return Socialite::driver('google')->user();
        } catch (InvalidStateException) {
            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private function sub(?GoogleUser $google): string
    {
        // Declared a string, but the id is whatever the provider's JSON held.
        $id = $google?->getId();

        return is_scalar($id) ? (string) $id : '';
    }

    private function emailVerified(GoogleUser $google): bool
    {
        $verified = $google instanceof AbstractUser ? ($google->getRaw()['email_verified'] ?? null) : null;

        return $verified === true || $verified === 'true';
    }
}
