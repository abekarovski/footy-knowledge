import type { Page } from '@playwright/test';
import { expect, fixture, quickfireOption, signedInStubs, stubApi, tab, test, type Stub } from './support';

// Sound and haptics of issue #13 stage 5 (stores/settings.ts, fx/sound.ts, fx/haptics.ts, the Sound switch in the
// Account page, pages/Account.vue). The API is stubbed with the fixtures in src/e2e/fixtures.
// What needs a game event (a sound or a vibration after a move) comes from the match shell (useGameFx).

declare global {
    interface Window {
        __audioContexts: number;
        __vibrations: unknown[];
    }
}

/** Counts every `new AudioContext()` (and the webkit-prefixed one) on the page. */
async function countAudioContexts(page: Page): Promise<void> {
    await page.addInitScript(() => {
        window.__audioContexts = 0;
        const w = window as unknown as Record<string, unknown>;
        for (const name of ['AudioContext', 'webkitAudioContext']) {
            const Native = w[name] as (new (...a: unknown[]) => unknown) | undefined;
            if (!Native) continue;
            w[name] = class extends (Native as new (...a: unknown[]) => object) {
                constructor(...args: unknown[]) {
                    super(...args);
                    window.__audioContexts += 1;
                }
            };
        }
    });
}

/** Opens the Account page from the nav and returns its <main>. */
async function openAccount(page: Page) {
    await page.getByTestId('app-nav').getByRole('link', { name: 'Account' }).click();
    await expect(page).toHaveURL(/\/account$/);
    return page.getByRole('main');
}

const audioContexts = (page: Page) => page.evaluate(() => window.__audioContexts);

type Game = { id: number; status: string; total: number; rounds: Record<string, { score: number; completed: boolean; view: Record<string, unknown> }> };

/**
 * The fixture game with `answered` Quickfire questions answered (the first option each time, as the board's own
 * answer view: the server has moved on to the next question) at this score; `completed` ends the round, `finished`
 * the game.
 */
function quickfireAt(score: number, answered: number, opts: { completed?: boolean; finished?: boolean } = {}): Game {
    const game = fixture<Game>('current-game.json');
    const round = game.rounds.quickfire;
    const view = round.view as { question: string; options: string[] };
    round.score = score;
    round.completed = opts.completed ?? false;
    round.view = {
        ...view,
        index: answered,
        answers: Array.from({ length: answered }, () => ({ question: view.question, options: view.options, chosen: 2, correct: 2 })),
        right: Math.max(0, score / 10),
        done: opts.completed ?? false,
        ...(opts.completed ? { question: null, options: null } : {}),
    };
    game.total = score;
    if (opts.finished) game.status = 'finished';
    return game;
}

/**
 * The match with Quickfire open on a stubbed API: each POST to the Quickfire answer endpoint answers the next game of
 * `answers` (the last one again when they run out), and the finish call answers `finished`.
 */
async function openQuickfire(page: Page, answers: Game[], finished?: Game): Promise<void> {
    let n = 0;
    const answer = (): Stub => ({ json: answers[Math.min(n++, answers.length - 1)] });
    await stubApi(
        page,
        signedInStubs({
            'POST /api/games/42/quickfire/answer': answer,
            ...(finished ? { 'POST /api/games/42/finish': { json: finished } } : {}),
        }),
    );
    await page.goto('/play');
    await tab(page, 'Quickfire');
    await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText('Question 1 of 10');
}

/** Taps an answer once the board is ready for it (the previous answer's 2.2 s pause is over). */
async function answerOne(page: Page): Promise<void> {
    await expect(page.getByText('Next question coming up…')).toHaveCount(0, { timeout: 6000 });
    await quickfireOption(page, 'Lionel Messi').click();
}

async function stubVibrate(page: Page): Promise<void> {
    await page.addInitScript(() => {
        window.__vibrations = [];
        Object.defineProperty(navigator, 'vibrate', {
            configurable: true,
            value: (pattern: unknown) => {
                window.__vibrations.push(pattern);
                return true;
            },
        });
    });
}

