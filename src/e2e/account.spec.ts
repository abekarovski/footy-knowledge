import type { Browser, Page } from '@playwright/test';
import {
    answerGoogle,
    expect,
    expectHomeWithoutGame,
    googleSignIn,
    kickOff,
    login,
    longName,
    logout,
    newGoogleProfile,
    newPlayer,
    playerId,
    playPerfectGame,
    register,
    signedInStubs,
    stubApi,
    stubGoogle,
    test,
    withoutGoogle,
    type GoogleProfile,
    type GoogleStub,
    type Player,
} from './support';

// The Account page of issue #23 (pages/Account.vue, pages/account/AccountField.vue): change the name, email and
// password, log out other devices, delete the account. Real API, one new player per test (the per-user throttles
// reset with it); the mobile check at the end is stubbed.

/** One section of the page by its heading ("Name", "Email", "Password", "Other devices", "Sound", "Google", "Delete account"). */
function section(page: Page, name: string) {
    return page.getByRole('region', { name, exact: true });
}

/** The toast with this text. */
function toast(page: Page, text: string) {
    return page.getByRole('status').filter({ hasText: text });
}

async function openAccount(page: Page): Promise<void> {
    await page.getByTestId('app-nav').getByRole('link', { name: 'Account' }).click();
    await expect(page).toHaveURL(/\/account$/);
}

/** The same player signed in on a second device: its own browser context, "Keep me logged in" on, Home shown. */
async function secondDevice(browser: Browser, player: Player): Promise<Page> {
    const context = await browser.newContext();
    const page2 = await context.newPage();
    await login(page2, player);
    await expectHomeWithoutGame(page2);
    return page2;
}

/**
 * A device whose session ended ends on the login page: either its next action (opening Leaderboard) gets the 401, or
 * the session.ended event of the other device's change already made the open tab check its session and sent it there.
 */
async function expectSessionEnded(page2: Page): Promise<void> {
    const leaderboard = page2.getByTestId('app-nav').getByRole('link', { name: 'Leaderboard' });
    const ended = page2.waitForURL(/\/login/);
    // The click has no end of its own once the event moves the tab to /login (the link never comes back), so it only
    // races the navigation. The abandoned click rejects when the context closes; that rejection is swallowed here.
    const click = leaderboard.click().catch(() => undefined);
    await Promise.race([ended, click]);
    await ended;
    await expect(page2).toHaveURL(/\/login/);
}

/** The Leaderboard page opens and shows (this device's session works). */
async function expectLeaderboardOpens(page: Page): Promise<void> {
    await page.getByTestId('app-nav').getByRole('link', { name: 'Leaderboard' }).click();
    await expect(page).toHaveURL(/\/leaderboard$/);
    await expect(page.getByRole('heading', { name: 'Leaderboard', level: 1 })).toBeVisible();
    await expect(page.getByTestId('loading')).toHaveCount(0);
}

test('the nav opens the Account page with the player, the Sound switch and Log out', async ({ page }) => {
    const player = await register(page);

    await openAccount(page);
    await expect(page.getByTestId('app-nav').getByRole('link', { name: 'Account' })).toHaveAttribute('aria-current', 'page');
    await expect(page.getByRole('heading', { name: 'Account', level: 1 })).toBeVisible();
    await expect(page.getByTestId('account-name')).toHaveText(player.name);
    await expect(page.getByTestId('account-email')).toHaveText(player.email);

    const sound = page.getByRole('switch', { name: 'Sound' });
    await expect(sound).toHaveAttribute('aria-checked', 'false');
    await sound.click();
    await expect(sound).toHaveAttribute('aria-checked', 'true');
    await sound.click();
    await expect(sound).toHaveAttribute('aria-checked', 'false');

    await page.getByRole('button', { name: 'Log out', exact: true }).click();
    await expect(page).toHaveURL(/\/login/);
});

test('the Profile card shows the player id from /api/auth/me, with the name and the email', async ({ page }) => {
    const player = await register(page);
    await openAccount(page);

    const profile = section(page, 'Profile');
    await expect(profile.getByText('Player id', { exact: true })).toBeVisible();
    await expect(profile.getByTestId('account-id')).toHaveText(String(await playerId(page)));
    await expect(profile.getByTestId('account-name')).toHaveText(player.name);
    await expect(profile.getByTestId('account-email')).toHaveText(player.email);
});

