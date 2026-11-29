import type { Page } from '@playwright/test';
import { expect, fixture, GUEST, kickOff, login, logout, myGamesPages, outOf, register, signedInStubs, stubApi, tab, test } from './support';

// Leaderboard, My games, Log in, Register, the app shell and refused moves for issue #13 stage 2. Pages the API
// feeds are stubbed with fixtures from src/e2e/fixtures (the real API's shapes); the auth and toast tests use a real
// account, because the server's own refusals are what they check.

interface Row {
    rank: number;
    game_id: number;
    name: string;
    score: number;
    max: number;
    finished_at: string;
    is_me: boolean;
}

test.describe('Leaderboard', () => {
    test('a podium for the top three, rows for the rest, every entry with its score', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await page.goto('/leaderboard');

        await expect(page.getByRole('heading', { name: 'Leaderboard' })).toBeVisible();
        await expect(page.getByTestId('podium-place')).toHaveCount(3);
        await expect(page.getByTestId('podium-place')).toContainText([/Mira Stojanovska/, /Sam Keeper/, /Jonas Berg/]);
        // Podium and rows are all leaderboard-row entries: seven in the fixture.
        const rows = page.getByTestId('leaderboard-row');
        await expect(rows).toHaveCount(7);
        await expect(rows.first().getByTestId('leaderboard-score')).toHaveText(outOf(182, 194));
        await expect(rows.last()).toContainText('Kofi Mensah');
        await expect(rows.last().getByTestId('leaderboard-score')).toHaveText(outOf(97, 194));
        await expect(page.getByTestId('loading')).toHaveCount(0);
    });

    test('"You" marks the caller on the podium', async ({ page }) => {
        // In the fixture the caller (Sam Keeper) is rank 2.
        await stubApi(page, signedInStubs());
        await page.goto('/leaderboard');

        await expect(page.getByTestId('you-chip')).toHaveCount(1);
        await expect(page.getByTestId('you-chip')).toHaveText('You');
        await expect(page.getByTestId('leaderboard-row').filter({ hasText: 'Sam Keeper' }).getByTestId('you-chip')).toBeVisible();
        await expect(page.getByTestId('podium-place').filter({ hasText: 'Sam Keeper' }).getByTestId('you-chip')).toBeVisible();
    });

    test('"You" marks the caller on a row below the podium, and only there', async ({ page }) => {
        const board = fixture<{ data: Row[] }>('leaderboard.json');
        for (const r of board.data) r.is_me = r.rank === 5;
        await stubApi(page, signedInStubs({ 'GET /api/leaderboard': { json: board } }));
        await page.goto('/leaderboard');

        await expect(page.getByTestId('leaderboard-row')).toHaveCount(7);
        await expect(page.getByTestId('you-chip')).toHaveCount(1);
        await expect(page.getByTestId('leaderboard-row').filter({ hasText: 'Tom Ridley' }).getByTestId('you-chip')).toHaveText('You');
        await expect(page.getByTestId('podium-place').getByTestId('you-chip')).toHaveCount(0);
    });

    test('fewer than three entries still list every entry', async ({ page }) => {
        const board = fixture<{ data: Row[] }>('leaderboard.json');
        board.data = board.data.slice(0, 2);
        await stubApi(page, signedInStubs({ 'GET /api/leaderboard': { json: board } }));
        await page.goto('/leaderboard');

        await expect(page.getByTestId('leaderboard-row')).toHaveCount(2);
        await expect(page.getByTestId('leaderboard-row').first()).toContainText('Mira Stojanovska');
        // The podium shows the ranks there are, so two places and no rows below.
        await expect(page.getByTestId('podium-place')).toHaveCount(2);
    });

    test('an empty board says so', async ({ page }) => {
        await stubApi(page, signedInStubs({ 'GET /api/leaderboard': { json: { data: [] } } }));
        await page.goto('/leaderboard');

        await expect(page.getByText('No finished games yet. Be the first.')).toBeVisible();
        await expect(page.getByTestId('leaderboard-row')).toHaveCount(0);
        await expect(page.getByTestId('podium-place')).toHaveCount(0);
        await expect(page.getByTestId('app-nav')).toBeVisible();
    });

    test('a skeleton shows while it loads, never the text "Loading…"', async ({ page }) => {
        await stubApi(page, signedInStubs({ 'GET /api/leaderboard': { json: fixture('leaderboard.json'), delay: 1500 } }));
        await page.goto('/leaderboard');

        await expect(page.getByTestId('loading')).toBeVisible();
        await expect(page.getByText('Loading…')).toHaveCount(0);
        await expect(page.getByTestId('podium-place')).toHaveCount(3);
        await expect(page.getByTestId('loading')).toHaveCount(0);
    });

    test.describe('a failed read', () => {
        test.use({ allowProblems: [{ method: 'GET', path: '/api/leaderboard', status: 500 }] });

        test('shows the retry screen, and "Try again" loads the board', async ({ page }) => {
            const stubs = signedInStubs({ 'GET /api/leaderboard': { status: 500, json: { message: 'Server Error' } } });
            await stubApi(page, stubs);
            await page.goto('/leaderboard');

            await expect(page.getByText('Something went wrong')).toBeVisible();
            await expect(page.getByTestId('leaderboard-row')).toHaveCount(0);

            stubs['GET /api/leaderboard'] = { json: fixture('leaderboard.json') };
            await page.getByRole('button', { name: 'Try again' }).click();
            await expect(page.getByTestId('leaderboard-row')).toHaveCount(7);
            await expect(page.getByText('Something went wrong')).toHaveCount(0);
        });
    });
});