test.describe('the Sound switch', () => {
    test('is off by default, shows its state in text and turns on and off', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await page.goto('/leaderboard');
        const account = await openAccount(page);

        const sound = account.getByRole('switch', { name: 'Sound' });
        await expect(sound).toBeVisible();
        await expect(sound).toHaveAttribute('aria-checked', 'false');
        await expect(sound).toContainText('Sound');
        await expect(sound).toContainText('Off');
        const box = await sound.boundingBox();
        expect(box?.height ?? 0, 'touch target height').toBeGreaterThanOrEqual(48);

        await sound.click();
        await expect(sound).toHaveAttribute('aria-checked', 'true');
        await expect(sound).toContainText('On');
        await expect(page, 'the page stays').toHaveURL(/\/account$/);

        await sound.click();
        await expect(sound).toHaveAttribute('aria-checked', 'false');
        await expect(sound).toContainText('Off');
    });

    test('works from the keyboard', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await page.goto('/leaderboard');
        const account = await openAccount(page);

        const sound = account.getByRole('switch', { name: 'Sound' });
        await sound.focus();
        await page.keyboard.press('Space');
        await expect(sound).toHaveAttribute('aria-checked', 'true');
        await page.keyboard.press('Enter');
        await expect(sound).toHaveAttribute('aria-checked', 'false');
    });

    test('remembers the choice after a reload, until it is turned off again', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await page.goto('/leaderboard');
        await (await openAccount(page)).getByRole('switch', { name: 'Sound' }).click();
        await expect(page.getByRole('switch', { name: 'Sound' })).toHaveAttribute('aria-checked', 'true');

        await page.reload();
        const sound = (await openAccount(page)).getByRole('switch', { name: 'Sound' });
        await expect(sound).toHaveAttribute('aria-checked', 'true');
        await expect(sound).toContainText('On');

        await sound.click();
        await expect(sound).toHaveAttribute('aria-checked', 'false');
        await page.reload();
        await expect((await openAccount(page)).getByRole('switch', { name: 'Sound' })).toHaveAttribute('aria-checked', 'false');
    });
});

test.describe('no AudioContext before a sound plays', () => {
    test('none is constructed on Home, or while the switch is toggled', async ({ page }) => {
        await countAudioContexts(page);
        await stubApi(page, signedInStubs());
        await page.goto('/');
        await expect(page.getByTestId('app-nav')).toBeVisible();
        expect(await audioContexts(page), 'after loading Home').toBe(0);

        const account = await openAccount(page);
        const sound = account.getByRole('switch', { name: 'Sound' });
        await sound.click();
        await expect(sound).toHaveAttribute('aria-checked', 'true');
        await sound.click();
        await expect(sound).toHaveAttribute('aria-checked', 'false');
        expect(await audioContexts(page), 'after toggling the switch').toBe(0);
    });

    test('none is constructed with the switch on, either, until something plays', async ({ page }) => {
        await countAudioContexts(page);
        await page.addInitScript(() => localStorage.setItem('footy-sound', 'true'));
        await stubApi(page, signedInStubs());
        await page.goto('/');
        await expect(page.getByTestId('app-nav')).toBeVisible();
        await page.getByTestId('app-nav').getByRole('link', { name: 'Leaderboard' }).click();
        await expect(page).toHaveURL(/\/leaderboard$/);
        expect(await audioContexts(page)).toBe(0);
    });

    test('with the switch off a game event constructs none; with it on, one event constructs one', async ({ page }) => {
        await countAudioContexts(page);
        await openQuickfire(page, [quickfireAt(10, 1), quickfireAt(20, 2), quickfireAt(30, 3)]);

        // Off (the default): a point is scored and no context is made.
        await answerOne(page);
        await expect(page.getByTestId('score')).toHaveText(/^\s*10\s*\/\s*190\s*$/);
        expect(await audioContexts(page), 'a point with the switch off').toBe(0);

        // On: the next point makes exactly one context, and a second event reuses it.
        await page.evaluate(() => localStorage.setItem('footy-sound', 'true'));
        await page.reload();
        await tab(page, 'Quickfire');
        await answerOne(page);
        await expect(page.getByTestId('score')).toHaveText(/^\s*20\s*\/\s*190\s*$/);
        expect(await audioContexts(page), 'after one event with the switch on').toBe(1);
        await answerOne(page);
        await expect(page.getByTestId('score')).toHaveText(/^\s*30\s*\/\s*190\s*$/);
        expect(await audioContexts(page), 'after a second event').toBe(1);
    });
});

