import type { Page } from '@playwright/test';
import { expect, fixture, myGamesPages, signedInStubs, stubApi, test } from './support';

// "Your stats" on My games (#52): accuracy per game, the histogram of match scores and the percentile, read from
// GET /api/me/stats. Every call is stubbed (fixtures/me-stats.json); my-stats-live.spec.ts runs it on the real stack.

interface Stats {
    played: number;
    best: number | null;
    average: number | null;
    per_game: Record<string, { played: number; guesses: number; accepted: number; accuracy: number | null }>;
    histogram: { from: number; to: number; count: number }[];
    percentile: number | null;
}

const STATS = fixture<Stats>('me-stats.json');

const ROWS = [
    { key: 'longest_word', title: 'Longest Word', played: '12 played', accuracy: '66.7 %' },
    { key: 'connections', title: 'Connections', played: '12 played', accuracy: '62.5 %' },
    { key: 'quickfire', title: 'Quickfire', played: '15 played', accuracy: '70.0 %' },
    { key: 'steps', title: 'Step by Step', played: '12 played', accuracy: '33.3 %' },
    { key: 'associations', title: 'Associations', played: '12 played', accuracy: 'No guesses yet' },
];

/** The histogram's accessible name for these buckets. */
function histogramLabel(buckets: Stats['histogram']): string {
    return `Match scores. ${buckets.map((b) => `${b.from === b.to ? b.from : `${b.from} to ${b.to}`}: ${b.count}`).join(', ')}`;
}

/** The stats of a player who has finished nothing. */
function noStats(): Stats {
    return {
        played: 0,
        best: null,
        average: null,
        per_game: Object.fromEntries(ROWS.map((r) => [r.key, { played: 0, guesses: 0, accepted: 0, accuracy: null }])),
        histogram: STATS.histogram.map((b) => ({ ...b, count: 0 })),
        percentile: null,
    };
}

const section = (page: Page) => page.getByTestId('my-stats');

