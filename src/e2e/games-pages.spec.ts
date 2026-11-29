import type { Page } from '@playwright/test';
import { GAMES } from '../resources/js/stores/game';
import { expect, fixture, gamesLink, outOf, routerPush, signedInStubs, singlePlayLink, stubApi, test } from './support';

// The Games tab of issue #25: /games, a game's page (/games/:key) and its leaderboard (/games/:key/leaderboard).
// Every API call is stubbed with the fixtures in src/e2e/fixtures (single-game-stats.json, single-leaderboard.json;
// signedInStubs serves them for Quickfire). Playing a single game on the real API is single-game.spec.ts.

interface Stats {
    best: number | null;
    played: number;
    history: { id: number; score: number; max: number; finished_at: string }[];
}

interface Row {
    rank: number;
    game_id: number;
    name: string;
    score: number;
    max: number;
    is_me: boolean;
}

const STATS = fixture<Stats>('single-game-stats.json');
const BOARD = fixture<{ data: Row[] }>('single-leaderboard.json');

// The five games in play order, with the title and description the app shows (stores/game.ts GAMES, which
// components/games/registry.ts reads).
const FIVE = GAMES.filter((g) => g.key !== 'end').map((g) => ({ key: g.key, title: g.title, description: g.description ?? '' }));

/** The text of a score "x / max" inside a longer text (a row with a date or a name). */
function scoreIn(score: number, max: number): RegExp {
    return new RegExp(`(^|\\D)${score}\\s*/\\s*${max}(\\D|$)`);
}

async function open(page: Page, path: string): Promise<string[]> {
    const unexpected = await stubApi(page, signedInStubs());
    await page.goto(path);
    await expect(page.getByTestId('loading')).toHaveCount(0);
    return unexpected;
}

test.describe('/games', () => {
    test('lists the five games with their titles, descriptions and a Play link, in play order', async ({ page }) => {
        const unexpected = await open(page, '/games');

        expect(FIVE.map((g) => g.key)).toEqual(['longest_word', 'connections', 'quickfire', 'steps', 'associations']);
        for (const g of FIVE) {
            await expect(page.getByText(g.title, { exact: true }).first(), g.title).toBeVisible();
            await expect(page.getByText(g.description, { exact: true }), `${g.title} description`).toBeVisible();
            await expect(singlePlayLink(page, g.key), `${g.title} Play link`).toHaveCount(1);
            await expect(singlePlayLink(page, g.key), `${g.title} Play link`).toBeVisible();
        }
        const order = await page
            .locator('a[href^="/games/"][href$="/play"]')
            .evaluateAll((els) => els.map((e) => (e.getAttribute('href') ?? '').split('/')[2]));
        expect(order, 'Play links in play order').toEqual(FIVE.map((g) => g.key));
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('the Games nav entry leads there from Home', async ({ page }) => {
        const unexpected = await open(page, '/');
        await gamesLink(page).click();
        await expect(page).toHaveURL(/\/games$/);
        await expect(singlePlayLink(page, 'quickfire')).toBeVisible();
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });
});

test.describe('/games/quickfire', () => {
    test('shows the best and one row per finished single play, newest first, with its score', async ({ page }) => {
        const unexpected = await open(page, '/games/quickfire');

        await expect(page.getByTestId('single-best')).toContainText(String(STATS.best));
        const rows = page.getByTestId('single-history-row');
        await expect(rows).toHaveCount(STATS.history.length);
        for (const [i, h] of STATS.history.entries()) {
            await expect(rows.nth(i), `history row ${i + 1}`).toContainText(scoreIn(h.score, h.max));
        }
        // From here the game starts, and its leaderboard is one tap away.
        await expect(singlePlayLink(page, 'quickfire').first()).toBeVisible();
        await expect(page.locator('a[href="/games/quickfire/leaderboard"]').first()).toBeVisible();
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });
});

test.describe('/games/quickfire/leaderboard', () => {
    test('shows the game’s heading, every row with its score out of the game’s max, and "You" on the caller’s row', async ({ page }) => {
        const unexpected = await open(page, '/games/quickfire/leaderboard');
        const title = FIVE.find((g) => g.key === 'quickfire')!.title;

        await expect(page.getByRole('heading', { name: `${title} leaderboard` })).toBeVisible();
        const rows = page.getByTestId('leaderboard-row');
        await expect(rows).toHaveCount(BOARD.data.length);
        await expect(rows.first().getByTestId('leaderboard-score')).toHaveText(outOf(BOARD.data[0].score, 100));

        const me = BOARD.data.find((r) => r.is_me)!;
        await expect(page.getByTestId('you-chip')).toHaveCount(1);
        const mine = rows.filter({ hasText: me.name });
        await expect(mine.getByTestId('you-chip')).toHaveText('You');
        await expect(mine.getByTestId('leaderboard-score')).toHaveText(outOf(me.score, 100));
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });
});

test.describe('an unknown game', () => {
    for (const path of ['/games/nope', '/games/nope/leaderboard', '/games/nope/play']) {
        test(`${path} goes to /games`, async ({ page }) => {
            const unexpected = await stubApi(page, signedInStubs());
            await page.goto(path);
            await expect(page).toHaveURL(/\/games$/);
            await expect(singlePlayLink(page, 'quickfire')).toBeVisible();
            expect(unexpected, 'API calls the test did not stub').toEqual([]);
        });
    }

    // Only :key changes, so the route stays the same one: a per-route beforeEnter guard does not run on this push.
    test('a push from a known game to an unknown one on the same route goes to /games', async ({ page }) => {
        const unexpected = await open(page, '/games/quickfire');
        await expect(page.getByTestId('single-best')).toBeVisible();

        await routerPush(page, '/games/bogus');
        await expect(page).toHaveURL(/\/games$/);
        await expect(singlePlayLink(page, 'quickfire')).toBeVisible();
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });
});

const GAMES_PATHS = ['/games', '/games/quickfire', '/games/quickfire/leaderboard'];

for (const v of [
    { name: 'bottom bar', viewport: { width: 390, height: 844 }, hasTouch: true },
    { name: 'rail', viewport: { width: 1280, height: 800 }, hasTouch: false },
]) {
    test.describe(`the Games nav entry in the ${v.name} (${v.viewport.width}x${v.viewport.height})`, () => {
        test.use({ viewport: v.viewport, hasTouch: v.hasTouch });

        test('is marked as the page you are on under /games, and no other entry is', async ({ page }) => {
            const unexpected = await stubApi(page, signedInStubs());
            const nav = page.getByTestId('app-nav');
            for (const path of GAMES_PATHS) {
                await page.goto(path);
                await expect(page.getByTestId('loading')).toHaveCount(0);
                await expect(nav, path).toBeVisible();
                await expect(gamesLink(nav), path).toHaveAttribute('href', '/games');
                await expect(gamesLink(nav), path).toHaveAttribute('aria-current', 'page');
                for (const other of ['Home', 'Leaderboard', 'My games']) {
                    const link = nav.getByRole('link', { name: other, exact: true });
                    await expect(link, `${other} on ${path}`).not.toHaveAttribute('aria-current', 'page');
                }
            }
            expect(unexpected, 'API calls the test did not stub').toEqual([]);
        });
    });
}
