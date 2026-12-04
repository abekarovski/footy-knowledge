import type { Page, Response } from '@playwright/test';
import {
    boardLetters,
    currentRound,
    DATA,
    expect,
    GAME_KEYS,
    type GameTitle,
    gamesLink,
    kickOff,
    outOf,
    playAssociations,
    playConnections,
    playLongestWord,
    playQuickfire,
    playSteps,
    quickfireOption,
    quickfireQuestion,
    register,
    routerPush,
    type SingleGame,
    singlePlayLink,
    startSingle,
    status,
    tab,
    test,
} from './support';

// Single-game mode of issue #25 on the real API: one of the five games on its own, started from the Games tab and
// played at /games/<key>/play in the match shell with one round and Full Time. The board, rules, texts and scoring
// are the match's. Single plays stay out of Home (Kick off / Continue match, last results, stats, top three) and
// live next to a match in progress. The Games pages on a stubbed API are games-pages.spec.ts.

const FINISH_NOW = 'Finish the game now? Anything you haven’t played scores nothing.';

/** The Home link the match shell shows (the HUD's on a phone, the app rail's on a wide screen): a client-side navigation. */
function homeLink(page: Page) {
    return page.getByRole('link', { name: 'Home', exact: true }).filter({ visible: true }).first();
}

/** Home, once its reads are in. */
async function goHome(page: Page): Promise<void> {
    await homeLink(page).click();
    await expect(page).toHaveURL(/\/$/);
    await expect(page.getByTestId('loading')).toHaveCount(0);
}

/** The API's view of a single play: one round, that game's key, the game's max for the play's max. */
function expectSinglePlay(game: SingleGame, title: GameTitle): number {
    const key = GAME_KEYS[title];
    expect(game.mode).toBe('single');
    expect(Object.keys(game.rounds)).toEqual([key]);
    expect(game.max, `the max of a single ${title} play is the round's`).toBe(game.rounds[key].max);
    return game.max;
}

/** Full Time of a finished single play: the final score out of the game's max, one bar, one row in the table. */
async function expectFullTime(page: Page, title: GameTitle, total: number, max: number): Promise<void> {
    await expect(page.getByTestId('final-score')).toHaveText(outOf(total, max));
    await expect(page.getByTestId('score')).toHaveText(outOf(total, max));
    await expect(page.getByTestId('round-bar')).toHaveCount(1);
    const rows = page.getByRole('table').getByRole('row');
    await expect(rows).toHaveCount(3);
    await expect(rows.nth(1).locator('th, td')).toHaveText([title, String(total), String(max)]);
    await expect(rows.nth(2).locator('th, td')).toHaveText(['Total', String(total), String(max)]);
    await expect(page.getByRole('tab', { name: 'Full Time', exact: true })).toHaveAttribute('data-done', 'true');
}

/** Two letters of the board that make no word of the list (Longest Word's "count it" case). */
function wordOutsideTheList(letters: string[]): string {
    for (let i = 0; i < letters.length; i++) {
        for (let j = 0; j < letters.length; j++) {
            const word = `${letters[i]}${letters[j]}`;
            if (i !== j && !DATA.words.includes(word)) return word;
        }
    }
    throw new Error(`every pair of ${letters.join('')} is a listed word`);
}

