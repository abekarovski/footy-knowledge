import type { Page } from '@playwright/test';
import {
    apiCall,
    boardLetters,
    devExpire,
    duelState,
    exact,
    expect,
    expectBattleLoaded,
    expectOnline,
    finishPlay,
    inviteBanner,
    playAssociations,
    playSteps,
    registerOnline,
    routerPush,
    sendChallenge,
    startBattle,
    tab,
    test,
    versusResult,
    type Contender,
} from './support';

// The timers of versus mode (issue #39) with real waits: the 15 second invite, the 2 minute finish deadline, the 30
// second reconnect time and the heartbeat. A test does not wait out the 2 minutes or the 30 seconds: the local dev
// hook (POST /api/dev/versus/duels/{id}/expire, `devExpire`) sets that stored deadline to now and runs the job's code,
// so what is asserted is the server's own end of the timer. The invite, the drop notice and the heartbeat timeout run
// on the real clock.

function bell(page: Page) {
    return page.getByRole('button', { name: 'Notifications' });
}

function list(page: Page) {
    return page.getByRole('dialog', { name: 'Notifications' });
}

function toast(page: Page, text: string) {
    return page.getByRole('status').filter({ hasText: text });
}

/** The countdown line of a battle ("Waiting for …", "… reached Full Time. …", "… disconnected …"). */
function notice(page: Page) {
    return page.getByTestId('versus-notice');
}

async function firstPlayer(page: Page): Promise<Contender> {
    return { page, ...(await registerOnline(page)) };
}

/** The time a notice shows ("1:58") as seconds. */
async function noticeSeconds(page: Page): Promise<number> {
    const text = ((await notice(page).getByTestId('versus-notice-time').textContent()) ?? '').trim();
    const [m, s] = text.split(':').map(Number);
    return m * 60 + s;
}

async function scoreSteps(page: Page): Promise<number> {
    await tab(page, 'Step by Step');
    return playSteps(page);
}

/** What a battle page shows of the opponent's connection: the bug's `data-away`. */
function opponentAway(page: Page) {
    return page.getByTestId('opponent-bug');
}

test.describe('invite', () => {
    test('an invite nobody answers is declined by the server after 15 seconds, for both players', async ({ page, newPlayerPage }) => {
        test.setTimeout(120_000);
        const a = await firstPlayer(page);
        const b = await newPlayerPage();
        const created = a.page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname === '/api/versus/invites');
        await sendChallenge(a.page, b.player.email);
        const inviteId = ((await (await created).json()) as { id: number }).id;
        await expect(inviteBanner(b.page)).toBeVisible();
        await expect(inviteBanner(a.page)).toBeVisible();

        // Nobody touches anything. The server declines at 15 s (a few seconds later at most), both clients are told.
        await Promise.all([
            expect(toast(a.page, `${b.player.name} did not answer.`)).toBeVisible({ timeout: 45_000 }),
            expect(toast(b.page, `The challenge from ${a.player.name} expired.`)).toBeVisible({ timeout: 45_000 }),
        ]);
        await expect(inviteBanner(a.page)).toHaveCount(0);
        await expect(inviteBanner(b.page)).toHaveCount(0);

        // B's bell entry reads Expired, and a late Accept is refused: no battle starts.
        await bell(b.page).click();
        await expect(list(b.page).getByTestId('notification').locator('p')).toHaveText(exact(`${a.player.name} challenged you. Expired.`));
        const late = await apiCall(b.page, 'POST', `/versus/invites/${inviteId}/accept`);
        expect(late.status).toBe(409);
        expect(late.json.message).toBe('This challenge is no longer open.');
        await expect(b.page).not.toHaveURL(/\/versus\/play$/);
    });
});

test.describe('the finish deadline', () => {
    test('the first player at Full Time starts 2:00 for the other; when it runs out the score so far stands', async ({ page, newPlayerPage }) => {
        test.setTimeout(180_000);
        const a = await firstPlayer(page);
        const b = await newPlayerPage();
        const duelId = await startBattle(a, b);

        const bPoints = await scoreSteps(b.page);
        const aSteps = await scoreSteps(a.page);
        await tab(a.page, 'Associations');
        const aPoints = aSteps + (await playAssociations(a.page));
        expect(aPoints).toBeGreaterThan(bPoints);

        await finishPlay(a.page);
        // A at Full Time: "Waiting for B" with the time left, counting down.
        const waiting = versusResult(a.page).getByTestId('versus-notice');
        await expect(waiting).toContainText(`Waiting for ${b.player.name}:`);
        const first = await noticeSeconds(a.page);
        expect(first).toBeGreaterThan(100);
        expect(first).toBeLessThanOrEqual(120);
        await expect.poll(() => noticeSeconds(a.page), { message: 'the countdown ticks' }).toBeLessThan(first);

        // B, still playing, sees who got to Full Time and how long is left.
        await expect(notice(b.page)).toContainText(`${a.player.name} reached Full Time.`);
        await expect(notice(b.page)).toContainText('to finish.');
        const second = await noticeSeconds(b.page);
        expect(second).toBeGreaterThan(90);
        expect(second).toBeLessThanOrEqual(120);

        // The 2 minutes run out on the server: B's unfinished play stands as it is.
        await devExpire(a.page, duelId, 'finish');
        for (const p of [a, b]) {
            const result = versusResult(p.page);
            await expect(result.getByTestId('versus-headline')).toHaveText(`${a.player.name} wins.`);
            await expect(result.getByTestId('versus-reason')).toHaveCount(0);
        }
        await expect(versusResult(b.page).getByTestId('versus-total-me')).toContainText(String(bPoints));
        await expect(versusResult(b.page).getByTestId('versus-total-opponent')).toContainText(String(aPoints));
        const state = await duelState(a.page, duelId);
        expect(state.result).toMatchObject({ outcome: 'win', reason: 'deadline', winner_id: a.id });
    });
});

