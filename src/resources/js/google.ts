import { api } from './api';
import type { ToastKind } from './composables/toasts';

// Google sign-in. The server writes <meta name="google-enabled" content="1"> when both Google keys are set and
// content="0" otherwise (app.blade.php); without them the "Continue with Google" and "Confirm with Google" links stay
// hidden and /auth/google/* answers 404. The links are plain <a> elements to GOOGLE_REDIRECT: the server route, not
// a Vue route, and never with a `next` (Google sign-in always lands on /).
// Google never links to an account by email: a guest whose Google email belongs to an account is refused
// (google_email_taken). A signed-in password player links Google on /account instead: POST /api/account/google-link
// with the current password, then GOOGLE_REDIRECT, which comes back as /account?google=linked|taken|….
// For a signed-in player (a confirmation or a link) the server's redirect asks Google for prompt=select_account
// consent, so Google never approves silently.

export const googleEnabled = document.querySelector('meta[name="google-enabled"]')?.getAttribute('content') === '1';

export const GOOGLE_REDIRECT = '/auth/google/redirect';

/**
 * The /login?error= codes the Google callback sends, and their texts. Any other google_ code shows the failed text;
 * a code without the google_ prefix shows nothing.
 */
const SIGN_IN_ERRORS: Record<string, string> = {
    google_cancelled: 'Google sign-in was cancelled.',
    google_failed: 'Google sign-in failed. Try again.',
    google_unverified: "Google has not verified this email address, so it can't be used to sign in.",
    google_email_taken: 'An account with this email already exists. Log in with your password, then link Google on the Account page.',
};

/** The text of a /login?error= code, or empty when there is none. */
export function googleSignInError(code: unknown): string {
    if (typeof code !== 'string' || !code.startsWith('google_')) return '';
    return SIGN_IN_ERRORS[code] ?? SIGN_IN_ERRORS.google_failed;
}

/**
 * The /account?google= codes the redirect and the callback send to a signed-in player, as a toast: a confirmation
 * (confirmed, cancelled, failed, mismatch, or not_needed for a player with a password, who always gives it instead)
 * or a link (linked, taken, link_cancelled, link_failed, link_expired after more than 300 s on Google,
 * already_linked).
 */
const CONFIRM_TOASTS: Record<string, { message: string; kind: ToastKind }> = {
    confirmed: { message: 'Confirmed with Google.', kind: 'success' },
    cancelled: { message: 'Google confirmation was cancelled.', kind: 'error' },
    failed: { message: 'Google confirmation failed. Try again.', kind: 'error' },
    mismatch: { message: 'That Google account is not linked to this account.', kind: 'error' },
    not_needed: { message: 'Your account uses its password; no Google confirmation is needed.', kind: 'info' },
    linked: { message: 'Google is linked. You can now log in with Google.', kind: 'success' },
    taken: { message: 'That Google account is already linked to another account.', kind: 'error' },
    link_cancelled: { message: 'Linking Google was cancelled.', kind: 'error' },
    link_failed: { message: 'Linking Google failed. Try again.', kind: 'error' },
    link_expired: { message: 'Linking Google took too long. Try again.', kind: 'error' },
    already_linked: { message: 'This account is already linked to Google.', kind: 'error' },
};

/** The toast of a /account?google= code, or null for an unknown one. */
export function googleConfirmToast(code: unknown): { message: string; kind: ToastKind } | null {
    return typeof code === 'string' ? (CONFIRM_TOASTS[code] ?? null) : null;
}

/** Whether the signed-in player's account has a Google login (GET /api/account/google). */
export async function googleLinked(): Promise<boolean> {
    return (await api.get<{ linked: boolean }>('/account/google')).data.linked;
}

/**
 * Starts linking Google to the signed-in account: the server checks the current password (null for an account
 * without one: none is sent) and remembers the intent; the caller then goes to GOOGLE_REDIRECT.
 */
export async function startGoogleLink(currentPassword: string | null): Promise<void> {
    await api.post('/account/google-link', currentPassword === null ? {} : { current_password: currentPassword });
}

/**
 * The email a Google-only player typed before "Confirm with Google" (the page unloads for the round trip), kept in
 * sessionStorage for this tab only. Only the email: a password is never stored.
 */
const EMAIL_DRAFT_KEY = 'footy-email-draft';

/** Keeps the typed email for the return from Google. Storage that is blocked keeps nothing. */
export function saveEmailDraft(email: string): void {
    try {
        sessionStorage.setItem(EMAIL_DRAFT_KEY, email);
    } catch {
        // Nothing to keep the draft in: the player types it again.
    }
}

/** The kept email, removed in the same step; empty when there is none. */
export function takeEmailDraft(): string {
    try {
        const draft = sessionStorage.getItem(EMAIL_DRAFT_KEY) ?? '';
        sessionStorage.removeItem(EMAIL_DRAFT_KEY);
        return draft;
    } catch {
        return '';
    }
}