test.describe('each game on its own, from the Games tab to Full Time', () => {
    test('Longest Word', async ({ page }) => {
        await register(page);
        const game = await startSingle(page, 'Longest Word');
        const max = expectSinglePlay(game, 'Longest Word');
        await expect(page.getByTestId('score')).toHaveText(outOf(0, max));

        const points = await playLongestWord(page);
        await page.getByRole('button', { name: 'See your result' }).click();
        await expectFullTime(page, 'Longest Word', points, max);
    });

    test('Connections', async ({ page }) => {
        await register(page);
        const game = await startSingle(page, 'Connections');
        const max = expectSinglePlay(game, 'Connections');

        expect(max, 'the max of eight pairs').toBe(16);

        const points = await playConnections(page);
        await page.getByRole('button', { name: 'See your result' }).click();
        await expectFullTime(page, 'Connections', points, max);
    });

    test('Quickfire', async ({ page }) => {
        test.setTimeout(180_000);
        await register(page);
        const game = await startSingle(page, 'Quickfire');
        const max = expectSinglePlay(game, 'Quickfire');

        await playQuickfire(page, (q) => q.answer);
        await expect(status(page)).toHaveText('100 points', { timeout: 15_000 });
        await expect(page.getByText('10 of 10 right.')).toBeVisible();
        await page.getByRole('button', { name: 'See your result' }).click();
        await expectFullTime(page, 'Quickfire', 100, max);
    });

    test('Step by Step', async ({ page }) => {
        await register(page);
        const game = await startSingle(page, 'Step by Step');
        const max = expectSinglePlay(game, 'Step by Step');

        const points = await playSteps(page);
        await page.getByRole('button', { name: 'See your result' }).click();
        await expectFullTime(page, 'Step by Step', points, max);
    });

    test('Associations', async ({ page }) => {
        await register(page);
        const game = await startSingle(page, 'Associations');
        const max = expectSinglePlay(game, 'Associations');

        const points = await playAssociations(page);
        await page.getByRole('button', { name: 'See your result' }).click();
        await expectFullTime(page, 'Associations', points, max);
    });
});

test('the rail of a single play has its one round and Full Time', async ({ page }) => {
    await register(page);
    await startSingle(page, 'Associations');

    await expect(page.getByRole('tablist')).toHaveCount(1);
    await expect(page.getByRole('tab')).toHaveCount(2);
    await expect(page.getByRole('tab', { name: 'Associations', exact: true })).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByRole('tab', { name: 'Full Time', exact: true })).toHaveCount(1);
    for (const other of ['Longest Word', 'Connections', 'Quickfire', 'Step by Step']) {
        await expect(page.getByRole('tab', { name: other, exact: true }), other).toHaveCount(0);
    }
});

test('Longest Word on its own: a word outside the list can be counted, then "See your result" finishes the play', async ({ page }) => {
    await register(page);
    const game = await startSingle(page, 'Longest Word');
    const max = expectSinglePlay(game, 'Longest Word');

    const own = wordOutsideTheList(await boardLetters(page));
    await page.getByLabel('Your word').fill(own);
    await page.getByRole('button', { name: 'Lock in' }).click();
    await expect(status(page)).toHaveText('No points');
    await expect(page.getByText('Not in the football list')).toBeVisible();

    // The round is done, the play is not: "count it" still scores.
    await page.getByRole('button', { name: 'It’s a football word, count it' }).click();
    await expect(status(page)).toHaveText('+4 points');
    await expect(page.getByTestId('score')).toHaveText(outOf(4, max));
    await expect(page.getByTestId('finished-banner')).toHaveCount(0);

    // The round has nothing left to play, so Full Time finishes the play without a confirm.
    const finished = page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname === `/api/games/${game.id}/finish`);
    await page.getByRole('button', { name: 'See your result' }).click();
    expect((await finished).status()).toBe(200);
    await expectFullTime(page, 'Longest Word', 4, max);

    await page.goto('/games/longest_word');
    await expect(page.getByTestId('single-history-row')).toHaveCount(1);
    await expect(page.getByTestId('single-history-row')).toContainText(new RegExp(`(^|\\D)4\\s*/\\s*${max}(\\D|$)`));
});

