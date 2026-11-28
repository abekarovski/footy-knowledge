import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import type { Page } from '@playwright/test';
import { expect, test } from './support';

// Screenshot baselines for issue #13, chromium project only (the mobile project leaves out @visual). Every /api/**
// call is stubbed with the fixtures below and the clock is frozen, so a screenshot depends on the code alone.
// Baselines: `--update-snapshots --grep @visual` in the e2e container, once a screen is done. Every test is fixme
// until its stage un-fixmes it, sees it fail, then builds what makes it pass.

/** A stubbed API response, recorded from the real API (src/e2e/fixtures). Fixtures carry no unrevealed answer. */
function fixture(name: string): unknown {
    return JSON.parse(readFileSync(fileURLToPath(new URL(`./fixtures/${name}`, import.meta.url)), 'utf8'));
}

// Loaded when the file is collected, so a missing or broken fixture fails at once. The tests stub /api/** with them.
const API = {
    me: fixture('me.json'),
    noGame: fixture('no-game.json'),
    currentGame: fixture('current-game.json'),
    finishedGame: fixture('finished-game.json'),
    leaderboard: fixture('leaderboard.json'),
    myGames: fixture('my-games.json'),
};

const VIEWPORTS = [
    { width: 390, height: 844 },
    { width: 1280, height: 800 },
];

const visual = { tag: '@visual' };

/** The frozen clock every screenshot starts from. */
const FROZEN_AT = new Date('2026-01-15T20:00:00Z');

/**
 * Stubs the API for a screenshot: `/api/auth/me` answers the signed-in fixture (the router asks it before any page
 * opens), every other /api/** call answers 500 and is listed, so a page that fetches without the test knowing fails.
 * Returns the list of unexpected requests.
 */
async function stubApi(page: Page): Promise<string[]> {
    const unexpected: string[] = [];
    await page.route('**/api/**', async (route) => {
        const request = route.request();
        const path = new URL(request.url()).pathname;
        if (request.method() === 'GET' && path === '/api/auth/me') {
            await route.fulfill({ json: API.me });
            return;
        }
        unexpected.push(`${request.method()} ${path}`);
        await route.fulfill({ status: 500, json: { message: 'Not stubbed in this visual test.' } });
    });
    return unexpected;
}

/** Waits until the webfonts are loaded and the page has painted twice, so no text swaps in after the shot. */
async function settle(page: Page): Promise<void> {
    await page.evaluate(() => document.fonts.ready.then(() => undefined));
    await page.evaluate(() => new Promise<void>((done) => requestAnimationFrame(() => requestAnimationFrame(() => done()))));
}

for (const v of VIEWPORTS) {
    test.describe(`${v.width}x${v.height}`, visual, () => {
        test.use({ viewport: v, hasTouch: v.width < 768 });

        test.describe('stage 1', () => {
            test('/dev/kit (full page)', async ({ page }) => {
                // /dev/kit makes no API call besides the router's guest check, so the whole API is stubbed, not
                // fixtured: anything else requested fails the test. Nothing on the page runs by itself (the
                // demos start on a tap); the Tile "pending" pulse loops forever, which toHaveScreenshot's
                // animations: 'disabled' resets to its first frame.
                const unexpected = await stubApi(page);
                await page.clock.install({ time: FROZEN_AT });
                await page.goto('/dev/kit');

                await expect(page.getByRole('heading', { name: 'Dev kit', level: 1 })).toBeVisible();
                const sections = page.locator('main > section');
                await expect(sections.first()).toBeVisible();
                await expect(sections).toHaveCount(await page.getByRole('navigation', { name: 'Sections' }).getByRole('link').count());
                await settle(page);

                const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
                expect(overflow, 'horizontal overflow in px').toBeLessThanOrEqual(0);

                await expect(page).toHaveScreenshot(`dev-kit-${v.width}x${v.height}.png`, {
                    fullPage: true,
                    animations: 'disabled',
                    caret: 'hide',
                });
                expect(unexpected, 'API calls the test did not stub').toEqual([]);
            });
        });

        test.describe('stage 2', () => {
            test.fixme('Log in', async () => {});
            test.fixme('Register', async () => {});
            test.fixme('Home with a game in progress', async () => {});
            test.fixme('Home without a game', async () => {});
            test.fixme('Leaderboard', async () => {});
            test.fixme('My games', async () => {});
            test.fixme('confirm sheet', async () => {});
            test.fixme('retry screen', async () => {});
        });

        test.describe('stage 3', () => {
            test.fixme('Full Time', async () => {});
        });

        test.describe('stage 4', () => {
            test.fixme('Longest Word board', async () => {});
            test.fixme('Connections board', async () => {});
            test.fixme('Quickfire board', async () => {});
            test.fixme('Step by Step board', async () => {});
            test.fixme('Associations board', async () => {});
        });
    });
}
