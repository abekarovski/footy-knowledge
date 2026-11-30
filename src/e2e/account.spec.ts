import type { Browser, Page } from '@playwright/test';
import {
    expect,
    expectHomeWithoutGame,
    kickOff,
    login,
    logout,
    newPlayer,
    playerId,
    playPerfectGame,
    register,
    signedInStubs,
    stubApi,
    test,
    type Player,
} from './support';

// The Account page of issue #23 (pages/Account.vue, pages/account/AccountField.vue): change the name, email and
// password, log out other devices, delete the account. Real API, one new player per test (the per-user throttles
// reset with it); the mobile check at the end is stubbed.

/** One section of the page by its heading ("Name", "Email", "Password", "Other devices", "Sound", "Delete account"). */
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
    const onLogin = () => /\/login/.test(page2.url());
    const leaderboard = page2.getByTestId('app-nav').getByRole('link', { name: 'Leaderboard' });
    if (!onLogin()) {
        await Promise.race([page2.waitForURL(/\/login/), leaderboard.waitFor({ state: 'visible' })]);
    }
    if (!onLogin()) {
        try {
            await leaderboard.click();
        } catch (error) {
            // The event can send the tab away between the check and the click; any other failure is real.
            if (!onLogin()) throw error;
        }
    }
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

test('a name of 21 characters is refused under the field, with no toast', async ({ page }) => {
    const player = await register(page);
    await openAccount(page);

    const name = section(page, 'Name');
    const input = name.getByLabel('Your name');
    await input.fill('A'.repeat(21));
    const save = name.getByRole('button', { name: 'Save name' });
    await save.click();

    await expect(name.getByTestId('field-error')).toContainText('20 characters');
    await expect(input).toHaveAttribute('aria-invalid', 'true');
    await expect(input).toHaveAccessibleDescription(/20 characters/);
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
    await expect(dialog).toContainText('Delete your account? Your games and scores are deleted with it. This cannot be undone.');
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

test('on a phone every control of the Account page is at least 48 px high and nothing scrolls sideways', async ({ page }, info) => {
    test.skip(info.project.name !== 'mobile', 'the mobile project (Pixel 7) only; layout.spec.ts covers the other viewports');
    await stubApi(page, signedInStubs());
    await page.goto('/account');
    await expect(page.getByRole('heading', { name: 'Account', level: 1 })).toBeVisible();
    await expect(page.getByTestId('loading')).toHaveCount(0);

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