test('the name changes: busy button, toast, the new name on the page and in the score bar', async ({ page }) => {
    const player = await register(page);
    await kickOff(page);
    await page.goto('/account');
    await expect(page.getByTestId('account-name')).toHaveText(player.name);

    await page.route('**/api/account/name', async (route) => {
        await new Promise((done) => setTimeout(done, 700));
        await route.continue();
    });
    const name = section(page, 'Name');
    const newName = `Ren ${player.name.slice(-6)}`;
    await name.getByLabel('Your name').fill(newName);
    const save = name.getByRole('button', { name: 'Save name' });
    await save.click();
    await expect(save).toHaveAttribute('aria-busy', 'true');
    await expect(toast(page, 'Name saved.')).toBeVisible();
    await expect(save).not.toHaveAttribute('aria-busy', 'true');
    // No reload: the page shows the new name from the answer.
    await expect(page.getByTestId('account-name')).toHaveText(newName);

    await page.getByTestId('app-nav').getByRole('link', { name: 'Home' }).click();
    await page.getByRole('link', { name: 'Continue match' }).click();
    await expect(page).toHaveURL(/\/play$/);
    await expect(page.getByTestId('player-name')).toHaveText(newName);
});

test('a name of 30 characters is saved and shows in full on the Profile card', async ({ page }) => {
    await register(page);
    await openAccount(page);

    const newName = longName();
    expect(newName).toHaveLength(30);
    const name = section(page, 'Name');
    await name.getByLabel('Your name').fill(newName);
    await name.getByRole('button', { name: 'Save name' }).click();

    await expect(toast(page, 'Name saved.')).toBeVisible();
    await expect(page.getByTestId('account-name')).toHaveText(newName);
});

test('a name of 31 characters is refused under the field, with no toast', async ({ page }) => {
    const player = await register(page);
    await openAccount(page);

    const name = section(page, 'Name');
    const input = name.getByLabel('Your name');
    await input.fill('A'.repeat(31));
    const save = name.getByRole('button', { name: 'Save name' });
    await save.click();

    await expect(name.getByTestId('field-error')).toContainText('30 characters');
    await expect(input).toHaveAttribute('aria-invalid', 'true');
    await expect(input).toHaveAccessibleDescription(/30 characters/);
    await expect(save).not.toHaveAttribute('aria-busy', 'true');
    await expect(toast(page, 'Name saved.')).toHaveCount(0);
    await expect(page.getByTestId('account-name')).toHaveText(player.name);

    // The error clears when the player edits the field.
    await input.fill('Short name');
    await expect(name.getByTestId('field-error')).toHaveCount(0);
});

test('an email change with a wrong current password is refused and the email stays', async ({ page }) => {
    const player = await register(page);
    await openAccount(page);

    const email = section(page, 'Email');
    await email.getByLabel('Email', { exact: true }).fill(player.email.replace('e2e-', 'e2e-wrong-'));
    await email.getByLabel('Current password').fill('not-the-password');
    await email.getByRole('button', { name: 'Save email' }).click();

    await expect(email.getByTestId('field-error')).toHaveText(/password is incorrect/i);
    await expect(email.getByLabel('Current password')).toHaveAttribute('aria-invalid', 'true');
    await expect(toast(page, 'Email saved.')).toHaveCount(0);

    await page.reload();
    await expect(page.getByTestId('account-email')).toHaveText(player.email);
});

test('an email change with the right current password is saved and works for the next login', async ({ page }) => {
    const player = await register(page);
    await openAccount(page);
    const newEmail = player.email.replace('e2e-', 'e2e-new-');

    const email = section(page, 'Email');
    await email.getByLabel('Email', { exact: true }).fill(newEmail);
    await email.getByLabel('Current password').fill(player.password);
    await email.getByRole('button', { name: 'Save email' }).click();
    await expect(toast(page, 'Email saved.')).toBeVisible();
    await expect(page.getByTestId('account-email')).toHaveText(newEmail);
    await expect(email.getByLabel('Current password')).toHaveValue('');

    await logout(page);
    await login(page, { ...player, email: newEmail });
    await expectHomeWithoutGame(page);
});