test.describe('My games', () => {
    test('ten cards a page, five round bars on each, and no table', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await page.goto('/history');

        await expect(page.getByRole('heading', { name: 'My games' })).toBeVisible();
        const cards = page.getByTestId('game-card');
        await expect(cards).toHaveCount(10);
        for (const card of await cards.all()) {
            await expect(card.getByTestId('round-bar')).toHaveCount(5);
        }
        await expect(cards.first().getByTestId('game-score')).toHaveText(outOf(164, 194));
        // The bars are decoration; the scores they show are readable as text, one per game.
        await expect(cards.first()).toContainText(/Longest Word: 20 of \d+/);
        await expect(cards.first()).toContainText(/Quickfire: 90 of \d+/);
        await expect(page.getByRole('table')).toHaveCount(0);
        await expect(page.locator('table')).toHaveCount(0);
        await expect(page.getByTestId('loading')).toHaveCount(0);
    });

    test('the pager moves between the pages', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await page.goto('/history');

        const cards = page.getByTestId('game-card');
        await expect(cards).toHaveCount(10);
        await expect(page.getByRole('button', { name: 'Newer' })).toBeDisabled();

        await page.getByRole('button', { name: 'Older' }).click();
        await expect(cards).toHaveCount(2);
        await expect(cards.first().getByTestId('game-score')).toHaveText(outOf(116, 194));
        await expect(cards.first().getByTestId('round-bar')).toHaveCount(5);
        await expect(page.getByRole('button', { name: 'Older' })).toBeDisabled();

        await page.getByRole('button', { name: 'Newer' }).click();
        await expect(cards).toHaveCount(10);
        await expect(cards.first().getByTestId('game-score')).toHaveText(outOf(164, 194));
    });

    test('a single page has no pager', async ({ page }) => {
        await stubApi(page, signedInStubs({ 'GET /api/me/games': { json: fixture('my-games.json') } }));
        await page.goto('/history');

        await expect(page.getByTestId('game-card')).toHaveCount(3);
        await expect(page.getByTestId('game-card').first().getByTestId('round-bar')).toHaveCount(5);
        await expect(page.getByRole('button', { name: 'Older' })).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Newer' })).toHaveCount(0);
    });

    test('no finished game says so', async ({ page }) => {
        const none = { ...fixture<object>('my-games.json'), data: [], total: 0, from: null, to: null };
        await stubApi(page, signedInStubs({ 'GET /api/me/games': { json: none } }));
        await page.goto('/history');

        await expect(page.getByText('No finished games yet.')).toBeVisible();
        await expect(page.getByTestId('game-card')).toHaveCount(0);
        await expect(page.getByTestId('app-nav')).toBeVisible();
    });

    test('a skeleton shows while it loads, never the text "Loading…"', async ({ page }) => {
        await stubApi(page, signedInStubs({ 'GET /api/me/games': async (r) => ({ ...myGamesPages(r), delay: 1500 }) }));
        await page.goto('/history');

        await expect(page.getByTestId('loading')).toBeVisible();
        await expect(page.getByText('Loading…')).toHaveCount(0);
        await expect(page.getByTestId('game-card')).toHaveCount(10);
        await expect(page.getByTestId('loading')).toHaveCount(0);
    });

    test.describe('a failed read', () => {
        test.use({ allowProblems: [{ method: 'GET', path: '/api/me/games', status: 500 }] });

        test('shows the retry screen, and "Try again" loads the games', async ({ page }) => {
            const stubs = signedInStubs({ 'GET /api/me/games': { status: 500, json: { message: 'Server Error' } } });
            await stubApi(page, stubs);
            await page.goto('/history');

            await expect(page.getByText('Something went wrong')).toBeVisible();
            await expect(page.getByTestId('game-card')).toHaveCount(0);

            stubs['GET /api/me/games'] = myGamesPages;
            await page.getByRole('button', { name: 'Try again' }).click();
            await expect(page.getByTestId('game-card')).toHaveCount(10);
            await expect(page.getByText('Something went wrong')).toHaveCount(0);
        });
    });
});

