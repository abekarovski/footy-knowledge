import type { Page } from '@playwright/test';
import {
    currentRound,
    expect,
    fixture,
    gameWithRoundsDone,
    kickOff,
    outOf,
    register,
    signedInNoGameStubs,
    signedInStubs,
    stubApi,
    test,
} from './support';

// Home (/) for issue #13 stage 2. Every API call is stubbed with fixtures from src/e2e/fixtures (the real API's
// shapes), so each test names the exact answers Home gets. The real flow (register, Kick off, Continue match after a
// login) is in auth.spec.ts; "the game Home shows" below runs on the real API.

const NEW_GAME_QUESTION = 'Start a new game? Your score will be cleared and new letters drawn.';
const FINISH_NOW = 'Finish the game now? Anything you haven’t played scores nothing.';

async function openHome(page: Page): Promise<void> {
    await page.goto('/');
    await expect(page.getByTestId('loading')).toHaveCount(0);
}

test.describe('with no game in progress', () => {
    test('"Kick off" leads to the match, and there is no "New game"', async ({ page }) => {
        await stubApi(page, signedInNoGameStubs());
        await openHome(page);

        const kickOff = page.getByRole('link', { name: 'Kick off' });
        await expect(kickOff).toBeVisible();
        await expect(kickOff).toHaveAttribute('href', '/play');
        await expect(page.getByRole('link', { name: 'Continue match' })).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'New game' })).toHaveCount(0);
        await expect(page.getByTestId('home-rounds-done')).toHaveCount(0);
        await expect(page.getByTestId('home-score')).toHaveCount(0);
    });
});

test.describe('with a game in progress', () => {
    test('"Continue match" shows the rounds done and the score', async ({ page }) => {
        // Longest Word and Connections are done: 14 + 18 points.
        await stubApi(page, signedInStubs({ 'GET /api/games/current': { json: gameWithRoundsDone({ longest_word: 14, connections: 18 }) } }));
        await openHome(page);

        const resume = page.getByRole('link', { name: 'Continue match' });
        await expect(resume).toBeVisible();
        await expect(resume).toHaveAttribute('href', '/play');
        await expect(page.getByTestId('home-rounds-done')).toHaveText(/^\s*2 of 5 rounds\s*$/);
        await expect(page.getByTestId('home-score')).toHaveText(outOf(32, 194));
        await expect(page.getByRole('link', { name: 'Kick off' })).toHaveCount(0);
    });

    test('a game with no round done shows 0 of 5 rounds and 0 / 194', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await openHome(page);

        await expect(page.getByTestId('home-rounds-done')).toHaveText(/^\s*0 of 5 rounds\s*$/);
        await expect(page.getByTestId('home-score')).toHaveText(outOf(0, 194));
    });

    test('"New game" opens the confirm; Cancel keeps the game, "Start over" starts a new one at /play', async ({ page }) => {
        const unexpected = await stubApi(
            page,
            signedInStubs({ 'POST /api/games': { status: 201, json: { ...fixture<object>('current-game.json'), id: 99 } } }),
        );
        await openHome(page);

        await page.getByRole('button', { name: 'New game' }).click();
        const dialog = page.getByRole('dialog');
        await expect(dialog).toContainText(NEW_GAME_QUESTION);
        await expect(dialog.getByRole('button', { name: 'Start over' })).toBeVisible();
        await dialog.getByRole('button', { name: 'Cancel' }).click();
        await expect(dialog).toBeHidden();
        await expect(page).toHaveURL(/\/$/);

        await page.getByRole('button', { name: 'New game' }).click();
        const started = page.waitForRequest((r) => r.method() === 'POST' && new URL(r.url()).pathname === '/api/games');
        await page.getByRole('dialog').getByRole('button', { name: 'Start over' }).click();
        await started;
        await expect(page).toHaveURL(/\/play$/);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });
});

/** The Home link the match page shows (the HUD's on a phone, the app rail's on a wide screen): a client-side navigation. */
function homeLink(page: Page) {
    return page.getByRole('link', { name: 'Home', exact: true }).filter({ visible: true }).first();
}