test.describe('where the browser has no AudioContext or no vibration', () => {
    test('Home and the switch work without AudioContext', async ({ page }) => {
        await page.addInitScript(() => {
            const w = window as unknown as Record<string, unknown>;
            delete w.AudioContext;
            delete w.webkitAudioContext;
        });
        await stubApi(page, signedInStubs());
        await page.goto('/');
        await expect(page.getByTestId('app-nav')).toBeVisible();
        const sound = (await openAccount(page)).getByRole('switch', { name: 'Sound' });
        await sound.click();
        await expect(sound).toHaveAttribute('aria-checked', 'true');
    });

    test('Home and Leaderboard work with navigator.vibrate deleted', async ({ page }) => {
        await page.addInitScript(() => {
            delete (Navigator.prototype as unknown as Record<string, unknown>).vibrate;
        });
        await stubApi(page, signedInStubs());
        await page.goto('/');
        expect(await page.evaluate(() => 'vibrate' in navigator)).toBe(false);
        await page.getByTestId('app-nav').getByRole('link', { name: 'Leaderboard' }).click();
        await expect(page).toHaveURL(/\/leaderboard$/);
        await expect(page.getByTestId('app-nav')).toBeVisible();
    });

    test('with a vibrate stub nothing is called until a game event happens', async ({ page }) => {
        await page.addInitScript(() => {
            window.__vibrations = [];
            Object.defineProperty(navigator, 'vibrate', {
                configurable: true,
                value: (pattern: unknown) => {
                    window.__vibrations.push(pattern);
                    return true;
                },
            });
        });
        await stubApi(page, signedInStubs());
        await page.goto('/');
        await page.getByTestId('app-nav').getByRole('link', { name: 'Leaderboard' }).click();
        await expect(page).toHaveURL(/\/leaderboard$/);
        await (await openAccount(page)).getByRole('switch', { name: 'Sound' }).click();
        expect(await page.evaluate(() => window.__vibrations)).toEqual([]);
    });

    test('a right answer vibrates once, a wrong one in its own pattern, a finished round and the final more', async ({ page }) => {
        await stubVibrate(page);
        const finished = quickfireAt(5, 3, { completed: true, finished: true });
        await openQuickfire(page, [quickfireAt(10, 1), quickfireAt(5, 2), quickfireAt(5, 3, { completed: true })], finished);
        const vibrations = () => page.evaluate(() => window.__vibrations);
        expect(await vibrations(), 'nothing before a game event').toEqual([]);

        // fx/haptics.ts patterns: right [20], wrong [40, 60, 40], round [30, 50, 30, 50, 60], final [60 x6, 200].
        await answerOne(page);
        await expect(page.getByTestId('score')).toHaveText(/^\s*10\s*\/\s*190\s*$/);
        expect(await vibrations(), 'a right answer').toEqual([[20]]);

        await answerOne(page);
        await expect(page.getByTestId('score')).toHaveText(/^\s*5\s*\/\s*190\s*$/);
        expect(await vibrations(), 'a wrong answer').toEqual([[20], [40, 60, 40]]);

        // Score unchanged, round completed: only the round pattern.
        await answerOne(page);
        await expect.poll(vibrations, 'a finished round').toEqual([[20], [40, 60, 40], [30, 50, 30, 50, 60]]);

        // Full Time on a game with rounds open asks first; finishing it plays the final.
        await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
        await page.getByRole('button', { name: 'Finish game' }).click();
        await expect.poll(vibrations, 'the final').toEqual([[20], [40, 60, 40], [30, 50, 30, 50, 60], [60, 60, 60, 60, 60, 60, 200]]);
    });

    test('with navigator.vibrate deleted a game event raises no page error', async ({ page }) => {
        await page.addInitScript(() => {
            delete (Navigator.prototype as unknown as Record<string, unknown>).vibrate;
        });
        await openQuickfire(page, [quickfireAt(10, 1)]);
        expect(await page.evaluate(() => 'vibrate' in navigator)).toBe(false);
        await answerOne(page);
        // The page-error check of the test fixture fails the test on an uncaught error.
        await expect(page.getByTestId('score')).toHaveText(/^\s*10\s*\/\s*190\s*$/);
    });
});