test.describe('Log in and Register', () => {
    test('"Show password" switches the password field between hidden and shown', async ({ page }) => {
        await stubApi(page, { 'GET /api/auth/me': GUEST });
        await page.goto('/login');

        const password = page.getByLabel('Password', { exact: true });
        const toggle = page.getByRole('button', { name: 'Show password' });
        await expect(password).toHaveAttribute('type', 'password');
        await expect(toggle).toHaveAttribute('aria-pressed', 'false');

        await toggle.click();
        await expect(password).toHaveAttribute('type', 'text');
        await expect(toggle).toHaveAttribute('aria-pressed', 'true');

        await toggle.click();
        await expect(password).toHaveAttribute('type', 'password');
        await expect(toggle).toHaveAttribute('aria-pressed', 'false');
    });

    test('on Register one toggle shows and hides both password fields together', async ({ page }) => {
        await stubApi(page, { 'GET /api/auth/me': GUEST });
        await page.goto('/register');

        const password = page.getByLabel('Password', { exact: true });
        const again = page.getByLabel('Password again');
        const toggle = page.getByRole('button', { name: 'Show password' });
        await expect(toggle).toHaveCount(1);
        await expect(password).toHaveAttribute('type', 'password');
        await expect(again).toHaveAttribute('type', 'password');

        await toggle.click();
        await expect(password).toHaveAttribute('type', 'text');
        await expect(again).toHaveAttribute('type', 'text');
        await expect(toggle).toHaveAttribute('aria-pressed', 'true');

        await toggle.click();
        await expect(password).toHaveAttribute('type', 'password');
        await expect(again).toHaveAttribute('type', 'password');
    });

    test('Register shows each refusal next to its field, and the form-level alert stays', async ({ page }) => {
        const player = await register(page);
        await logout(page);

        // A taken email and passwords that do not match: two fields refused.
        await page.goto('/register');
        await page.getByLabel('Your name').fill('Someone');
        const email = page.getByLabel('Email');
        const password = page.getByLabel('Password', { exact: true });
        await email.fill(player.email);
        await password.fill('password-one');
        await page.getByLabel('Password again').fill('password-two');
        await page.getByRole('button', { name: 'Create account' }).click();

        await expect(page.getByRole('alert')).toBeVisible();
        const errors = page.getByTestId('field-error');
        await expect(errors).toHaveCount(2);
        await expect(email).toHaveAttribute('aria-invalid', 'true');
        await expect(email).toHaveAccessibleDescription(/taken/i);
        await expect(password).toHaveAttribute('aria-invalid', 'true');
        await expect(password).toHaveAccessibleDescription(/confirmation/i);
        await expect(page.getByLabel('Your name')).not.toHaveAttribute('aria-invalid', 'true');
        await expect(page).toHaveURL(/\/register$/);
    });

    test('Log in shows a wrong password next to the email field', async ({ page }) => {
        const player = await register(page);
        await logout(page);

        await login(page, { ...player, password: 'not-the-password' });

        await expect(page.getByRole('alert')).toBeVisible();
        await expect(page.getByTestId('field-error')).toHaveCount(1);
        const email = page.getByLabel('Email');
        await expect(email).toHaveAttribute('aria-invalid', 'true');
        await expect(email).toHaveAccessibleDescription(/credentials/i);
        await expect(page).toHaveURL(/\/login$/);
    });
});

