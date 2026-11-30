import type { Page } from '@playwright/test';
import { expect, fixture, GUEST, gameWithRoundsDone, outOf, signedInNoGameStubs, signedInStubs, stubApi, test, type Stubs } from './support';

// Screenshot baselines for issue #13, chromium project only (the mobile project leaves out @visual). Every /api/**
// call is stubbed with the fixtures below and the clock is frozen, so a screenshot depends on the code alone.
// Baselines: `--update-snapshots --grep @visual` in the e2e container, once a screen is done. The stage 2 and 3 tests are
// written and fail until the pages exist. The stage 4 boards are fresh rounds (current-game.json) except Longest Word,
// which is in its play phase (longest-word-play.json, recorded from the real API).
// stubApi (support.ts) answers /api/auth/me with the signed-in fixture and every other call 500 unless a test stubs it.

const VIEWPORTS = [
    { width: 390, height: 844 },
    { width: 1280, height: 800 },
];

const visual = { tag: '@visual' };

// Stubbed answers a test reads: a game part-way through (two rounds done) for Home.
const MIDWAY = gameWithRoundsDone({ longest_word: 14, connections: 18 });

/** The frozen clock every screenshot starts from. */
const FROZEN_AT = new Date('2026-01-15T20:00:00Z');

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
            /** Stubs the API, opens the screen, waits for `ready`, settles, checks no overflow and takes the shot. */
            async function shoot(page: Page, name: string, stubs: Stubs, path: string, ready: () => Promise<void>): Promise<void> {
                const unexpected = await stubApi(page, stubs);
                await page.clock.install({ time: FROZEN_AT });
                await page.goto(path);
                await ready();
                await expect(page.getByTestId('loading')).toHaveCount(0);
                await settle(page);

                const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
                expect(overflow, 'horizontal overflow in px').toBeLessThanOrEqual(0);

                await expect(page).toHaveScreenshot(`${name}-${v.width}x${v.height}.png`, {
                    fullPage: true,
                    animations: 'disabled',
                    caret: 'hide',
                });
                expect(unexpected, 'API calls the test did not stub').toEqual([]);
            }

            test('Log in', async ({ page }) => {
                await shoot(page, 'login', { 'GET /api/auth/me': GUEST }, '/login', () =>
                    expect(page.getByRole('heading', { name: 'Log in' })).toBeVisible(),
                );
            });

            test('Register', async ({ page }) => {
                await shoot(page, 'register', { 'GET /api/auth/me': GUEST }, '/register', () =>
                    expect(page.getByRole('heading', { name: 'Create an account' })).toBeVisible(),
                );
            });

            test('Home with a game in progress', async ({ page }) => {
                await shoot(page, 'home-continue', signedInStubs({ 'GET /api/games/current': { json: MIDWAY } }), '/', () =>
                    expect(page.getByRole('link', { name: 'Continue match' })).toBeVisible(),
                );
            });

            test('Home without a game', async ({ page }) => {
                await shoot(page, 'home-kick-off', signedInNoGameStubs(), '/', () =>
                    expect(page.getByRole('link', { name: 'Kick off' })).toBeVisible(),
                );
            });

            test('Leaderboard', async ({ page }) => {
                await shoot(page, 'leaderboard', signedInStubs(), '/leaderboard', () =>
                    expect(page.getByTestId('podium-place')).toHaveCount(3),
                );
            });

            test('My games', async ({ page }) => {
                await shoot(page, 'my-games', signedInStubs(), '/history', () => expect(page.getByTestId('game-card')).toHaveCount(10));
            });

            test('Account', async ({ page }) => {
                // The Google section shows once GET /api/account/google answers (stubbed: not linked); the Live
                // connection row shows Connected once the fake socket (stubApi) is up.
                await shoot(page, 'account', signedInStubs(), '/account', async () => {
                    await expect(page.getByRole('heading', { name: 'Account', level: 1 })).toBeVisible();
                    await expect(page.getByRole('button', { name: 'Link Google' })).toBeVisible();
                    await expect(page.getByTestId('live-state')).toHaveText('Connected');
                });
            });

            test('confirm sheet', async ({ page }) => {
                await shoot(page, 'confirm-sheet', signedInStubs({ 'GET /api/games/current': { json: MIDWAY } }), '/', async () => {
                    await page.getByRole('button', { name: 'New game' }).click();
                    await expect(page.getByRole('dialog')).toContainText('Start a new game?');
                    await expect(page.getByRole('dialog').getByRole('button', { name: 'Start over' })).toBeVisible();
                });
            });

            test.describe('retry screen', () => {
                test.use({ allowProblems: [{ method: 'GET', path: '/api/leaderboard', status: 500 }] });

                test('retry screen', async ({ page }) => {
                    await shoot(
                        page,
                        'retry',
                        signedInNoGameStubs({ 'GET /api/leaderboard': { status: 500, json: { message: 'Server Error' } } }),
                        '/',
                        async () => {
                            await expect(page.getByText('Something went wrong')).toBeVisible();
                            await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible();
                        },
                    );
                });
            });
        });

        test.describe('stage 3', () => {
            test('Full Time', async ({ page }) => {
                // A finished game that was played (a score in every round, 118 of 194), opened on /play and then
                // Full Time. Reduced motion (the project's) shows the end state at once; the clock is frozen.
                const played = fixture<{ total: number; max: number }>('finished-game-played.json');
                const unexpected = await stubApi(page, signedInStubs({ 'GET /api/games/current': { json: played } }));
                await page.clock.install({ time: FROZEN_AT });
                await page.goto('/play');
                await expect(page.getByRole('tab', { name: 'Full Time', exact: true })).toBeVisible();
                await expect(page.getByTestId('stage')).toBeVisible();
                await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
                await expect(page.getByTestId('final-score')).toHaveText(outOf(played.total, played.max));
                await expect(page.getByRole('button', { name: 'Play again with new letters' })).toBeEnabled();
                await expect(page.getByTestId('loading')).toHaveCount(0);
                await settle(page);

                const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
                expect(overflow, 'horizontal overflow in px').toBeLessThanOrEqual(0);

                await expect(page).toHaveScreenshot(`full-time-${v.width}x${v.height}.png`, {
                    fullPage: true,
                    animations: 'disabled',
                    caret: 'hide',
                });
                expect(unexpected, 'API calls the test did not stub').toEqual([]);
            });
        });

        test.describe('stage 4', () => {
            type RoundKey = 'longest_word' | 'connections' | 'quickfire' | 'steps' | 'associations';
            const ROUNDS: RoundKey[] = ['longest_word', 'connections', 'quickfire', 'steps', 'associations'];

            /**
             * Opens /play on `round` of `game` and takes the board's shot. The round is the stored tab (footy-tab) and
             * every round's intro counts as seen (footy-intro-<id>), so the board is on the stage from the first
             * paint, whatever the motion setting. The clock is installed at FROZEN_AT and then fixed there: Date.now
             * never moves while timers still run, so Longest Word's clock (server time = Date.now + the game's offset)
             * reads the recorded `play_ends_at - now` on every run.
             */
            async function shootBoard(page: Page, name: string, game: { id: number }, round: RoundKey, ready: () => Promise<void>): Promise<void> {
                const unexpected = await stubApi(page, signedInStubs({ 'GET /api/games/current': { json: game } }));
                await page.addInitScript(
                    ({ id, tab, rounds }) => {
                        localStorage.setItem('footy-tab', tab);
                        localStorage.setItem(`footy-intro-${id}`, JSON.stringify(rounds));
                    },
                    { id: game.id, tab: round, rounds: ROUNDS },
                );
                await page.clock.install({ time: FROZEN_AT });
                await page.clock.setFixedTime(FROZEN_AT);
                await page.goto('/play');
                await expect(page.getByTestId('stage')).toBeVisible();
                await ready();
                await expect(page.getByTestId('loading')).toHaveCount(0);
                await settle(page);

                const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
                expect(overflow, 'horizontal overflow in px').toBeLessThanOrEqual(0);

                await expect(page).toHaveScreenshot(`${name}-${v.width}x${v.height}.png`, {
                    fullPage: true,
                    animations: 'disabled',
                    caret: 'hide',
                });
                expect(unexpected, 'API calls the test did not stub').toEqual([]);
            }

            /** A fresh game (current-game.json): every round unplayed, nothing opened or answered. */
            const fresh = () =>
                fixture<{
                    id: number;
                    rounds: {
                        connections: { view: { title: string; remaining: number } };
                        quickfire: { view: { question: string; count: number } };
                        steps: { view: { clues: string[]; worth: number } };
                    };
                }>('current-game.json');

            test('Longest Word board', async ({ page }) => {
                // The play phase, recorded 3.8 s after Stop: all 12 letters have landed and 59.2 s are left, which
                // the fixed clock keeps (the ring shows 60). The rack, the empty word slots and "Your word" show.
                const game = fixture<{ id: number; rounds: { longest_word: { view: { bag: string[] } } } }>('longest-word-play.json');
                await shootBoard(page, 'longest-word', game, 'longest_word', async () => {
                    await expect(page.getByRole('tab', { name: 'Longest Word', exact: true, selected: true })).toBeVisible();
                    await expect(page.getByTestId('status-head')).toHaveText('Make your word');
                    await expect(page.getByRole('button', { name: /^Letter [A-Z]$/ })).toHaveText(game.rounds.longest_word.view.bag);
                    await expect(page.getByLabel('Your word')).toBeVisible();
                });
            });

            test('Connections board', async ({ page }) => {
                const game = fresh();
                const view = game.rounds.connections.view;
                await shootBoard(page, 'connections', game, 'connections', async () => {
                    await expect(page.getByRole('tab', { name: 'Connections', exact: true, selected: true })).toBeVisible();
                    await expect(page.getByTestId('connections-title')).toHaveText(view.title);
                    await expect(page.getByTestId('status-head')).toHaveText(`${view.remaining} left to link`);
                });
            });

            test('Quickfire board', async ({ page }) => {
                const game = fresh();
                const view = game.rounds.quickfire.view;
                await shootBoard(page, 'quickfire', game, 'quickfire', async () => {
                    await expect(page.getByRole('tab', { name: 'Quickfire', exact: true, selected: true })).toBeVisible();
                    await expect(page.getByTestId('question-text')).toHaveText(view.question);
                    await expect(page.getByTestId('status-head')).toHaveText(`Question 1 of ${view.count}`);
                });
            });

            test('Step by Step board', async ({ page }) => {
                const game = fresh();
                const view = game.rounds.steps.view;
                await shootBoard(page, 'step-by-step', game, 'steps', async () => {
                    await expect(page.getByRole('tab', { name: 'Step by Step', exact: true, selected: true })).toBeVisible();
                    await expect(page.getByTestId('clue')).toHaveText(view.clues);
                    await expect(page.getByTestId('status-head')).toHaveText(`Step 1 · worth ${view.worth}`);
                });
            });

            test('Associations board', async ({ page }) => {
                await shootBoard(page, 'associations', fresh(), 'associations', async () => {
                    await expect(page.getByRole('tab', { name: 'Associations', exact: true, selected: true })).toBeVisible();
                    await expect(page.getByRole('button', { name: 'Open field A1' })).toBeVisible();
                    await expect(page.getByRole('button', { name: 'Final answer' })).toBeVisible();
                    await expect(page.getByTestId('status-head')).toHaveText('0 points so far');
                });
            });
        });
    });
}