test('Home offers "Kick off" with only a single play in progress, and "Continue match" once a match is', async ({ page }) => {
    await register(page);
    await startSingle(page, 'Quickfire');
    const q = await quickfireQuestion(page);
    await quickfireOption(page, q.options[q.answer]).click();
    await expect(page.getByText(`The answer is ${q.options[q.answer]}.`)).toBeVisible();

    await goHome(page);
    await expect(page.getByRole('link', { name: 'Kick off' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Continue match' })).toHaveCount(0);
    await expect(page.getByTestId('home-score')).toHaveCount(0);

    await kickOff(page);
    await goHome(page);
    await expect(page.getByRole('link', { name: 'Continue match' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Kick off' })).toHaveCount(0);
    await expect(page.getByTestId('home-rounds-done')).toHaveText(/^\s*0 of 5 rounds\s*$/);
    await expect(page.getByTestId('home-score')).toHaveText(outOf(0, 190));
});

test('Home’s last results, stats and top three count only matches', async ({ page }) => {
    await register(page);
    const single = await startSingle(page, 'Quickfire');
    const q = await quickfireQuestion(page);
    await quickfireOption(page, q.options[q.answer]).click();
    await expect(page.getByText(`The answer is ${q.options[q.answer]}.`)).toBeVisible();
    await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
    await expect(page.getByRole('dialog')).toContainText(FINISH_NOW);
    await page.getByRole('button', { name: 'Finish game' }).click();
    await expectFullTime(page, 'Quickfire', 10, single.max);

    // A finished single play of 10 points: not a result, not a played game, not on the board Home reads.
    let board: Promise<Response> = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/leaderboard');
    await goHome(page);
    let rows = ((await (await board).json()) as { data: { game_id: number }[] }).data;
    expect(rows.map((r) => r.game_id), 'the leaderboard Home reads').not.toContain(single.id);
    await expect(page.getByTestId('recent-result')).toHaveCount(0);
    await expect(page.getByText('No finished games yet.')).toBeVisible();
    await expect(page.getByTestId('stat-played').locator('dd')).toHaveText('0');
    await expect(page.getByTestId('stat-best').locator('dd')).toHaveText('-');
    await expect(page.getByTestId('top-row').and(page.locator('[data-me="true"]'))).toHaveCount(0);

    // A finished match of 0 points is the one result.
    await kickOff(page);
    await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
    await expect(page.getByRole('dialog')).toContainText(FINISH_NOW);
    await page.getByRole('button', { name: 'Finish game' }).click();
    await expect(page.getByTestId('final-score')).toHaveText(outOf(0, 190));

    board = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/leaderboard');
    await goHome(page);
    rows = ((await (await board).json()) as { data: { game_id: number }[] }).data;
    expect(rows.map((r) => r.game_id), 'the leaderboard Home reads').not.toContain(single.id);
    await expect(page.getByTestId('recent-result')).toHaveCount(1);
    await expect(page.getByTestId('recent-result')).toContainText('0 / 190');
    await expect(page.getByTestId('stat-played').locator('dd')).toHaveText('1');
    await expect(page.getByTestId('stat-best').locator('dd')).toHaveText('0');
});

test('a match and a single play of the same game live side by side', async ({ page }) => {
    test.setTimeout(180_000);
    await register(page);

    // The match: one Quickfire question right.
    await kickOff(page);
    await tab(page, 'Quickfire');
    const first = await quickfireQuestion(page);
    await quickfireOption(page, first.options[first.answer]).click();
    await expect(page.getByText(`The answer is ${first.options[first.answer]}.`)).toBeVisible();
    await expect(page.getByTestId('score')).toHaveText(outOf(10, 190));

    // A single Quickfire play: one question wrong.
    await goHome(page);
    const single = await startSingle(page, 'Quickfire');
    expect(single.status).toBe('in_progress');
    await expect(page.getByTestId('score')).toHaveText(outOf(0, single.max));
    await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText('Question 1 of 10');
    const q = await quickfireQuestion(page);
    await quickfireOption(page, q.options[(q.answer + 1) % 4]).click();
    await expect(page.getByText(`The answer is ${q.options[q.answer]}.`)).toBeVisible();
    await expect(page.getByTestId('score')).toHaveText(outOf(-5, single.max));

    // Back to the match: its score and its next question are as it left them.
    await goHome(page);
    await page.getByRole('link', { name: 'Continue match' }).click();
    await expect(page).toHaveURL(/\/play$/);
    await expect(page.getByRole('tab')).toHaveCount(6);
    await expect(currentRound(page, 'Quickfire')).toBeVisible();
    await expect(page.getByTestId('score')).toHaveText(outOf(10, 190));
    await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText('Question 2 of 10', { timeout: 15_000 });

    // The single play is still in progress on its game page, and opens where it was.
    await goHome(page);
    await gamesLink(page).click();
    const stats = page.waitForResponse((r) => r.request().method() === 'GET' && new URL(r.url()).pathname === '/api/single-games/quickfire');
    await page.locator('a[href="/games/quickfire"]').first().click();
    await expect(page).toHaveURL(/\/games\/quickfire$/);
    expect(((await (await stats).json()) as { in_progress: boolean }).in_progress, 'the single play in progress').toBe(true);
    await expect(page.getByTestId('loading')).toHaveCount(0);
    await expect(page.getByTestId('single-history-row')).toHaveCount(0);
    await singlePlayLink(page, 'quickfire').first().click();
    await expect(page).toHaveURL(/\/games\/quickfire\/play$/);
    await expect(currentRound(page, 'Quickfire')).toBeVisible();
    await expect(page.getByTestId('score')).toHaveText(outOf(-5, single.max));
    await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText('Question 2 of 10', { timeout: 15_000 });
});

test('a game whose single play finished earlier in the session opens a new play from the Games tab', async ({ page }) => {
    await register(page);
    const first = await startSingle(page, 'Quickfire');
    const q = await quickfireQuestion(page);
    await quickfireOption(page, q.options[q.answer]).click();
    await expect(page.getByText(`The answer is ${q.options[q.answer]}.`)).toBeVisible();
    await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
    await expect(page.getByRole('dialog')).toContainText(FINISH_NOW);
    await page.getByRole('button', { name: 'Finish game' }).click();
    await expectFullTime(page, 'Quickfire', 10, first.max);

    // Home, Games, Play on Quickfire, all in the app: a new play, not the finished one.
    await goHome(page);
    await gamesLink(page).click();
    await expect(page).toHaveURL(/\/games$/);
    await singlePlayLink(page, 'quickfire').click();
    await expect(page).toHaveURL(/\/games\/quickfire\/play$/);
    await expect(currentRound(page, 'Quickfire')).toBeVisible();
    await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText('Question 1 of 10', { timeout: 15_000 });
    await expect(page.getByTestId('score')).toHaveText(outOf(0, first.max));
    await expect(page.getByTestId('finished-banner')).toHaveCount(0);

    // The earlier play is in the game's history.
    await page.goto('/games/quickfire');
    await expect(page.getByTestId('single-history-row')).toHaveCount(1);
    await expect(page.getByTestId('single-history-row')).toContainText(new RegExp(`(^|\\D)10\\s*/\\s*${first.max}(\\D|$)`));
});

test.describe('without view transitions (the <Transition mode="out-in"> fallback of App.vue and AppShell.vue)', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() => {
            delete (Document.prototype as { startViewTransition?: unknown }).startViewTransition;
            delete (document as { startViewTransition?: unknown }).startViewTransition;
        });
    });

    /** How long a test waits for requests that must not come (there is no event for "none came"). */
    const SETTLE = 1_000;

    /** Every API POST to `path` the page sends from now on. */
    function postsTo(page: Page, path: string): string[] {
        const seen: string[] = [];
        page.on('request', (r) => {
            if (r.method() === 'POST' && new URL(r.url()).pathname === path) seen.push(r.url());
        });
        return seen;
    }

    test('leaving a single play for the Leaderboard starts no match', async ({ page }) => {
        // The nav is on the match screen only from 1024 px (a rail); below that it is hidden on /games/:key/play.
        await page.setViewportSize({ width: 1280, height: 800 });
        await register(page);
        expect(await page.evaluate(() => typeof document.startViewTransition), 'the fallback is on').toBe('undefined');
        await startSingle(page, 'Quickfire');

        const matches = postsTo(page, '/api/games');
        const board = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/leaderboard');
        await page.getByTestId('app-nav').getByRole('link', { name: 'Leaderboard', exact: true }).click();
        await expect(page).toHaveURL(/\/leaderboard$/);
        await board;
        await expect(page.getByTestId('loading')).toHaveCount(0);
        // The old page's read of the match in progress and the start after its 404 would be on the wire by now.
        await page.waitForTimeout(SETTLE);
        expect(matches, 'POST /api/games').toEqual([]);
    });

    // /play -> /games leaves the scope as it is (no :key), so only a navigation straight to a game's page shows it.
    test('leaving a match for a game’s page starts no single play', async ({ page }) => {
        await register(page);
        expect(await page.evaluate(() => typeof document.startViewTransition), 'the fallback is on').toBe('undefined');
        await kickOff(page);

        const singles = postsTo(page, '/api/single-games');
        const stats = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/single-games/quickfire');
        await routerPush(page, '/games/quickfire');
        await expect(page).toHaveURL(/\/games\/quickfire$/);
        await stats;
        await expect(page.getByTestId('loading')).toHaveCount(0);
        await page.waitForTimeout(SETTLE);
        expect(singles, 'POST /api/single-games').toEqual([]);
    });
});