test.describe('disconnects', () => {
    test('a closed tab shows "<B> disconnected" with a countdown to A; B returns within 30 seconds to the same battle, and the notice goes', async ({
        page,
        newPlayerPage,
    }) => {
        test.setTimeout(150_000);
        const a = await firstPlayer(page);
        const b = await newPlayerPage();
        const duelId = await startBattle(a, b);
        const points = await scoreSteps(b.page);
        // B starts the Longest Word clock; it must run on while B is away.
        await tab(b.page, 'Longest Word');
        await boardLetters(b.page);
        const before = await apiCall<{ rounds: { longest_word: { view: { phase: string; play_ends_at: unknown } } } }>(b.page, 'GET', '/versus/current/game');
        expect(before.json.rounds.longest_word.view.phase).toBe('play');

        await b.page.goto('about:blank');
        // The server waits 3 s before it believes a drop, so the notice comes after about 4 to 5 s.
        await expect(notice(a.page)).toContainText(`${b.player.name} disconnected`, { timeout: 20_000 });
        await expect(notice(a.page)).toHaveAttribute('data-kind', 'away');
        await expect(opponentAway(a.page)).toHaveAttribute('data-away', 'true');
        const left = await noticeSeconds(a.page);
        expect(left).toBeGreaterThan(0);
        expect(left).toBeLessThanOrEqual(30);
        const s = await duelState(a.page, duelId);
        expect(s.opponent.away_until_ms, 'the 30 seconds run from the drop').not.toBeNull();
        expect(s.opponent.away_until_ms! - s.now, 'less than the 30 s are left').toBeLessThan(30_000);

        // B opens the app on its front page: it goes straight to the battle, with the score it had.
        await b.page.goto('/');
        await expect(b.page).toHaveURL(/\/versus\/play$/, { timeout: 20_000 });
        await expect(b.page.getByTestId('score')).toContainText(String(points));
        await expect(b.page.getByTestId('opponent-bug')).toBeVisible();
        await expectOnline(b.page);
        // The Longest Word clock ran on server time: the same end, never reset or paused.
        const after = await apiCall<{ rounds: { longest_word: { view: { phase: string; play_ends_at: unknown } } } }>(b.page, 'GET', '/versus/current/game');
        expect(after.json.rounds.longest_word.view.play_ends_at).toEqual(before.json.rounds.longest_word.view.play_ends_at);

        await expect(notice(a.page)).toHaveCount(0, { timeout: 20_000 });
        await expect(opponentAway(a.page)).toHaveAttribute('data-away', 'false');
        expect((await duelState(a.page, duelId)).status).toBe('active');
        await expect(a.page.getByTestId('opponent-score')).toHaveText(String(points));
    });

    test('a player whose heartbeats stop while the socket stays open is disconnected after about 10 seconds, and is back when they resume', async ({
        page,
        newPlayerPage,
    }) => {
        test.setTimeout(150_000);
        const a = await firstPlayer(page);
        const b = await newPlayerPage();
        await startBattle(a, b);

        // B's browser stays connected and open; only its beats never arrive.
        await b.page.route('**/api/versus/heartbeat', (route) => route.fulfill({ status: 204 }));
        await expect(notice(a.page)).toContainText(`${b.player.name} disconnected`, { timeout: 40_000 });
        await expect(opponentAway(a.page)).toHaveAttribute('data-away', 'true');
        // B's own screen shows no notice for itself.
        await expect(notice(b.page)).toHaveCount(0);

        await b.page.unroute('**/api/versus/heartbeat');
        await expect(notice(a.page)).toHaveCount(0, { timeout: 30_000 });
        await expect(opponentAway(a.page)).toHaveAttribute('data-away', 'false');
    });

    test('a player who is not back within 30 seconds forfeits: "<B> disconnected." and the win for A, Forfeit in B\'s history', async ({ page, newPlayerPage }) => {
        test.setTimeout(150_000);
        const a = await firstPlayer(page);
        const b = await newPlayerPage();
        const duelId = await startBattle(a, b);
        const points = await scoreSteps(a.page);

        await b.page.goto('about:blank');
        await expect(notice(a.page)).toContainText(`${b.player.name} disconnected`, { timeout: 20_000 });

        await devExpire(a.page, duelId, 'away', b.id);
        const result = versusResult(a.page);
        await expect(result.getByTestId('versus-headline')).toHaveText(`${a.player.name} wins.`);
        await expect(result.getByTestId('versus-reason')).toHaveText(`${b.player.name} disconnected.`);
        await expect(result.getByTestId('versus-total-me')).toContainText(String(points));
        const state = await duelState(a.page, duelId);
        expect(state.result).toMatchObject({ outcome: 'win', reason: 'disconnect', winner_id: a.id, forfeited_by: b.id });

        // B comes back after it is over: no battle to go to, and the history calls it a Forfeit.
        await b.page.goto('/versus/history');
        const row = b.page.getByTestId('versus-row').first();
        await expect(row.getByTestId('versus-outcome')).toHaveText('Forfeit');
        await expect(row).toContainText(a.player.name);
        await expect(row.getByTestId('versus-score')).toHaveText(`0 - ${points}`);
    });

    test('both players disconnected and neither back within 30 seconds: the battle is abandoned, with no winner and no stats', async ({ page, newPlayerPage }) => {
        test.setTimeout(150_000);
        const a = await firstPlayer(page);
        const b = await newPlayerPage();
        const duelId = await startBattle(a, b);
        await scoreSteps(a.page);

        await a.page.goto('about:blank');
        await b.page.goto('about:blank');
        // Both drops are noticed: each has its 30 seconds. The first window ending decides nothing while the other one is
        // still running, so the hook fires both.
        await expect
            .poll(
                async () => {
                    const s = await duelState(a.page, duelId);
                    return s.me.away_until_ms !== null && s.opponent.away_until_ms !== null;
                },
                { message: 'both players are away', timeout: 40_000, intervals: [500, 1000] },
            )
            .toBe(true);
        await devExpire(a.page, duelId, 'away', a.id);
        await devExpire(a.page, duelId, 'away', b.id);

        const state = await duelState(a.page, duelId);
        expect(state.status).toBe('finished');
        expect(state.result).toMatchObject({ outcome: 'abandoned', reason: 'abandoned', winner_id: null, forfeited_by: null });

        // A comes back: Home, not the battle. The history lists it as Abandoned and the stats count nothing.
        await a.page.goto('/versus/history');
        const row = a.page.getByTestId('versus-row').first();
        await expect(row.getByTestId('versus-outcome')).toHaveText('Abandoned');
        await row.getByRole('link').click();
        await expect(versusResult(a.page).getByTestId('versus-headline')).toHaveText('Abandoned');
        await expect(versusResult(a.page).getByTestId('versus-reason')).toHaveText('Both players disconnected.');
        await a.page.getByRole('link', { name: 'Battle history' }).click();
        await a.page.getByRole('link', { name: 'Challenge a player' }).click();
        await expect(a.page.getByTestId('versus-stat-played').locator('dd')).toHaveText('0');
        for (const key of ['won', 'drawn', 'lost', 'points']) await expect(a.page.getByTestId(`versus-stat-${key}`).locator('dd')).toHaveText('0');
    });
});