test.describe('Your stats on My games', () => {
    test('the section has its heading above the list of games', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await page.goto('/history');

        await expect(section(page)).toBeVisible();
        await expect(section(page).getByRole('heading', { name: 'Your stats', level: 2 })).toBeVisible();
        await expect(page.getByRole('region', { name: 'Your stats' })).toBeVisible();
        await expect(page.getByTestId('game-card')).toHaveCount(10);
        const stats = (await section(page).boundingBox())!;
        const first = (await page.getByTestId('game-card').first().boundingBox())!;
        expect(stats.y + stats.height, 'the stats end above the first game').toBeLessThanOrEqual(first.y);
    });

    test('one row per game in play order, with its plays and accuracy', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await page.goto('/history');

        const rows = section(page).getByRole('listitem');
        await expect(rows).toHaveCount(5);
        expect(await rows.evaluateAll((els) => els.map((e) => e.getAttribute('data-testid')))).toEqual(ROWS.map((r) => `game-stat-${r.key}`));
        for (const r of ROWS) {
            const row = page.getByTestId(`game-stat-${r.key}`);
            await expect(row).toContainText(r.title);
            await expect(row.getByTestId('game-stat-played')).toHaveText(r.played);
            await expect(row.getByTestId('game-stat-accuracy')).toHaveText(r.accuracy);
            expect((await row.boundingBox())!.height, `${r.title}: row height`).toBeGreaterThanOrEqual(48);
        }
    });

    test('the histogram is an SVG with one bar per bucket and a label that states each', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await page.goto('/history');

        await expect(section(page).getByRole('heading', { name: 'Match scores', level: 3 })).toBeVisible();
        const histogram = page.getByTestId('my-histogram');
        await expect(histogram).toBeVisible();
        expect(await histogram.evaluate((el) => el.tagName.toLowerCase())).toBe('svg');
        await expect(histogram).toHaveAttribute('role', 'img');
        const label = histogramLabel(STATS.histogram);
        for (const part of ['-50 to -1: 1', '160 to 169: 1', '190: 0']) expect(label).toContain(part);
        await expect(histogram).toHaveAttribute('aria-label', label);

        const bars = histogram.getByTestId('hist-bucket');
        await expect(bars).toHaveCount(21);
        // The fullest bucket (90 to 99, three matches) is 60 high, the others in proportion, an empty one a 1 high line.
        const heights = await bars.evaluateAll((els) => els.map((e) => Number(e.getAttribute('height'))));
        expect(heights).toEqual(STATS.histogram.map((b) => (b.count === 0 ? 1 : b.count * 20)));
        const empty = await bars.evaluateAll((els) => els.map((e) => e.classList.contains('is-empty')));
        expect(empty).toEqual(STATS.histogram.map((b) => b.count === 0));
        const box = (await histogram.boundingBox())!;
        expect(box.width).toBeGreaterThan(0);
        expect(box.height).toBeGreaterThan(0);
    });

    test('the percentile line says how many players the best match beats', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await page.goto('/history');

        await expect(page.getByTestId('my-percentile')).toHaveText('Better than 73 % of players');
    });

    test('without a percentile the line is not there', async ({ page }) => {
        await stubApi(page, signedInStubs({ 'GET /api/me/stats': { json: { ...STATS, percentile: null } } }));
        await page.goto('/history');

        await expect(section(page).getByRole('listitem')).toHaveCount(5);
        await expect(page.getByTestId('my-percentile')).toHaveCount(0);
    });

    test('a percentile of 0 still shows', async ({ page }) => {
        await stubApi(page, signedInStubs({ 'GET /api/me/stats': { json: { ...STATS, percentile: 0 } } }));
        await page.goto('/history');

        await expect(page.getByTestId('my-percentile')).toHaveText('Better than 0 % of players');
    });

    test('a player with nothing finished sees zeros and flat bars next to the empty list', async ({ page }) => {
        const none = { ...fixture<object>('my-games.json'), data: [], total: 0, from: null, to: null };
        const stats = noStats();
        await stubApi(page, signedInStubs({ 'GET /api/me/games': { json: none }, 'GET /api/me/stats': { json: stats } }));
        await page.goto('/history');

        await expect(page.getByText('No finished games yet.')).toBeVisible();
        for (const r of ROWS) {
            const row = page.getByTestId(`game-stat-${r.key}`);
            await expect(row.getByTestId('game-stat-played')).toHaveText('0 played');
            await expect(row.getByTestId('game-stat-accuracy')).toHaveText('No guesses yet');
        }
        const bars = page.getByTestId('hist-bucket');
        await expect(bars).toHaveCount(21);
        expect(await bars.evaluateAll((els) => els.map((e) => Number(e.getAttribute('height'))))).toEqual(stats.histogram.map(() => 1));
        await expect(page.getByTestId('my-histogram')).toHaveAttribute('aria-label', histogramLabel(stats.histogram));
        await expect(page.getByTestId('my-percentile')).toHaveCount(0);
    });

    test('moving between pages does not read the stats again', async ({ page }) => {
        let reads = 0;
        await stubApi(page, signedInStubs({ 'GET /api/me/stats': () => ({ json: (reads++, STATS) }) }));
        await page.goto('/history');
        await expect(section(page)).toBeVisible();

        await page.getByRole('button', { name: 'Older' }).click();
        await expect(page.getByTestId('game-card')).toHaveCount(2);
        await expect(section(page)).toBeVisible();
        await page.getByRole('button', { name: 'Newer' }).click();
        await expect(page.getByTestId('game-card')).toHaveCount(10);
        expect(reads).toBe(1);
    });

    test.describe('on a small phone (360x640)', () => {
        test.use({ viewport: { width: 360, height: 640 }, hasTouch: true });

        test('every row keeps its title and numbers on one line, and nothing is cut', async ({ page }) => {
            await stubApi(page, signedInStubs());
            await page.goto('/history');
            await expect(section(page)).toBeVisible();
            await page.evaluate(() => document.fonts.ready);

            for (const r of ROWS) {
                const parts = await page.getByTestId(`game-stat-${r.key}`).evaluate((row) =>
                    Array.from(row.querySelectorAll('span'), (el) => ({
                        text: el.textContent,
                        lines: Math.round(el.getBoundingClientRect().height / parseFloat(getComputedStyle(el).lineHeight)),
                        cut: el.scrollWidth > el.clientWidth,
                    })),
                );
                expect(parts, r.title).toEqual([r.title, r.played, r.accuracy].map((text) => ({ text, lines: 1, cut: false })));
            }
            expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(360);
        });
    });

    test.describe('a failed read of the stats', () => {
        test.use({ allowProblems: [{ method: 'GET', path: '/api/me/stats', status: 500 }] });

        test('leaves the list alone and shows no section and no error', async ({ page }) => {
            await stubApi(page, signedInStubs({ 'GET /api/me/stats': { status: 500, json: { message: 'Server Error' } } }));
            const answered = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/me/stats');
            await page.goto('/history');
            await answered;

            await expect(page.getByTestId('game-card')).toHaveCount(10);
            await expect(section(page)).toHaveCount(0);
            await expect(page.getByText('Something went wrong')).toHaveCount(0);
        });
    });

    test.describe('a failed read of the games', () => {
        test.use({ allowProblems: [{ method: 'GET', path: '/api/me/games', status: 500 }] });

        test('still shows the stats above the retry screen', async ({ page }) => {
            await stubApi(page, signedInStubs({ 'GET /api/me/games': { status: 500, json: { message: 'Server Error' } } }));
            await page.goto('/history');

            await expect(page.getByText('Something went wrong')).toBeVisible();
            await expect(section(page)).toBeVisible();
        });
    });

    test.describe('both reads failing', () => {
        // Written as [value, { option }]: Playwright reads a bare array of two as that pair.
        test.use({
            allowProblems: [
                [
                    { method: 'GET', path: '/api/me/games', status: 500 },
                    { method: 'GET', path: '/api/me/stats', status: 500 },
                ],
                { option: true },
            ],
        });

        test('"Try again" reads the games and the stats', async ({ page }) => {
            const failure = { status: 500, json: { message: 'Server Error' } };
            const stubs = signedInStubs({ 'GET /api/me/games': failure, 'GET /api/me/stats': failure });
            await stubApi(page, stubs);
            const answered = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/me/stats');
            await page.goto('/history');
            await answered;
            await expect(page.getByText('Something went wrong')).toBeVisible();
            await expect(section(page)).toHaveCount(0);

            stubs['GET /api/me/games'] = myGamesPages;
            stubs['GET /api/me/stats'] = { json: STATS };
            await page.getByRole('button', { name: 'Try again' }).click();

            await expect(page.getByTestId('game-card')).toHaveCount(10);
            await expect(section(page)).toBeVisible();
            await expect(page.getByText('Something went wrong')).toHaveCount(0);
        });
    });

    test('Home keeps its three values and has no stats section', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await page.goto('/');

        const home = page.getByTestId('home-stats');
        await expect(home.getByTestId('stat-played')).toContainText('12');
        await expect(home.getByTestId('stat-best')).toContainText('164');
        await expect(home.getByTestId('stat-average')).toContainText('96.5');
        await expect(section(page)).toHaveCount(0);
    });
});
