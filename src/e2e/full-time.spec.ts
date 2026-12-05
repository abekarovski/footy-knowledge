import type { Page } from '@playwright/test';
import { currentRound, expect, fixture, kickOff, outOf, register, signedInStubs, status, stubApi, test } from './support';

// The Full Time component of issue #13 (stage 3, components/games/full-time/FullTime.vue): what is specific to it.
// The match shell around it (rail, ScoreBug, dock, the confirm) is match.spec.ts; the sequence itself (roll, staggered
// bars, a tap that skips it, confetti) runs only right after a game finishes, with motion on, which needs the motion
// project's own spec. Both projects here run with reduced motion, so Full Time shows its end state at once.

interface PlayedGame {
    total: number;
    max: number;
    rounds: Record<string, { score: number; max: number }>;
}

// finished-game-played.json: a finished game with a score in every round (118 of 190), as it loads (no sequence).
const PLAYED = fixture<PlayedGame>('finished-game-played.json');

// The play order of the five rounds, their rail titles, the token of their kit colour and their key in the API.
const ROUNDS = [
    { key: 'longest_word', title: 'Longest Word', token: '--kit-longest-word' },
    { key: 'connections', title: 'Connections', token: '--kit-connections' },
    { key: 'quickfire', title: 'Quickfire', token: '--kit-quickfire' },
    { key: 'steps', title: 'Step by Step', token: '--kit-steps' },
    { key: 'associations', title: 'Associations', token: '--kit-associations' },
];

/** The colour a design token resolves to, as the browser computes it (rgb(...)). */
async function tokenColour(page: Page, token: string): Promise<string> {
    return page.evaluate((name) => {
        const probe = document.createElement('span');
        probe.style.color = `var(${name})`;
        document.body.append(probe);
        const colour = getComputedStyle(probe).color;
        probe.remove();
        return colour;
    }, token);
}

/** Opens the finished game of the fixture on /play and its Full Time tab; every /api call but the stubbed ones fails. */
async function openFinishedGame(page: Page): Promise<string[]> {
    const unexpected = await stubApi(page, signedInStubs({ 'GET /api/games/current': { json: PLAYED } }));
    await page.goto('/play');
    await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
    await expect(page.getByTestId('final-score')).toBeVisible();
    return unexpected;
}

