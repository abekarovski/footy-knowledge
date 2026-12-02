import type { Page } from '@playwright/test';
import {
    answerGoogle,
    currentRound,
    expect,
    expectGameLoaded,
    expectHomeWithoutGame,
    googleSignIn,
    kickOff,
    login,
    logout,
    longName,
    newGoogleProfile,
    newPlayer,
    outOf,
    register,
    status,
    stubGoogle,
    submitLogin,
    tab,
    test,
    withoutGoogle,
} from './support';

test('a guest is sent to the login page, from any page', async ({ page }) => {
    await page.goto('/');
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByRole('heading', { name: 'Log in' })).toBeVisible();

    await page.goto('/leaderboard');
    await expect(page).toHaveURL(/\/login\?next=\/leaderboard$/);
});

test('a new player registers, lands on Home and kicks off a game right away', async ({ page }) => {
    const player = await register(page);
    await expect(page.getByRole('link', { name: 'Continue match' })).toHaveCount(0);
    await kickOff(page);

    await expect(page).toHaveURL(/\/play$/);
    await expect(page.getByTestId('player-name')).toHaveText(player.name);
    await expect(page.getByTestId('score')).toHaveText(outOf(0, 194));
    await expect(currentRound(page, 'Longest Word')).toBeVisible();
    await expect(status(page)).toHaveText('Pick the letters');
});

test('the register name field takes 30 characters and no 31st', async ({ page }) => {
    await page.goto('/register');
    const input = page.getByLabel('Your name');
    await expect(input).toHaveAttribute('maxlength', '30');

    const typed = 'B'.repeat(30) + 'C';
    await input.pressSequentially(typed);
    await expect(input).toHaveValue(typed.slice(0, 30));
});

test('a player registers with a 30-character name: it shows on /account and in the score bar, cut there with its title', async ({ page }) => {
    const name = longName();
    expect(name).toHaveLength(30);
    await register(page, { ...newPlayer(), name });

    await page.goto('/account');
    await expect(page.getByTestId('account-name')).toHaveText(name);

    await page.goto('/');
    await kickOff(page);
    const bug = page.getByTestId('player-name');
    await expect(bug).toHaveText(name);
    await expect(bug).toHaveAttribute('title', name);
});

test('registration refuses a taken email and mismatched passwords', async ({ page }) => {
    const player = await register(page);
    await logout(page);

    await page.goto('/register');
    await page.getByLabel('Your name').fill('Someone');
    await page.getByLabel('Email').fill(player.email);
    await page.getByLabel('Password', { exact: true }).fill('password-one');
    await page.getByLabel('Password again').fill('password-two');
    await page.getByRole('button', { name: 'Create account' }).click();

    await expect(page.getByRole('alert')).toBeVisible();
    await expect(page).toHaveURL(/\/register$/);
});

test('a wrong password is refused, the right one resumes the same game', async ({ page }) => {
    const player = await register(page);
    await kickOff(page);
    await tab(page, 'Step by Step');
    await page.getByRole('button', { name: 'Next step' }).click();
    await expect(status(page)).toHaveText('Step 2 · worth 18');
    await logout(page);

    await login(page, { ...player, password: 'not-the-password' });
    await expect(page.getByRole('alert')).toBeVisible();
    await expect(page).toHaveURL(/\/login$/);

    await login(page, player);
    await expect(page).toHaveURL(/\/$/);
    await page.getByRole('link', { name: 'Continue match' }).click();
    await expect(page).toHaveURL(/\/play$/);
    await expectGameLoaded(page);
    await tab(page, 'Step by Step');
    await expect(status(page)).toHaveText('Step 2 · worth 18');
});

test('login sends the player back to the page they asked for', async ({ page }) => {
    const player = await register(page);
    await logout(page);

    await page.goto('/history');
    await expect(page).toHaveURL(/\/login\?next=\/history$/);
    await submitLogin(page, player);

    await expect(page).toHaveURL(/\/history$/);
    await expect(page.getByRole('heading', { name: 'My games' })).toBeVisible();
    await expect(page.getByText('No finished games yet.')).toBeVisible();
});

test('a logged-in player skips the login page', async ({ page }) => {
    await register(page, newPlayer());
    await page.goto('/login');
    await expectHomeWithoutGame(page);

    await page.goto('/register');
    await expectHomeWithoutGame(page);
});