test('a password change with a wrong current password is refused', async ({ page }) => {
    const player = await register(page);
    await openAccount(page);

    const password = section(page, 'Password');
    await password.getByLabel('Current password').fill('not-the-password');
    await password.getByLabel('New password', { exact: true }).fill(`${player.password}-new`);
    await password.getByLabel('New password again', { exact: true }).fill(`${player.password}-new`);
    await password.getByRole('button', { name: 'Change password' }).click();

    await expect(password.getByTestId('field-error')).toHaveText(/password is incorrect/i);
    await expect(password.getByLabel('Current password')).toHaveAttribute('aria-invalid', 'true');
    await expect(toast(page, 'Password changed.')).toHaveCount(0);
});

test('a password change keeps this device and logs out the other one', async ({ page, browser }) => {
    const player = await register(page);
    const page2 = await secondDevice(browser, player);
    await openAccount(page);

    const newPassword = `${player.password}-new`;
    const password = section(page, 'Password');
    await password.getByLabel('Current password').fill(player.password);
    await password.getByLabel('New password', { exact: true }).fill(newPassword);
    await password.getByLabel('New password again', { exact: true }).fill(newPassword);
    await password.getByRole('button', { name: 'Change password' }).click();

    await expect(toast(page, 'Password changed. Your other devices are logged out.')).toBeVisible();
    await expect(page).toHaveURL(/\/account$/);
    await expect(password.getByLabel('Current password')).toHaveValue('');
    await expect(password.getByLabel('New password', { exact: true })).toHaveValue('');
    await expect(password.getByLabel('New password again', { exact: true })).toHaveValue('');

    await expectSessionEnded(page2);
    await expectLeaderboardOpens(page);
    await page2.context().close();
});

test('Log out other devices keeps this device and logs out the other one', async ({ page, browser }) => {
    const player = await register(page);
    const page2 = await secondDevice(browser, player);
    await openAccount(page);

    await section(page, 'Other devices').getByRole('button', { name: 'Log out other devices' }).click();
    await expect(toast(page, 'Your other devices are logged out.')).toBeVisible();

    await expectSessionEnded(page2);
    await expectLeaderboardOpens(page);
    await page2.context().close();
});