test.describe('Full Time of a finished game that just loads', () => {
    test('heading, final score, the table for assistive tech and Play again are all there at once', async ({ page }) => {
        const unexpected = await openFinishedGame(page);

        // The name is the account's (fixtures/me.json).
        await expect(page.getByRole('heading', { name: 'Sam Keeper, your final score' })).toBeVisible();
        await expect(page.getByTestId('final-score')).toHaveText(outOf(PLAYED.total, PLAYED.max));
        await expect(page.getByRole('button', { name: 'Play again', exact: true })).toBeEnabled();

        const table = page.getByRole('table');
        await expect(table).toHaveCount(1);
        const rows = table.getByRole('row');
        await expect(rows).toHaveCount(7);
        await expect(rows.nth(0).locator('th, td')).toHaveText(['Game', 'Points', 'Max']);
        for (const [i, r] of ROUNDS.entries()) {
            const round = PLAYED.rounds[r.key];
            await expect(rows.nth(i + 1).locator('th, td')).toHaveText([r.title, String(round.score), String(round.max)]);
        }
        await expect(rows.nth(6).locator('th, td')).toHaveText(['Total', String(PLAYED.total), String(PLAYED.max)]);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('one bar per round, in play order, in its kit colour, filled to its share of the maximum', async ({ page }) => {
        const unexpected = await openFinishedGame(page);

        const bars = page.getByTestId('round-bar');
        await expect(bars).toHaveCount(5);
        for (const [i, r] of ROUNDS.entries()) {
            const bar = bars.nth(i);
            const colour = await tokenColour(page, r.token);
            const share = PLAYED.rounds[r.key].score / PLAYED.rounds[r.key].max;
            await expect(bar, `${r.title} bar colour`).toHaveCSS('background-color', colour);
            // The bar is full width, scaled by transform: the matrix's x scale is the score over the maximum.
            const scale = await bar.evaluate((el) => new DOMMatrix(getComputedStyle(el).transform).a);
            expect(scale, `${r.title} bar scaleX`).toBeCloseTo(share, 2);
        }
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('no confetti: no canvas and no confetti chunk', async ({ page }) => {
        const requested: string[] = [];
        page.on('request', (r) => requested.push(new URL(r.url()).pathname));
        const unexpected = await openFinishedGame(page);
        await expect(page.getByTestId('final-score')).toHaveText(outOf(PLAYED.total, PLAYED.max));
        // Give a late effect a moment to show itself.
        await page.waitForTimeout(500);

        await expect(page.locator('canvas')).toHaveCount(0);
        expect(
            requested.filter((p) => /confetti/.test(p)),
            'confetti chunk requests',
        ).toEqual([]);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('the Full Time tab of the rail shows the final total in its pip', async ({ page }) => {
        const unexpected = await openFinishedGame(page);

        // getByRole leaves out the rail CSS hides (the phone rail or the desktop list), so this is the one on screen.
        const fullTime = page.getByRole('tab', { name: 'Full Time', exact: true });
        await expect(fullTime).toHaveAttribute('data-done', 'true');
        await expect(fullTime.getByTestId('pip-score')).toHaveText(String(PLAYED.total));
        await expect(fullTime).toHaveAccessibleDescription(`${PLAYED.total} points`);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('a game in progress shows no total in the Full Time pip', async ({ page }) => {
        const unexpected = await stubApi(page, signedInStubs());
        await page.goto('/play');
        const fullTime = page.getByRole('tab', { name: 'Full Time', exact: true });
        await expect(fullTime).toBeVisible();
        await expect(fullTime).toHaveAttribute('data-done', 'false');
        await expect(fullTime.getByTestId('pip-score')).toHaveCount(0);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    for (const { width, height } of [
        { width: 320, height: 740 },
        { width: 360, height: 640 },
        { width: 390, height: 844 },
    ]) {
        test(`no horizontal overflow at ${width}x${height}, and Play again is one line, at least 48px tall`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            const unexpected = await openFinishedGame(page);
            const again = page.getByRole('button', { name: 'Play again', exact: true });
            await expect(again).toBeEnabled();
            await page.evaluate(() => document.fonts.ready);

            // Neither the page nor anything that holds the button (the stage scrolls on its own) is wider than its box.
            const overflow = await again.evaluate((button) => {
                const wider: string[] = [];
                for (let el = button.parentElement; el; el = el.parentElement) {
                    if (el.scrollWidth > el.clientWidth) wider.push(`${el.tagName} ${el.className}: ${el.scrollWidth - el.clientWidth}px`);
                }
                return wider;
            });
            expect(overflow, 'horizontal overflow').toEqual([]);

            // The lines of the button's text: a Range over the text node has one box for each line it takes.
            const lines = await again.evaluate((button) => {
                const walker = document.createTreeWalker(button, NodeFilter.SHOW_TEXT);
                for (let node = walker.nextNode(); node; node = walker.nextNode()) {
                    if (!node.textContent?.trim()) continue;
                    const range = document.createRange();
                    range.selectNodeContents(node);
                    return range.getClientRects().length;
                }
                return 0;
            });
            expect(lines, 'lines of the button text').toBe(1);

            const box = await again.boundingBox();
            expect(box, 'Play again box').not.toBeNull();
            expect(box!.height).toBeGreaterThanOrEqual(48);
            expect(box!.x).toBeGreaterThanOrEqual(0);
            expect(box!.x + box!.width).toBeLessThanOrEqual(width);
            expect(unexpected, 'API calls the test did not stub').toEqual([]);
        });
    }
});

test('Play again works from the first frame of a game that was just finished', async ({ page }) => {
    await register(page);
    await kickOff(page);

    await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
    await page.getByRole('button', { name: 'Finish game' }).click();
    const again = page.getByRole('button', { name: 'Play again', exact: true });
    await again.waitFor();
    expect(await again.isEnabled(), 'Play again on its first frame').toBe(true);

    await again.click();
    await expect(page.getByTestId('final-score')).toHaveCount(0);
    await expect(currentRound(page, 'Longest Word')).toBeVisible();
    await expect(status(page)).toHaveText('Pick the letters');
});