// Google sign-in (issue #38). Google itself is stubbed (support.ts stubGoogle): the app's redirect, state check and
// callback run for real; the stack's E2eGoogleProvider reads the profile from the stubbed code.

function continueWithGoogle(page: Page) {
    return page.getByRole('link', { name: 'Continue with Google' });
}

/** The page shows a signed-out player: /account sends them to the login page. */
async function expectSignedOut(page: Page): Promise<void> {
    await page.goto('/account');
    await expect(page).toHaveURL(/\/login\?next=\/account$/);
}

test('/login and /register offer "Continue with Google"', async ({ page }) => {
    await page.goto('/login');
    await expect(continueWithGoogle(page)).toBeVisible();
    await expect(continueWithGoogle(page)).toHaveAttribute('href', '/auth/google/redirect');

    await page.goto('/register');
    await expect(page.getByRole('heading', { name: 'Create an account' })).toBeVisible();
    await expect(continueWithGoogle(page)).toBeVisible();
    await expect(continueWithGoogle(page)).toHaveAttribute('href', '/auth/google/redirect');
});

test('"Continue with Google" leads to the Google consent page with the client id and a state', async ({ page, baseURL }) => {
    const google = await stubGoogle(page, newGoogleProfile());
    await page.goto('/login');
    await continueWithGoogle(page).click();

    // The redirect may wait for a slot of the Google throttle (support.ts stubGoogle).
    await expect(page).toHaveURL(/^https:\/\/accounts\.google\.com\//, { timeout: 75_000 });
    await expect(page.getByRole('heading', { name: 'Sign in with Google' })).toBeVisible();
    expect(google.redirects).toHaveLength(1);
    const to = google.redirects[0];
    expect(to.host).toBe('accounts.google.com');
    expect(to.searchParams.get('client_id')).toBeTruthy();
    expect(to.searchParams.get('state')).toBeTruthy();
    expect(new Set(to.searchParams.get('scope')?.split(' '))).toEqual(new Set(['openid', 'profile', 'email']));
    expect(to.searchParams.get('redirect_uri')).toBe(`${baseURL}/auth/google/callback`);
    // Only a signed-in player's confirm or link asks Google for the account picker and consent (account.spec.ts).
    expect(to.searchParams.get('prompt')).toBeNull();
});

test('a new Google account signs up and lands on Home signed in, like a registration', async ({ page }) => {
    const profile = newGoogleProfile();
    await googleSignIn(page, profile);

    await page.goto('/account');
    await expect(page).toHaveURL(/\/account$/);
    await expect(page.getByTestId('account-name')).toHaveText(profile.name);
    await expect(page.getByTestId('account-email')).toHaveText(profile.email);
});

test('cancelling on Google returns to the login page with an error, signed out', async ({ page }) => {
    await stubGoogle(page, newGoogleProfile());
    await page.goto('/login');
    await continueWithGoogle(page).click();
    await answerGoogle(page, 'Cancel');

    await expect(page).toHaveURL(/\/login/);
    await expect(page.getByRole('alert')).toHaveText('Google sign-in was cancelled.');
    await expectSignedOut(page);
});

for (const [what, state] of [
    ['a missing', null],
    ['a wrong', 'not-the-state'],
] as const) {
    test(`a callback with ${what} state returns to the login page with an error, signed out`, async ({ page }) => {
        await stubGoogle(page, newGoogleProfile(), { state });
        await page.goto('/login');
        await continueWithGoogle(page).click();
        await answerGoogle(page);

        await expect(page).toHaveURL(/\/login/);
        await expect(page.getByRole('alert')).toHaveText('Google sign-in failed. Try again.');
        await expectSignedOut(page);
    });
}

test('Google with the email of a password account is refused, signed out, and the password still works', async ({ page }) => {
    const player = await register(page);
    await logout(page);

    await stubGoogle(page, newGoogleProfile({ email: player.email, name: 'Google Name' }));
    await page.goto('/login');
    await continueWithGoogle(page).click();
    await answerGoogle(page);

    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByRole('alert')).toHaveText(
        'An account with this email already exists. Log in with your password, then link Google on the Account page.',
    );
    await expectSignedOut(page);

    await login(page, player);
    await expectHomeWithoutGame(page);
    await page.goto('/account');
    await expect(page.getByTestId('account-name')).toHaveText(player.name);
});