test.describe('reload', () => {
    test('reloading or reopening the app during a battle goes straight back to it, in the same state; the other player sees no disconnect', async ({
        page,
        newPlayerPage,
    }) => {
        test.setTimeout(150_000);
        const a = await firstPlayer(page);
        const b = await newPlayerPage();
        await startBattle(a, b);
        const points = await scoreSteps(a.page);
        // Remember any "disconnected" line B's screen ever shows.
        await b.page.evaluate(() => {
            const w = window as unknown as { __away: number };
            w.__away = 0;
            new MutationObserver(() => {
                if (document.querySelector('[data-testid="versus-notice"][data-kind="away"]')) w.__away++;
            }).observe(document.body, { childList: true, subtree: true, attributes: true });
        });

        // Reopened on another screen.
        await a.page.goto('/leaderboard');
        await expect(a.page).toHaveURL(/\/versus\/play$/, { timeout: 15_000 });
        await expectBattleLoaded(a.page);
        await expect(a.page.getByTestId('score')).toContainText(String(points));
        await expect(a.page.getByTestId('opponent-name')).toHaveText(b.player.name);

        // Reloaded on a screen reached inside the app.
        await routerPush(a.page, '/leaderboard');
        await expect(a.page).toHaveURL(/\/leaderboard$/);
        await a.page.reload();
        await expect(a.page).toHaveURL(/\/versus\/play$/, { timeout: 15_000 });
        await expectBattleLoaded(a.page);
        await expect(a.page.getByTestId('score')).toContainText(String(points));

        // The server waits 3 s before it counts a closed socket as a drop: a reload never reaches B.
        await expectOnline(a.page);
        await b.page.waitForTimeout(6_000);
        expect(await b.page.evaluate(() => (window as unknown as { __away: number }).__away), 'times B saw A disconnected').toBe(0);
        await expect(opponentAway(b.page)).toHaveAttribute('data-away', 'false');
    });
});