// "Continue match" opens the game Home shows. The match keeps the game it last showed in memory (Pinia), so a game
// started elsewhere, or a session that ended, must not leave an old game for /play to open: on a finished game's
// Full Time, "Play again with new letters" would end the game in progress unasked.
test.describe('the game Home shows is the game /play opens', () => {
    test('after a new game was started in another tab, "Continue match" opens it, not the finished game', async ({ page }) => {
        await register(page);
        await kickOff(page);
        await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
        await expect(page.getByRole('dialog')).toContainText(FINISH_NOW);
        await page.getByRole('button', { name: 'Finish game' }).click();
        await expect(page.getByTestId('final-score')).toBeVisible();

        // A second tab of the same browser (same session) kicks off a new game.
        const other = await page.context().newPage();
        await other.goto('/');
        await kickOff(other);
        await other.close();

        // Back in the first tab, Full Time of the finished game is still on screen; Home is a client-side navigation.
        await homeLink(page).click();
        await expect(page).toHaveURL(/\/$/);
        await expect(page.getByTestId('home-rounds-done')).toHaveText(/^\s*0 of 5 rounds\s*$/);
        await page.getByRole('link', { name: 'Continue match' }).click();

        await expect(page).toHaveURL(/\/play$/);
        await expect(currentRound(page, 'Longest Word')).toBeVisible();
        await expect(page.getByTestId('final-score')).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Play again with new letters' })).toHaveCount(0);
    });

    test('a session that ends (401) forgets the game: after logging in again, /play reads the game from the server', async ({ page }) => {
        const player = await register(page);
        await kickOff(page);

        // Home's read of the leaderboard finds the session ended (once): the app goes to the login page.
        let ended = false;
        await page.route('**/api/leaderboard', async (route) => {
            if (ended) return route.fallback();
            ended = true;
            await route.fulfill({ status: 401, json: { message: 'Unauthenticated.' } });
        });
        await homeLink(page).click();
        await expect(page).toHaveURL(/\/login/);

        // Log in again on that page (no reload: the app keeps what it had in memory).
        await page.getByLabel('Email').fill(player.email);
        await page.getByLabel('Password', { exact: true }).fill(player.password);
        await page.getByRole('button', { name: 'Log in' }).click();
        await expect(page).toHaveURL(/\/$/);
        await expect(page.getByRole('link', { name: 'Continue match' })).toBeVisible();
        await expect(page.getByTestId('loading')).toHaveCount(0);

        const read = page.waitForRequest((r) => r.method() === 'GET' && new URL(r.url()).pathname === '/api/games/current', { timeout: 10_000 });
        await page.getByRole('link', { name: 'Continue match' }).click();
        await read;
        await expect(page).toHaveURL(/\/play$/);
        await expect(currentRound(page, 'Longest Word')).toBeVisible();
        await expect(page.getByTestId('final-score')).toHaveCount(0);
    });
});

/** The tops of the line boxes a word (or the whole text) of the element's text takes; one entry per line. */
function lineTops(page: Page, testIdOrSelector: string, word?: string): Promise<number[]> {
    return page.locator(testIdOrSelector).evaluate((el, w) => {
        const range = document.createRange();
        const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
        const tops = new Set<number>();
        let all = '';
        const texts: Text[] = [];
        while (walker.nextNode()) texts.push(walker.currentNode as Text);
        for (const t of texts) all += t.data;
        const start = w ? all.indexOf(w) : 0;
        const end = w ? start + w.length : all.length;
        if (start < 0) throw new Error(`"${w}" is not in "${all}"`);
        let at = 0;
        for (const t of texts) {
            const from = Math.max(start, at) - at;
            const to = Math.min(end, at + t.data.length) - at;
            if (from < to) {
                range.setStart(t, from);
                range.setEnd(t, to);
                for (const r of range.getClientRects()) if (r.width > 0) tops.add(Math.round(r.top));
            }
            at += t.data.length;
        }
        return [...tops];
    }, word);
}

test.describe('the hero fits its words', () => {
    test('"New game" stays on one line next to "Continue match" at 1280 x 800', async ({ page }) => {
        await page.setViewportSize({ width: 1280, height: 800 });
        await stubApi(page, signedInStubs());
        await openHome(page);
        await expect(page.getByRole('button', { name: 'New game' })).toBeVisible();

        expect(await lineTops(page, '.home-new'), 'lines of "New game"').toHaveLength(1);
        expect(await lineTops(page, '.home-cta'), 'lines of "Continue match"').toHaveLength(1);
    });

    for (const width of [360, 390]) {
        test(`"kick-off?" is never split at its hyphen at ${width} px`, async ({ page }) => {
            await page.setViewportSize({ width, height: 800 });
            await stubApi(page, signedInNoGameStubs());
            await openHome(page);
            await expect(page.getByText('Ready for kick-off?')).toBeVisible();

            expect(await lineTops(page, '.home-title', 'kick-off?'), 'lines of "kick-off?"').toHaveLength(1);
            const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
            expect(overflow, 'horizontal overflow in px').toBeLessThanOrEqual(0);
        });
    }
});