test('the Google error leaves the login URL, so a reload shows no error', async ({ page }) => {
    await page.goto('/login?next=/history&error=google_failed');
    await expect(page.getByRole('alert')).toHaveText('Google sign-in failed. Try again.');
    await expect(page).toHaveURL(/\/login\?next=\/history$/);

    await page.reload();
    await expect(page.getByRole('heading', { name: 'Log in' })).toBeVisible();
    await expect(page.getByRole('alert')).toHaveCount(0);
});

test('an unknown Google error code shows the failed text', async ({ page }) => {
    await page.goto('/login?error=google_whatever');
    await expect(page.getByRole('alert')).toHaveText('Google sign-in failed. Try again.');
    await expect(page).toHaveURL(/\/login$/);
});

test('an error code that is not from Google shows nothing', async ({ page }) => {
    await page.goto('/login?error=session_expired');
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByRole('heading', { name: 'Log in' })).toBeVisible();
    await expect(page.getByRole('alert')).toHaveCount(0);
});

test('Google with an unverified email of a password account is refused, signed out', async ({ page }) => {
    const player = await register(page);
    await logout(page);

    await stubGoogle(page, newGoogleProfile({ email: player.email, email_verified: false }));
    await page.goto('/login');
    await continueWithGoogle(page).click();
    await answerGoogle(page);

    await expect(page).toHaveURL(/\/login/);
    await expect(page.getByRole('alert')).toHaveText("Google has not verified this email address, so it can't be used to sign in.");
    await expectSignedOut(page);
});

test('a returning Google player whose Google email changed signs in to the same account', async ({ page }) => {
    const profile = newGoogleProfile();
    await googleSignIn(page, profile);
    await logout(page);

    await googleSignIn(page, { ...profile, email: profile.email.replace('e2e-', 'e2e-moved-') });
    await page.goto('/account');
    await expect(page.getByTestId('account-name')).toHaveText(profile.name);
    await expect(page.getByTestId('account-email')).toHaveText(profile.email);
});

test('a Google name longer than 30 characters is cut to 30 for the account', async ({ page }) => {
    const googleName = 'Bartholomew Montgomery-Fitzgerald';
    await googleSignIn(page, newGoogleProfile({ name: googleName }));

    await page.goto('/account');
    const shown = page.getByTestId('account-name');
    await expect(shown).toHaveText(googleName.slice(0, 30).trimEnd());
    expect(((await shown.textContent()) ?? '').trim().length).toBeLessThanOrEqual(30);
});

test('Google sign-in from /login?next=/account lands on Home, not on the page asked for', async ({ page }) => {
    await stubGoogle(page, newGoogleProfile());
    await page.goto('/account');
    await expect(page).toHaveURL(/\/login\?next=\/account$/);
    await continueWithGoogle(page).click();
    await answerGoogle(page);

    await expectHomeWithoutGame(page);
});

test('after a Google sign-in the remember cookie alone signs the player in on a new browser', async ({ page, browser }) => {
    const profile = newGoogleProfile();
    await googleSignIn(page, profile);

    const cookies = await page.context().cookies();
    const remember = cookies.filter((c) => c.name.startsWith('remember_web_'));
    expect(remember, 'remember_web_* cookies').toHaveLength(1);

    const context = await browser.newContext();
    await context.addCookies(remember);
    const page2 = await context.newPage();
    await page2.goto('/');
    await expectHomeWithoutGame(page2);
    await page2.goto('/account');
    await expect(page2).toHaveURL(/\/account$/);
    await expect(page2.getByTestId('account-email')).toHaveText(profile.email);
    await context.close();
});

test('with Google sign-in off, /login and /register have no "Continue with Google"', async ({ page }) => {
    await withoutGoogle(page);
    await page.goto('/login');
    await expect(page.getByRole('heading', { name: 'Log in' })).toBeVisible();
    await expect(continueWithGoogle(page)).toHaveCount(0);

    await page.goto('/register');
    await expect(page.getByRole('heading', { name: 'Create an account' })).toBeVisible();
    await expect(continueWithGoogle(page)).toHaveCount(0);
});