test('Delete account: Cancel in the confirm sends nothing and keeps the account', async ({ page }) => {
    const player = await register(page);
    await openAccount(page);
    const deletes: string[] = [];
    page.on('request', (r) => {
        if (r.method() === 'DELETE' && new URL(r.url()).pathname === '/api/account') deletes.push(r.url());
    });

    const del = section(page, 'Delete account');
    await del.getByLabel('Current password').fill(player.password);
    await del.getByRole('button', { name: 'Delete account' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toContainText("Delete your account? Your games and scores are deleted with it. Battles stay in your opponents' history as Deleted player. This cannot be undone.");
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(dialog).toHaveCount(0);

    await expect(page).toHaveURL(/\/account$/);
    expect(deletes, 'DELETE /api/account requests').toEqual([]);

    await logout(page);
    await login(page, player);
    await expectHomeWithoutGame(page);
});

test('Delete account with a wrong current password shows the error under the field', async ({ page }) => {
    await register(page);
    await openAccount(page);

    const del = section(page, 'Delete account');
    await del.getByLabel('Current password').fill('not-the-password');
    await del.getByRole('button', { name: 'Delete account' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Delete account' }).click();

    await expect(del.getByTestId('field-error')).toHaveText(/password is incorrect/i);
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page).toHaveURL(/\/account$/);
    await expect(page.getByTestId('account-name')).toBeVisible();
});

test('Delete account with the right password logs out, and the old credentials fail', async ({ page }) => {
    const player = await register(page);
    await openAccount(page);

    const del = section(page, 'Delete account');
    await del.getByLabel('Current password').fill(player.password);
    await del.getByRole('button', { name: 'Delete account' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Delete account' }).click();

    await expect(page).toHaveURL(/\/login/);
    await expect(toast(page, 'Your account is deleted.')).toBeVisible();

    // The old credentials get the same errors as an email that was never registered (issue #40: soft delete).
    await login(page, player);
    await expect(page.getByTestId('field-error').first()).toBeVisible();
    await expect(page).toHaveURL(/\/login$/);
    const deletedErrors = await page.getByTestId('field-error').allTextContents();

    await login(page, newPlayer());
    await expect(page.getByTestId('field-error').first()).toBeVisible();
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByTestId('field-error')).toHaveText(deletedErrors);

    // The same name, email and password register a new account.
    await register(page, player);
    await openAccount(page);
    await expect(page.getByTestId('account-name')).toHaveText(player.name);
    await expect(page.getByTestId('account-email')).toHaveText(player.email);
});

test('a renamed player shows on the leaderboard under the new name, and is gone after deleting the account', async ({ page }, info) => {
    test.skip(info.project.name !== 'chromium', 'a perfect game takes about 3 minutes; chromium only');
    test.setTimeout(180_000);
    const player = await register(page);
    await kickOff(page);
    // A perfect game: only the top 20 show on the leaderboard and ties go to the game finished first (game.spec.ts).
    await playPerfectGame(page);

    await page.goto('/account');
    const newName = `Ren ${player.name.slice(-6)}`;
    const name = section(page, 'Name');
    await name.getByLabel('Your name').fill(newName);
    await name.getByRole('button', { name: 'Save name' }).click();
    await expect(toast(page, 'Name saved.')).toBeVisible();

    await page.getByTestId('app-nav').getByRole('link', { name: 'Leaderboard' }).click();
    const row = page.getByTestId('leaderboard-row').filter({ hasText: newName });
    await expect(row).toHaveCount(1);
    await expect(row.getByTestId('you-chip')).toHaveText('You');
    await expect(page.getByTestId('leaderboard-row').filter({ hasText: player.name })).toHaveCount(0);

    await openAccount(page);
    const del = section(page, 'Delete account');
    await del.getByLabel('Current password').fill(player.password);
    await del.getByRole('button', { name: 'Delete account' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Delete account' }).click();
    await expect(page).toHaveURL(/\/login/);

    await register(page);
    await page.goto('/leaderboard');
    await expect(page.getByRole('heading', { name: 'Leaderboard', level: 1 })).toBeVisible();
    await expect(page.getByTestId('loading')).toHaveCount(0);
    await expect(page.getByTestId('leaderboard-row').filter({ hasText: newName })).toHaveCount(0);
    await expect(page.getByTestId('leaderboard-row').filter({ hasText: player.name })).toHaveCount(0);
});

// Google-only accounts (issue #38): no password, so changing the email, setting a password and deleting the account
// need a fresh Google confirmation ("Confirm with Google", the stubbed Google round trip of support.ts stubGoogle).

/** Confirms with the stubbed Google as `profile` from the "Confirm with Google" link of one section. */
async function confirmWithGoogle(page: Page, sectionName: string, profile: GoogleProfile): Promise<GoogleStub> {
    const stub = await stubGoogle(page, profile);
    await section(page, sectionName).getByRole('link', { name: 'Confirm with Google' }).click();
    await answerGoogle(page);
    await expect(page).toHaveURL(/\/account$/);
    return stub;
}

/** A signed-in player's round trip asks Google to show the account picker and the consent page, never to skip them. */
function expectSignedInPrompt(stub: GoogleStub): void {
    expect(stub.redirects, 'the redirects to Google').toHaveLength(1);
    expect(stub.redirects[0].searchParams.get('prompt')).toBe('select_account consent');
}

/** Saves a new email on a Google-only account without a confirmation: refused under the link, the email stays. */
async function expectEmailNeedsConfirmation(page: Page, profile: GoogleProfile): Promise<void> {
    const email = section(page, 'Email');
    await email.getByLabel('Email', { exact: true }).fill(profile.email.replace('e2e-', 'e2e-unconfirmed-'));
    await email.getByRole('button', { name: 'Save email' }).click();
    await expect(email.getByTestId('field-error')).toHaveText('Confirm with Google first.');
    await expect(toast(page, 'Email saved.')).toHaveCount(0);
    await page.reload();
    await expect(page.getByTestId('account-email')).toHaveText(profile.email);
}

test('a Google-only account confirms with Google instead of a current password', async ({ page }) => {
    const profile = newGoogleProfile();
    await googleSignIn(page, profile);
    await openAccount(page);

    for (const name of ['Email', 'Set a password', 'Delete account']) {
        await expect(section(page, name).getByRole('link', { name: 'Confirm with Google' })).toHaveAttribute('href', '/auth/google/redirect');
        await expect(section(page, name).getByLabel('Current password')).toHaveCount(0);
    }
    await expect(section(page, 'Password')).toHaveCount(0);
    await expect(section(page, 'Set a password').getByLabel('New password', { exact: true })).toBeVisible();
    await expect(section(page, 'Set a password').getByLabel('New password again', { exact: true })).toBeVisible();

    await expectEmailNeedsConfirmation(page, profile);
});

test('a Google-only account confirms with Google, changes the email, sets a password and logs in with it', async ({ page }) => {
    const profile = newGoogleProfile();
    await googleSignIn(page, profile);
    await openAccount(page);

    await confirmWithGoogle(page, 'Email', profile);
    await expect(toast(page, 'Confirmed with Google.')).toBeVisible();

    const newEmail = profile.email.replace('e2e-', 'e2e-new-');
    const email = section(page, 'Email');
    await email.getByLabel('Email', { exact: true }).fill(newEmail);
    await email.getByRole('button', { name: 'Save email' }).click();
    await expect(toast(page, 'Email saved.')).toBeVisible();
    await expect(page.getByTestId('account-email')).toHaveText(newEmail);

    const password = `pw-${profile.sub}-set`;
    const set = section(page, 'Set a password');
    await set.getByLabel('New password', { exact: true }).fill(password);
    await set.getByLabel('New password again', { exact: true }).fill(password);
    await set.getByRole('button', { name: 'Change password' }).click();
    await expect(toast(page, 'Password changed. Your other devices are logged out.')).toBeVisible();
    // The account has a password now: the form asks for it.
    await expect(section(page, 'Password').getByLabel('Current password')).toBeVisible();
    await expect(section(page, 'Set a password')).toHaveCount(0);

    await logout(page);
    await login(page, { name: profile.name, email: newEmail, password });
    await expectHomeWithoutGame(page);
});

test('confirming with a Google account that is not linked is refused and changes nothing', async ({ page }) => {
    const other = newGoogleProfile();
    await googleSignIn(page, other);
    await logout(page);
    const profile = newGoogleProfile();
    await googleSignIn(page, profile);
    await openAccount(page);

    await confirmWithGoogle(page, 'Email', other);
    await expect(toast(page, 'That Google account is not linked to this account.')).toBeVisible();
    await expect(page.getByTestId('account-email')).toHaveText(profile.email);

    await expectEmailNeedsConfirmation(page, profile);
});

/** The email draft "Confirm with Google" keeps in this tab's sessionStorage (google.ts), or null. */
function emailDraft(page: Page): Promise<string | null> {
    return page.evaluate(() => sessionStorage.getItem('footy-email-draft'));
}

test('a Google-only account keeps the typed email through "Confirm with Google" and then saves it', async ({ page }) => {
    const profile = newGoogleProfile();
    await googleSignIn(page, profile);
    await openAccount(page);

    const newEmail = profile.email.replace('e2e-', 'e2e-draft-');
    const email = section(page, 'Email');
    await email.getByLabel('Email', { exact: true }).fill(newEmail);
    await email.getByRole('button', { name: 'Save email' }).click();
    await expect(email.getByTestId('field-error')).toHaveText('Confirm with Google first.');
    // A password typed before the round trip is not kept.
    const typedPassword = `pw-${profile.sub}-typed`;
    const set = section(page, 'Set a password');
    await set.getByLabel('New password', { exact: true }).fill(typedPassword);
    await set.getByLabel('New password again', { exact: true }).fill(typedPassword);

    expectSignedInPrompt(await confirmWithGoogle(page, 'Email', profile));
    await expect(toast(page, 'Confirmed with Google.')).toBeVisible();
    await expect(email.getByLabel('Email', { exact: true })).toHaveValue(newEmail);
    await expect(set.getByLabel('New password', { exact: true })).toHaveValue('');
    await expect(set.getByLabel('New password again', { exact: true })).toHaveValue('');
    expect(await emailDraft(page), 'the draft after the return').toBeNull();
    expect(await page.evaluate(() => JSON.stringify(sessionStorage)), 'sessionStorage').not.toContain(typedPassword);

    await email.getByRole('button', { name: 'Save email' }).click();
    await expect(toast(page, 'Email saved.')).toBeVisible();
    await expect(page.getByTestId('account-email')).toHaveText(newEmail);
    await page.reload();
    await expect(page.getByTestId('account-email')).toHaveText(newEmail);
});

test('cancelling "Confirm with Google" shows the cancel, drops the typed email and changes nothing', async ({ page }) => {
    const profile = newGoogleProfile();
    await googleSignIn(page, profile);
    await openAccount(page);

    const email = section(page, 'Email');
    await email.getByLabel('Email', { exact: true }).fill(profile.email.replace('e2e-', 'e2e-cancel-'));
    await stubGoogle(page, profile);
    await email.getByRole('link', { name: 'Confirm with Google' }).click();
    await answerGoogle(page, 'Cancel');
    await expect(page).toHaveURL(/\/account$/);
    await expect(toast(page, 'Google confirmation was cancelled.')).toBeVisible();
    await expect(email.getByLabel('Email', { exact: true })).toHaveValue(profile.email);
    expect(await emailDraft(page), 'the draft after the return').toBeNull();

    await expectEmailNeedsConfirmation(page, profile);
});

test('a Google-only account confirms with Google and deletes itself; the same Google account then starts afresh', async ({ page }) => {
    const profile = newGoogleProfile();
    await googleSignIn(page, profile);
    await openAccount(page);
    const renamed = `Old ${profile.name.slice(-6)}`;
    await section(page, 'Name').getByLabel('Your name').fill(renamed);
    await section(page, 'Name').getByRole('button', { name: 'Save name' }).click();
    await expect(page.getByTestId('account-name')).toHaveText(renamed);

    await confirmWithGoogle(page, 'Delete account', profile);
    await expect(toast(page, 'Confirmed with Google.')).toBeVisible();
    await section(page, 'Delete account').getByRole('button', { name: 'Delete account' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Delete account' }).click();
    await expect(page).toHaveURL(/\/login/);
    await expect(toast(page, 'Your account is deleted.')).toBeVisible();

    await googleSignIn(page, profile);
    await page.goto('/account');
    await expect(page.getByTestId('account-name')).toHaveText(profile.name);
    await expect(page.getByTestId('account-email')).toHaveText(profile.email);
});

test('with Google sign-in off, a Google-only account is not offered the Google confirmation', async ({ page }) => {
    await googleSignIn(page, newGoogleProfile());
    await withoutGoogle(page);
    await page.goto('/account');
    await expect(page.getByRole('heading', { name: 'Account', level: 1 })).toBeVisible();

    await expect(page.getByRole('link', { name: 'Confirm with Google' })).toHaveCount(0);
    await expect(page.getByTestId('google-off')).toHaveText(
        'Changing the email or password and deleting the account need a Google confirmation, and Google sign-in is off right now.',
    );
    await expect(section(page, 'Name').getByRole('button', { name: 'Save name' })).toBeVisible();
    await expect(section(page, 'Other devices').getByRole('button', { name: 'Log out other devices' })).toBeVisible();
    await expect(section(page, 'Google')).toHaveCount(0);
});

// Linking Google to a password account (issue #38): a guest Google sign-in never links by email, so a password
// player links Google from the Account page: the current password, then the stubbed Google round trip.

/** Fills the current password in the Google section and clicks "Link Google". */
async function linkGoogle(page: Page, password: string): Promise<void> {
    const google = section(page, 'Google');
    await google.getByLabel('Current password').fill(password);
    await google.getByRole('button', { name: 'Link Google' }).click();
}

test('a password account links Google with its current password, then logs in with Google', async ({ page }) => {
    const player = await register(page);
    await openAccount(page);
    const google = section(page, 'Google');
    await expect(google.getByRole('button', { name: 'Link Google' })).toBeVisible();
    await expect(google.getByText('Linked to Google.')).toHaveCount(0);

    await linkGoogle(page, 'not-my-password');
    await expect(google.getByTestId('field-error')).toHaveText(/password is incorrect/i);
    await expect(page).toHaveURL(/\/account$/);

    const profile = newGoogleProfile({ email: player.email });
    const stub = await stubGoogle(page, profile);
    await linkGoogle(page, player.password);
    await answerGoogle(page);
    await expect(page).toHaveURL(/\/account$/);
    await expect(toast(page, 'Google is linked. You can now log in with Google.')).toBeVisible();
    expectSignedInPrompt(stub);
    await expect(google.getByText('Linked to Google.')).toBeVisible();
    await expect(google.getByRole('button', { name: 'Link Google' })).toHaveCount(0);
    await expect(google.getByLabel('Current password')).toHaveCount(0);

    await logout(page);
    await googleSignIn(page, profile);
    await page.goto('/account');
    await expect(page.getByTestId('account-name')).toHaveText(player.name);
    await expect(page.getByTestId('account-email')).toHaveText(player.email);
    await expect(section(page, 'Google').getByText('Linked to Google.')).toBeVisible();
});

test('linking a Google account that belongs to another player is refused, and the account stays unlinked', async ({ page }) => {
    const other = newGoogleProfile();
    await googleSignIn(page, other);
    await logout(page);
    const player = await register(page);
    await openAccount(page);

    await stubGoogle(page, other);
    await linkGoogle(page, player.password);
    await answerGoogle(page);
    await expect(page).toHaveURL(/\/account$/);
    await expect(toast(page, 'That Google account is already linked to another account.')).toBeVisible();
    await expect(section(page, 'Google').getByRole('button', { name: 'Link Google' })).toBeVisible();
    await expect(section(page, 'Google').getByText('Linked to Google.')).toHaveCount(0);
});

test('cancelling on Google while linking shows the link cancel, and the account stays unlinked', async ({ page }) => {
    const player = await register(page);
    await openAccount(page);

    await stubGoogle(page, newGoogleProfile({ email: player.email }));
    await linkGoogle(page, player.password);
    await answerGoogle(page, 'Cancel');
    await expect(page).toHaveURL(/\/account$/);
    await expect(toast(page, 'Linking Google was cancelled.')).toBeVisible();
    await expect(section(page, 'Google').getByRole('button', { name: 'Link Google' })).toBeVisible();
    await expect(section(page, 'Google').getByText('Linked to Google.')).toHaveCount(0);
});

test('a link whose Google round trip fails shows the link failure, and the account stays unlinked', async ({ page }) => {
    const player = await register(page);
    await openAccount(page);

    // A wrong OAuth state: the callback can't read the Google account.
    await stubGoogle(page, newGoogleProfile({ email: player.email }), { state: 'not-the-state' });
    await linkGoogle(page, player.password);
    await answerGoogle(page);
    await expect(page).toHaveURL(/\/account$/);
    await expect(toast(page, 'Linking Google failed. Try again.')).toBeVisible();
    await expect(section(page, 'Google').getByRole('button', { name: 'Link Google' })).toBeVisible();
    await expect(section(page, 'Google').getByText('Linked to Google.')).toHaveCount(0);
});

/** The Link Google button is ready again: no spinner, clickable. */
async function expectLinkReady(page: Page): Promise<void> {
    const button = section(page, 'Google').getByRole('button', { name: 'Link Google' });
    await expect(button).toBeVisible();
    await expect(button).not.toHaveAttribute('aria-busy', 'true');
}

/** Makes the app's /auth/google/redirect answer 204: the browser stays on the page, as at the moment it leaves. */
async function holdGoogleRedirect(page: Page): Promise<void> {
    await page.route(
        (url) => url.pathname === '/auth/google/redirect',
        (route) => route.fulfill({ status: 204 }),
    );
}

/** A `pageshow` as the browser fires it when it restores the page from the back-forward cache. */
async function restoreFromBackForwardCache(page: Page): Promise<void> {
    await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
}

test('Back from Google while linking leaves Link Google ready and the password field empty', async ({ page }) => {
    // Records whether the page came back from the back-forward cache (Playwright's Chromium runs without one).
    await page.addInitScript(() =>
        window.addEventListener('pageshow', (e) => {
            document.documentElement.dataset.pageshowPersisted = String(e.persisted);
        }),
    );
    const player = await register(page);
    await openAccount(page);

    await stubGoogle(page, newGoogleProfile({ email: player.email }));
    await linkGoogle(page, player.password);
    // Up to a minute and a bit: the redirect may wait for a slot of the Google throttle (support.ts answerGoogle).
    await expect(page).toHaveURL(/^https:\/\/accounts\.google\.com\//, { timeout: 75_000 });
    await expect(page.getByRole('heading', { name: 'Sign in with Google' })).toBeVisible();

    await page.goBack();
    await expect(page).toHaveURL(/\/account$/);
    await expectLinkReady(page);
    await expect(section(page, 'Google').getByLabel('Current password')).toHaveValue('');
    expect(await page.evaluate(() => document.documentElement.dataset.pageshowPersisted), 'restored from the cache').toBe('false');
});

test('Link Google empties the password on the way to Google, and a page restored from the back-forward cache is ready again', async ({ page }) => {
    const player = await register(page);
    await openAccount(page);
    await holdGoogleRedirect(page);

    const google = section(page, 'Google');
    const left = page.waitForRequest((r) => new URL(r.url()).pathname === '/auth/google/redirect');
    await linkGoogle(page, player.password);
    await left;
    await expect(google.getByRole('button', { name: 'Link Google' })).toHaveAttribute('aria-busy', 'true');
    await expect(google.getByLabel('Current password')).toHaveValue('');

    await restoreFromBackForwardCache(page);
    await expectLinkReady(page);
    await expect(google.getByLabel('Current password')).toHaveValue('');
});

test('a page restored from the back-forward cache after "Confirm with Google" keeps no email draft', async ({ page }) => {
    const profile = newGoogleProfile();
    await googleSignIn(page, profile);
    await openAccount(page);
    await holdGoogleRedirect(page);

    const newEmail = profile.email.replace('e2e-', 'e2e-back-');
    const email = section(page, 'Email');
    await email.getByLabel('Email', { exact: true }).fill(newEmail);
    const left = page.waitForRequest((r) => new URL(r.url()).pathname === '/auth/google/redirect');
    await email.getByRole('link', { name: 'Confirm with Google' }).click();
    await left;
    expect(await emailDraft(page), 'the draft on the way to Google').toBe(newEmail);

    await restoreFromBackForwardCache(page);
    await expect.poll(() => emailDraft(page), { message: 'the draft after the restore' }).toBeNull();
    await expect(email.getByLabel('Email', { exact: true })).toHaveValue(newEmail);
});

test('a Google-only account shows Google as linked', async ({ page }) => {
    await googleSignIn(page, newGoogleProfile());
    await openAccount(page);
    const google = section(page, 'Google');
    await expect(google.getByText('Linked to Google.')).toBeVisible();
    await expect(google.getByRole('button', { name: 'Link Google' })).toHaveCount(0);
});

test('with Google sign-in off, a password account has no Google section', async ({ page }) => {
    await register(page);
    await withoutGoogle(page);
    await page.goto('/account');
    await expect(page.getByRole('heading', { name: 'Account', level: 1 })).toBeVisible();
    await expect(section(page, 'Password').getByLabel('Current password')).toBeVisible();
    await expect(section(page, 'Google')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Link Google' })).toHaveCount(0);
});

test('on a phone every control of the Account page is at least 48 px high and nothing scrolls sideways', async ({ page }, info) => {
    test.skip(info.project.name !== 'mobile', 'the mobile project (Pixel 7) only; layout.spec.ts covers the other viewports');
    await stubApi(page, signedInStubs());
    await page.goto('/account');
    await expect(page.getByRole('heading', { name: 'Account', level: 1 })).toBeVisible();
    await expect(page.getByTestId('loading')).toHaveCount(0);
    await expect(section(page, 'Google').getByRole('button', { name: 'Link Google' })).toBeVisible();

    const small = await page.evaluate(() => {
        const found: string[] = [];
        for (const el of document.querySelectorAll<HTMLElement>('button, a[href], input')) {
            const style = getComputedStyle(el);
            if (style.display === 'none' || style.visibility === 'hidden') continue;
            const box = el.getBoundingClientRect();
            if (box.width === 0 || box.height === 0) continue;
            if (box.height < 48) found.push(`${el.tagName.toLowerCase()} "${el.getAttribute('aria-label') ?? el.textContent?.trim().slice(0, 30)}" ${Math.round(box.height)}px`);
        }
        return found;
    });
    expect(small, 'controls under 48 px high').toEqual([]);

    const widths = await page.evaluate(() => ({ scroll: document.documentElement.scrollWidth, inner: window.innerWidth }));
    expect(widths.scroll, 'scrollWidth').toBeLessThanOrEqual(widths.inner);
});