test.describe('the app shell', () => {
    test('no page has a <details> menu', async ({ page }) => {
        await stubApi(page, signedInStubs());
        for (const path of ['/', '/leaderboard', '/history', '/account', '/play']) {
            await page.goto(path);
            await expect(page.getByTestId('loading')).toHaveCount(0);
            await expect(page.locator('details'), `${path} has a <details>`).toHaveCount(0);
            // The match reads the stats and the leaderboard once its game shows: let them finish before the stubs change.
            await page.waitForLoadState('networkidle');
        }

        await stubApi(page, { 'GET /api/auth/me': GUEST });
        for (const path of ['/login', '/register']) {
            await page.goto(path);
            await expect(page.getByRole('heading', { level: 2 }).first()).toBeVisible();
            await expect(page.locator('details'), `${path} has a <details>`).toHaveCount(0);
        }
    });

    test('the main nav has Home, Leaderboard, My games and Account', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await page.goto('/leaderboard');

        const nav = page.getByTestId('app-nav');
        await expect(nav).toBeVisible();
        await expect(nav.getByRole('link', { name: 'Home' })).toHaveAttribute('href', '/');
        await expect(nav.getByRole('link', { name: 'Leaderboard' })).toHaveAttribute('href', '/leaderboard');
        await expect(nav.getByRole('link', { name: 'My games' })).toHaveAttribute('href', '/history');
        await expect(nav.getByRole('link', { name: 'Account' })).toHaveAttribute('href', '/account');
    });

    test('Account shows the player and logs out', async ({ page }) => {
        const player = await register(page);

        await page.getByTestId('app-nav').getByRole('link', { name: 'Account' }).click();
        await expect(page).toHaveURL(/\/account$/);
        await expect(page.getByTestId('account-name')).toHaveText(player.name);
        await expect(page.getByTestId('account-email')).toHaveText(player.email);
        await page.getByRole('button', { name: 'Log out', exact: true }).click();
        await expect(page).toHaveURL(/\/login/);
    });
});

test.describe('a refused move', () => {
    test('a 409 shows a toast with the API’s message', async ({ page }) => {
        await register(page);
        await kickOff(page);
        await tab(page, 'Connections');

        const message = 'This round is already finished.';
        await page.route('**/connections/match', (route) => route.fulfill({ status: 409, json: { message } }));

        await pickAnyPair(page);

        const toast = page.getByRole('status').filter({ hasText: message });
        await expect(toast).toBeVisible();
        await expect(toast.getByText(message)).toBeVisible();
    });

    test('a 422 shows a toast with the API’s message', async ({ page }) => {
        await register(page);
        await kickOff(page);
        await tab(page, 'Connections');

        const message = 'That item is not on the board.';
        await page.route('**/connections/match', (route) =>
            route.fulfill({ status: 422, json: { message, errors: { left_id: [message] } } }),
        );

        await pickAnyPair(page);

        await expect(page.getByRole('status').filter({ hasText: message })).toBeVisible();
    });
});

/** Taps the first item on the left, then the first on the right: the request the test stubbed. */
async function pickAnyPair(page: Page): Promise<void> {
    await page.getByTestId('connections-left').getByRole('button').first().click();
    await page.getByTestId('connections-right').getByRole('button').first().click();
}