test.describe('the lists and the stats', () => {
    test('the last five results, newest first', async ({ page }) => {
        // The stubbed page holds ten games; Home shows the first five.
        await stubApi(page, signedInStubs());
        await openHome(page);

        const recent = page.getByTestId('home-recent').getByTestId('recent-result');
        await expect(recent).toHaveCount(5);
        await expect(recent).toContainText([/164\s*\/\s*194/, /100\s*\/\s*194/, /86\s*\/\s*194/, /105\s*\/\s*194/, /72\s*\/\s*194/]);
        // Each result carries its date (Nov 28 is the newest game's).
        await expect(recent.first()).toContainText(/28/);
    });

    test('the top three of the leaderboard, the caller marked "You"', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await openHome(page);

        const top = page.getByTestId('home-top').getByTestId('top-row');
        await expect(top).toHaveCount(3);
        await expect(top).toContainText([/Mira Stojanovska/, /Sam Keeper/, /Jonas Berg/]);
        await expect(top).toContainText([/182/, /164/, /151/]);
        // Sam Keeper (rank 2) is the caller in the fixture: only that row has the chip.
        await expect(page.getByTestId('home-top').getByText('You', { exact: true })).toHaveCount(1);
        await expect(top.nth(1).getByText('You', { exact: true })).toBeVisible();
    });

    test('the stats strip shows games played, best and average', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await openHome(page);

        await expect(page.getByTestId('home-stats').getByTestId('stat-played')).toContainText('12');
        await expect(page.getByTestId('home-stats').getByTestId('stat-best')).toContainText('164');
        await expect(page.getByTestId('home-stats').getByTestId('stat-average')).toContainText('96.5');
    });

    test('a player with no finished game sees "-" for best and average, and short texts instead of lists', async ({ page }) => {
        const emptyPage = { ...fixture<object>('my-games.json'), data: [], total: 0, from: null, to: null };
        await stubApi(
            page,
            signedInNoGameStubs({
                'GET /api/me/games': { json: emptyPage },
                'GET /api/me/stats': { json: { played: 0, best: null, average: null } },
                'GET /api/leaderboard': { json: { data: [] } },
            }),
        );
        await openHome(page);

        await expect(page.getByTestId('stat-played')).toContainText('0');
        await expect(page.getByTestId('stat-best')).toContainText('-');
        await expect(page.getByTestId('stat-average')).toContainText('-');
        await expect(page.getByTestId('recent-result')).toHaveCount(0);
        await expect(page.getByTestId('top-row')).toHaveCount(0);
        await expect(page.getByTestId('home-recent')).toContainText('No finished games yet.');
        await expect(page.getByTestId('home-top')).toContainText('No scores yet.');
    });
});

test.describe('loading and failing', () => {
    test('a skeleton shows while Home loads, never the text "Loading…"', async ({ page }) => {
        await stubApi(page, signedInStubs({ 'GET /api/games/current': { json: fixture('current-game.json'), delay: 1500 } }));
        await page.goto('/');

        await expect(page.getByTestId('loading')).toBeVisible();
        await expect(page.getByText('Loading…')).toHaveCount(0);
        await expect(page.getByRole('link', { name: 'Continue match' })).toBeVisible();
        await expect(page.getByTestId('loading')).toHaveCount(0);
        await expect(page.getByText('Loading…')).toHaveCount(0);
    });

    test.describe('a failed read', () => {
        test.use({ allowProblems: [{ method: 'GET', path: '/api/leaderboard', status: 500 }] });

        test('shows the retry screen, and "Try again" loads Home', async ({ page }) => {
            const stubs = signedInNoGameStubs({ 'GET /api/leaderboard': { status: 500, json: { message: 'Server Error' } } });
            await stubApi(page, stubs);
            await page.goto('/');

            await expect(page.getByText('Something went wrong')).toBeVisible();
            await expect(page.getByTestId('loading')).toHaveCount(0);
            await expect(page.getByRole('link', { name: 'Kick off' })).toHaveCount(0);

            stubs['GET /api/leaderboard'] = { json: fixture('leaderboard.json') };
            await page.getByRole('button', { name: 'Try again' }).click();

            await expect(page.getByRole('link', { name: 'Kick off' })).toBeVisible();
            await expect(page.getByText('Something went wrong')).toHaveCount(0);
            await expect(page.getByTestId('top-row')).toHaveCount(3);
        });
    });
});
