import type { Locator, Page } from '@playwright/test';
import {
    apiCall,
    associationsPuzzle,
    BATTLE,
    BATTLE_ROUNDS,
    battleStubs,
    duelState,
    exact,
    expect,
    expectBattleLoaded,
    expectGameLoaded,
    expectHomeWithoutGame,
    expectOffline,
    expectOnline,
    finishPlay,
    fixture,
    inviteBanner,
    kickOff,
    login,
    logout,
    playQuickfire,
    playSteps,
    registerOnline,
    routerPush,
    sendChallenge,
    startBattle,
    stepPuzzle,
    stubApi,
    tab,
    test,
    versusResult,
    type Contender,
} from './support';

// Versus mode (issue #39) with two or three players in browser contexts of their own, on the real API, Reverb and queue:
// the challenge and its refusals, the invite banner, the bell entry, the battle start, the live scoreboard, Forfeit, the
// result and Rematch. The timers (15 s invite, 2 minute deadline, disconnects) are in versus-timers.spec.ts, the stats
// and the history in versus-history.spec.ts. A battle is two registered players; `registerOnline` waits until a player
// is on the realtime channel, because a challenge to a player who is not is refused as "offline".

function bell(page: Page) {
    return page.getByRole('button', { name: 'Notifications' });
}

function badge(page: Page) {
    return page.getByTestId('bell-badge');
}

function list(page: Page) {
    return page.getByRole('dialog', { name: 'Notifications' });
}

/** The notifications of the open bell list. */
function entries(page: Page) {
    return list(page).getByTestId('notification');
}

/** The toast with this text. */
function toast(page: Page, text: string) {
    return page.getByRole('status').filter({ hasText: text });
}

/** The first player: the test's own page. */
async function firstPlayer(page: Page): Promise<Contender> {
    return { page, ...(await registerOnline(page)) };
}

/** The error under the Versus form. */
function challengeError(page: Page) {
    return page.getByTestId('challenge-error');
}

/** The countdown of an invite banner, in seconds. */
async function countdown(banner: Locator): Promise<number> {
    return Number(await banner.getByTestId('invite-countdown').textContent());
}

/** Opens Step by Step and guesses its answer on the first step: 20 points. */
async function scoreSteps(page: Page): Promise<number> {
    await tab(page, 'Step by Step');
    return playSteps(page);
}

/** What the VS intro showed: collected from the moment of the call on (the intro lasts 120 ms to 1.8 s). */
async function recordIntro(page: Page): Promise<void> {
    await page.evaluate(() => {
        const w = window as unknown as { __intro: string[] };
        w.__intro = [];
        new MutationObserver(() => {
            const el = document.querySelector('[data-testid="versus-intro"]');
            if (el) w.__intro.push(el.textContent ?? '');
        }).observe(document.body, { childList: true, subtree: true, characterData: true });
    });
}

async function introSeen(page: Page): Promise<string> {
    return page.evaluate(() => ((window as unknown as { __intro: string[] }).__intro ?? []).join('|'));
}

test('the player ID shows on Home\'s Versus card route, on Account and on the Versus page; Copy copies it', async ({ page }) => {
    const me = await firstPlayer(page);
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);

    await page.getByTestId('app-nav').getByRole('link', { name: 'Account' }).click();
    await expect(page.getByTestId('account-id')).toHaveText(String(me.id));

    await page.getByTestId('app-nav').getByRole('link', { name: 'Home' }).click();
    await page.getByTestId('home-versus').click();
    await expect(page).toHaveURL(/\/versus$/);
    await expect(page.getByTestId('player-id')).toHaveText(String(me.id));

    await page.getByTestId('player-id-copy').click();
    await expect(toast(page, 'Player ID copied.')).toBeVisible();
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(String(me.id));
});

test('challenge by email: A waits with Cancel, B gets the banner, Accept starts the battle for both with the VS intro', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    await recordIntro(a.page);
    await recordIntro(b.page);

    await sendChallenge(a.page, b.player.email);
    // No email message is sent: the only signs of the invite are the banners and the bell entry.
    const mine = inviteBanner(a.page);
    await expect(mine).toHaveAttribute('data-variant', 'outgoing');
    await expect(mine).toContainText(`Waiting for ${b.player.name}`);
    await expect(mine.getByTestId('invite-cancel')).toBeVisible();
    expect(await countdown(mine)).toBeLessThanOrEqual(15);
    await expect(page.getByLabel('Email or player ID')).toHaveValue('');

    const theirs = inviteBanner(b.page);
    await expect(theirs).toHaveAttribute('data-variant', 'incoming');
    await expect(theirs).toContainText(`${a.player.name} challenged you.`);
    await expect(theirs.getByTestId('invite-accept')).toBeVisible();
    await expect(theirs.getByTestId('invite-decline')).toBeVisible();
    const left = await countdown(theirs);
    expect(left).toBeGreaterThan(0);
    expect(left).toBeLessThanOrEqual(15);
    // The invite is at the top of the screen.
    expect((await theirs.boundingBox())!.y).toBeLessThan(80);
    // The bell raised its badge live, with no reload.
    await expect(badge(b.page)).toHaveText('1');

    const accepted = b.page.waitForResponse((r) => r.request().method() === 'POST' && /\/api\/versus\/invites\/\d+\/accept$/.test(new URL(r.url()).pathname));
    await theirs.getByTestId('invite-accept').click();
    expect((await accepted).status()).toBe(201);

    // Both enter on the start event, the VS intro shows both names, then the match screen has the five games.
    for (const p of [a, b]) {
        await expectBattleLoaded(p.page);
        const intro = await introSeen(p.page);
        expect(intro, `the VS intro of ${p.player.name}`).toContain(a.player.name);
        expect(intro).toContain(b.player.name);
        expect(intro).toContain('VS');
        for (const round of BATTLE_ROUNDS) await expect(p.page.getByRole('tab', { name: round, exact: true })).toBeVisible();
        await expect(p.page.getByRole('tab', { name: 'Full Time' })).toBeVisible();
        await expect(inviteBanner(p.page)).toHaveCount(0);
    }
    await expect(a.page.getByTestId('opponent-name')).toHaveText(b.player.name);
    await expect(b.page.getByTestId('opponent-name')).toHaveText(a.player.name);
    await expect(a.page.getByTestId('player-name')).toHaveText(a.player.name);

    // B's bell entry shows the outcome in place, without a reload, and has no Accept or Decline.
    await expect(badge(b.page)).toHaveText('1');
    await bell(b.page).click();
    await expect(entries(b.page)).toHaveCount(1);
    await expect(entries(b.page).locator('p')).toHaveText(exact(`${a.player.name} challenged you. Accepted.`));
    await expect(entries(b.page).getByRole('button', { name: 'Delete notification', exact: true })).toBeVisible();
    await expect(list(b.page).getByRole('button', { name: /^(Accept|Decline)$/ })).toHaveCount(0);
});

test('challenge by player ID', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();

    await sendChallenge(a.page, b.id);
    await expect(inviteBanner(a.page)).toContainText(`Waiting for ${b.player.name}`);
    await expect(inviteBanner(b.page)).toContainText(`${a.player.name} challenged you.`);
});

test('Decline closes the invite for both; A sees "<B> declined." and B\'s bell entry says Declined', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    await sendChallenge(a.page, b.player.email);
    await expect(inviteBanner(b.page)).toBeVisible();

    await inviteBanner(b.page).getByTestId('invite-decline').click();
    await expect(inviteBanner(b.page)).toHaveCount(0);
    await expect(inviteBanner(a.page)).toHaveCount(0);
    await expect(toast(a.page, `${b.player.name} declined.`)).toBeVisible();

    await bell(b.page).click();
    await expect(entries(b.page)).toHaveCount(1);
    await expect(entries(b.page).locator('p')).toHaveText(exact(`${a.player.name} challenged you. Declined.`));
    // No battle started: both are where they were.
    await expect(a.page).toHaveURL(/\/versus$/);
    await expect(b.page).not.toHaveURL(/\/versus\/play$/);
});

test('Cancel withdraws the invite: B\'s banner goes, B sees "<A> withdrew the challenge.", the entry reads Withdrawn live and a stale Accept is refused', async ({
    page,
    newPlayerPage,
}) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    const created = a.page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname === '/api/versus/invites');
    await sendChallenge(a.page, b.player.email);
    const inviteId = ((await (await created).json()) as { id: number }).id;
    await expect(inviteBanner(b.page)).toBeVisible();

    // B has the bell open: the entry is there, and it changes in place when A cancels.
    await expect(badge(b.page)).toHaveText('1');
    await bell(b.page).click();
    await expect(entries(b.page).locator('p')).toHaveText(exact(`${a.player.name} challenged you.`));
    for (const name of ['Accept', 'Decline']) await expect(entries(b.page).getByRole('button', { name, exact: true })).toBeVisible();

    await inviteBanner(a.page).getByTestId('invite-cancel').click();
    await expect(inviteBanner(a.page)).toHaveCount(0);
    await expect(toast(b.page, `${a.player.name} withdrew the challenge.`)).toBeVisible();
    await expect(entries(b.page)).toHaveCount(1);
    await expect(entries(b.page).locator('p')).toHaveText(exact(`${a.player.name} challenged you. Withdrawn.`));
    await expect(entries(b.page).getByRole('button', { name: /^(Accept|Decline)$/ })).toHaveCount(0);
    // The open list hides the banner anyway: only with the list closed does no banner mean the invite is gone.
    await list(b.page).getByRole('button', { name: 'Close' }).click();
    await expect(list(b.page)).toHaveCount(0);
    await expect(inviteBanner(b.page)).toHaveCount(0);

    const late = await apiCall(b.page, 'POST', `/versus/invites/${inviteId}/accept`);
    expect(late.status).toBe(409);
    expect(late.json.message).toBe('This challenge is no longer open.');
    await expect(b.page).not.toHaveURL(/\/versus\/play$/);
});

test('refusals: yourself and an unknown email or ID show the server\'s text under the field and create no invite', async ({ page }) => {
    const a = await firstPlayer(page);

    await sendChallenge(a.page, a.player.email);
    await expect(challengeError(a.page)).toHaveText('You cannot challenge yourself.');
    await sendChallenge(a.page, a.id);
    await expect(challengeError(a.page)).toHaveText('You cannot challenge yourself.');

    await sendChallenge(a.page, `nobody-${Date.now()}@e2e.test`);
    await expect(challengeError(a.page)).toHaveText('No player found.');
    await sendChallenge(a.page, '999999999');
    await expect(challengeError(a.page)).toHaveText('No player found.');
    await expect(inviteBanner(a.page)).toHaveCount(0);
    const current = await apiCall<{ invite: unknown }>(a.page, 'GET', '/versus/current');
    expect(current.json.invite).toBeNull();
});

test('refusal: a player with a challenge waiting, sent or received, cannot challenge anyone else', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    const c = await newPlayerPage();

    await sendChallenge(a.page, b.player.email);
    await expect(inviteBanner(a.page)).toHaveAttribute('data-variant', 'outgoing');
    await expect(inviteBanner(b.page)).toBeVisible();
    await sendChallenge(a.page, c.player.email);
    await expect(challengeError(a.page)).toHaveText('You already have a challenge waiting.');
    // C got no invite and no bell entry.
    await expect(inviteBanner(c.page)).toHaveCount(0);
    await expect(badge(c.page)).toHaveCount(0);
    // B, who holds A's invite, may not challenge anyone either.
    await sendChallenge(b.page, c.player.email);
    await expect(challengeError(b.page)).toHaveText('You already have a challenge waiting.');
});

test('refusal: an invited player who is offline gets no invite and no bell entry', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    await logout(b.page);
    await expectOffline(b.page);

    await sendChallenge(a.page, b.player.email);
    await expect(challengeError(a.page)).toHaveText(`${b.player.name} is offline.`);
    await expect(inviteBanner(a.page)).toHaveCount(0);

    await login(b.page, b.player);
    await expectHomeWithoutGame(b.page);
    await expectOnline(b.page);
    await expect(inviteBanner(b.page)).toHaveCount(0);
    await expect(badge(b.page)).toHaveCount(0);
    await bell(b.page).click();
    await expect(list(b.page)).toContainText('No notifications yet.');
});

test('refusal: an invited player who has a pending invite is busy, and gets no second bell entry', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    const c = await newPlayerPage();

    await sendChallenge(c.page, b.player.email);
    await expect(inviteBanner(b.page)).toContainText(`${c.player.name} challenged you.`);

    await sendChallenge(a.page, b.player.email);
    await expect(challengeError(a.page)).toHaveText(`${b.player.name} is busy.`);
    await expect(inviteBanner(a.page)).toHaveCount(0);
    // B still has the one invite, from C, and one bell entry.
    await expect(inviteBanner(b.page)).toContainText(`${c.player.name} challenged you.`);
    await bell(b.page).click();
    await expect(entries(b.page)).toHaveCount(1);
    await expect(entries(b.page).locator('p')).toHaveText(exact(`${c.player.name} challenged you.`));

    // A sent invite makes its sender busy as well: A's challenge to C, who waits for B, is refused the same way.
    await sendChallenge(a.page, c.player.email);
    await expect(challengeError(a.page)).toHaveText(`${c.player.name} is busy.`);
});

test('refusals in a battle: a third player gets "<A> is in a battle.", A gets "You are in a battle." and stays in it', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    const c = await newPlayerPage();
    await startBattle(a, b);

    await sendChallenge(c.page, a.player.email);
    await expect(challengeError(c.page)).toHaveText(`${a.player.name} is in a battle.`);
    await expect(inviteBanner(c.page)).toHaveCount(0);
    await expect(inviteBanner(a.page)).toHaveCount(0);

    const mine = await apiCall(a.page, 'POST', '/versus/invites', { player: c.player.email });
    expect(mine.status).toBe(409);
    expect(mine.json.message).toBe('You are in a battle.');

    // The Versus page is not reachable during a battle: the player is sent back to it.
    await routerPush(a.page, '/versus');
    await expect(a.page).toHaveURL(/\/versus\/play$/);

    // Neither refusal made a bell entry for A or C.
    await bell(a.page).click();
    await expect(list(a.page)).toContainText('No notifications yet.');
    await expect(badge(c.page)).toHaveCount(0);
});

test('a sixth invite within a minute is refused with 429 and creates no invite', async ({ page }) => {
    const a = await firstPlayer(page);
    for (let i = 1; i <= 5; i++) {
        const refused = await apiCall(a.page, 'POST', '/versus/invites', { player: `nobody-${i}-${Date.now()}@e2e.test` });
        expect(refused.status, `invite ${i}`).toBe(404);
    }
    const sixth = await apiCall(a.page, 'POST', '/versus/invites', { player: `nobody-6-${Date.now()}@e2e.test` });
    expect(sixth.status).toBe(429);
    const current = await apiCall<{ invite: unknown; duel: unknown }>(a.page, 'GET', '/versus/current');
    expect(current.json.invite).toBeNull();
    expect(current.json.duel).toBeNull();
});

test('an invite arrives during a solo match, over the board; the solo match is still there after the battle', async ({ page, newPlayerPage }) => {
    const a = await newPlayerPage();
    const b = await firstPlayer(page);
    await kickOff(b.page);
    const solo = await apiCall<{ id: number }>(b.page, 'GET', '/games/current');
    expect(solo.status).toBe(200);

    await sendChallenge(a.page, b.player.email);
    // B is on /play: the banner is at the top of the screen, over the match.
    const banner = inviteBanner(b.page);
    await expect(banner).toBeVisible();
    await expect(b.page).toHaveURL(/\/play$/);
    const box = (await banner.boundingBox())!;
    expect(box.y, 'the banner sits at the top').toBeLessThan(80);
    await expect(banner).toContainText(`${a.player.name} challenged you.`);

    await banner.getByTestId('invite-accept').click();
    await expectBattleLoaded(b.page);
    await expectBattleLoaded(a.page);
    // The battle did not finish or replace the solo match.
    const during = await apiCall<{ id: number; status: string }>(b.page, 'GET', '/games/current');
    expect(during.json.id).toBe(solo.json.id);
    expect(during.json.status).toBe('in_progress');

    await b.page.getByTestId('hud-forfeit').click();
    await b.page.getByRole('dialog').getByRole('button', { name: 'Forfeit' }).click();
    await expect(versusResult(b.page)).toBeVisible();

    await routerPush(b.page, '/play');
    await expectGameLoaded(b.page);
    await expect(b.page.getByTestId('opponent-bug')).toHaveCount(0);
    const after = await apiCall<{ id: number; status: string }>(b.page, 'GET', '/games/current');
    expect(after.json.id).toBe(solo.json.id);
    expect(after.json.status).toBe('in_progress');
});

test('both players of a battle get the same Associations puzzle', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    await startBattle(a, b);

    await tab(a.page, 'Associations');
    await tab(b.page, 'Associations');
    const mine = await associationsPuzzle(a.page);
    const theirs = await associationsPuzzle(b.page);
    expect(theirs.key).toBe(mine.key);
});

test('the scoreboard: A scores and B sees A\'s total and finished round live, on every round', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    await startBattle(a, b);

    await expect(b.page.getByTestId('opponent-score')).toHaveText('0');
    await expect(b.page.getByTestId('opponent-round-steps')).toHaveAttribute('data-done', 'false');

    const points = await scoreSteps(a.page);
    await expect(a.page.getByTestId('score')).toContainText(String(points));
    await expect(b.page.getByTestId('opponent-score')).toHaveText(String(points));
    await expect(b.page.getByTestId('opponent-round-steps')).toHaveAttribute('data-done', 'true');
    await expect(b.page.getByTestId('opponent-round-quickfire')).toHaveAttribute('data-done', 'false');
    // B's own total did not move, and A sees B at 0.
    await expect(b.page.getByTestId('score')).toContainText('0');
    await expect(a.page.getByTestId('opponent-score')).toHaveText('0');

    // The scoreboard is on every round of the rail, for both players.
    for (const p of [a, b]) {
        for (const round of BATTLE_ROUNDS) {
            await tab(p.page, round);
            await expect(p.page.getByTestId('opponent-name')).toBeVisible();
            await expect(p.page.getByTestId('opponent-score')).toBeVisible();
            await expect(p.page.getByTestId('score')).toBeVisible();
        }
    }
});

test('both players of a battle get the same Step by Step puzzle', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    await startBattle(a, b);
    for (const p of [a, b]) await tab(p.page, 'Step by Step');

    // A puzzle of the pack or the generated file, known by its first clue, which no two share.
    const mine = await stepPuzzle(a.page);
    await expect(b.page.getByTestId('clue')).toHaveText(mine.steps.slice(0, 1));

    for (const p of [a, b]) {
        await p.page.getByRole('button', { name: 'Next step' }).click();
        await expect(p.page.getByTestId('clue')).toHaveText(mine.steps.slice(0, 2));
    }
});

test('both players of a battle get the same 10 Quickfire questions in the same order', async ({ page, newPlayerPage }) => {
    test.setTimeout(180_000);
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    await startBattle(a, b);

    // Each answers the round at their own pace, at the same time; skipping leaves the totals alone.
    const [mine, theirs] = await Promise.all(
        [a, b].map(async (p) => {
            await tab(p.page, 'Quickfire');
            return playQuickfire(p.page, () => null);
        }),
    );
    expect(mine).toHaveLength(10);
    expect(new Set(mine).size).toBe(10);
    expect(theirs).toEqual(mine);
});

test('Forfeit asks first: Cancel changes nothing, Confirm ends the battle at once as a loss for A with "<A> forfeited."', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    const duelId = await startBattle(a, b);
    const points = await scoreSteps(a.page);

    await a.page.getByTestId('hud-forfeit').click();
    await expect(a.page.getByRole('dialog')).toContainText('Forfeit this battle?');
    await a.page.getByRole('dialog').getByRole('button', { name: 'Cancel' }).click();
    await expect(a.page.getByRole('dialog')).toHaveCount(0);
    expect((await duelState(a.page, duelId)).status).toBe('active');
    await expect(versusResult(a.page)).toHaveCount(0);
    await expect(versusResult(b.page)).toHaveCount(0);

    await a.page.getByTestId('hud-forfeit').click();
    await a.page.getByRole('dialog').getByRole('button', { name: 'Forfeit' }).click();

    // A leads on points and still loses: a forfeit loses regardless of the totals.
    for (const p of [a, b]) {
        const result = versusResult(p.page);
        await expect(result).toBeVisible();
        await expect(result.getByTestId('versus-headline')).toHaveText(`${b.player.name} wins.`);
        await expect(result.getByTestId('versus-reason')).toHaveText(`${a.player.name} forfeited.`);
    }
    await expect(versusResult(a.page).getByTestId('versus-total-me')).toContainText(String(points));
    await expect(versusResult(b.page).getByTestId('versus-total-opponent')).toContainText(String(points));
    expect((await duelState(b.page, duelId)).status).toBe('finished');
    // A battle that is over takes no more moves, and no second Forfeit.
    const second = await apiCall(a.page, 'POST', '/versus/current/forfeit');
    expect(second.status).toBe(404);
    expect(second.json.message).toBe('No battle in progress.');
    const state = await duelState(a.page, duelId);
    const late = await apiCall(a.page, 'POST', `/games/${state.game_id}/finish`);
    expect(late.status).toBe(409);
    expect(late.json.message).toBe('This battle is over.');
});

test('the result: when both have finished the winner, both totals and each round show on both pages with no reload', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    const duelId = await startBattle(a, b);
    const points = await scoreSteps(a.page);

    // A reaches Full Time first and waits; B finishing ends the battle at once.
    await finishPlay(a.page);
    await expect(versusResult(a.page)).toContainText(`Waiting for ${b.player.name}`);
    await expect(versusResult(a.page).getByTestId('versus-headline')).toHaveCount(0);
    await finishPlay(b.page);

    for (const p of [a, b]) {
        const result = versusResult(p.page);
        await expect(result.getByTestId('versus-headline')).toHaveText(`${a.player.name} wins.`);
        // Nobody forfeited or disconnected: no reason line.
        await expect(result.getByTestId('versus-reason')).toHaveCount(0);
        await expect(result.getByTestId('versus-rematch')).toBeVisible();
        for (const round of ['longest_word', 'connections', 'quickfire', 'steps', 'associations']) {
            await expect(result.getByTestId(`versus-round-${round}`)).toBeVisible();
        }
    }
    const mine = versusResult(a.page);
    await expect(mine.getByTestId('versus-total-me')).toContainText(String(points));
    await expect(mine.getByTestId('versus-total-opponent')).toContainText('0');
    await expect(mine.getByTestId('versus-round-steps').locator('[data-side="me"]')).toHaveText(String(points));
    await expect(mine.getByTestId('versus-round-steps').locator('[data-side="opponent"]')).toHaveText('0');
    // B reads the same round from the other side.
    const theirs = versusResult(b.page);
    await expect(theirs.getByTestId('versus-round-steps').locator('[data-side="me"]')).toHaveText('0');
    await expect(theirs.getByTestId('versus-round-steps').locator('[data-side="opponent"]')).toHaveText(String(points));

    const state = await duelState(a.page, duelId);
    expect(state.result).toMatchObject({ outcome: 'win', reason: 'completed', winner_id: a.id, forfeited_by: null });
});

test('equal totals are a draw; Rematch sends a new invite with its own bell entry, and Accept starts a new battle', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    const first = await startBattle(a, b);
    const firstGame = (await duelState(a.page, first)).game_id;

    await finishPlay(a.page);
    await finishPlay(b.page);
    for (const p of [a, b]) await expect(versusResult(p.page).getByTestId('versus-headline')).toHaveText('Draw.');

    // A offers the Rematch; B, on the result of the first battle, gets the banner and a second bell entry.
    await versusResult(a.page).getByTestId('versus-rematch').click();
    await expect(inviteBanner(a.page)).toHaveAttribute('data-variant', 'outgoing');
    await expect(inviteBanner(a.page)).toContainText(`Waiting for ${b.player.name}`);
    await expect(inviteBanner(b.page)).toContainText(`${a.player.name} challenged you.`);
    await expect(badge(b.page)).toHaveText('2');
    await bell(b.page).click();
    await expect(entries(b.page)).toHaveCount(2);
    await expect(entries(b.page).first().locator('p')).toHaveText(exact(`${a.player.name} challenged you.`));
    await expect(entries(b.page).last().locator('p')).toHaveText(exact(`${a.player.name} challenged you. Accepted.`));
    await expect(entries(b.page).first().getByRole('button', { name: /^(Accept|Decline)$/ })).toHaveCount(2);
    await expect(entries(b.page).last().getByRole('button', { name: /^(Accept|Decline)$/ })).toHaveCount(0);
    await list(b.page).getByRole('button', { name: 'Close' }).click();

    await inviteBanner(b.page).getByTestId('invite-accept').click();
    for (const p of [a, b]) {
        await expect(p.page).toHaveURL(/\/versus\/play$/);
        await expect(versusResult(p.page)).toHaveCount(0);
        await expectBattleLoaded(p.page);
        await expect(p.page.getByTestId('opponent-score')).toHaveText('0');
        await expect(p.page.getByTestId('score')).toContainText('0');
    }
    // Both entries show their outcome now, without a reload.
    await bell(b.page).click();
    await expect(entries(b.page)).toHaveCount(2);
    for (const entry of await entries(b.page).all()) await expect(entry.locator('p')).toHaveText(exact(`${a.player.name} challenged you. Accepted.`));

    const current = await apiCall<{ duel: { id: number; game_id: number } }>(a.page, 'GET', '/versus/current');
    expect(current.json.duel.id).not.toBe(first);
    expect(current.json.duel.game_id).not.toBe(firstGame);
});

test.describe('a battle declared on the server before this page heard of it', () => {
    test.use({ allowProblems: [{ method: 'POST', path: `/api/games/${BATTLE.gameId}/finish`, status: 409 }] });

    test('Full Time on a battle the server declared over: the result shows, no error', async ({ page }) => {
        // The page still holds the battle as active (the realtime event never came); Finish game is answered 409 "This battle
        // is over." and the page reads the game and the battle again instead of showing the error.
        const current = fixture<{ duel: Record<string, unknown> }>('versus-current.json');
        const declared = {
            ...structuredClone(current.duel),
            status: 'finished',
            finished_at_ms: 1795875860000,
            result: { outcome: 'win', reason: 'deadline', winner_id: BATTLE.me, forfeited_by: null },
        };
        const game = { ...fixture<object>('finished-game-played.json'), id: BATTLE.gameId, mode: 'versus', versus: declared };
        const over = { status: 409, json: { message: 'This battle is over.' } };
        let finishCalls = 0;
        const unexpected = await stubApi(
            page,
            battleStubs({
                [`POST /api/games/${BATTLE.gameId}/finish`]: () => {
                    finishCalls++;
                    return over;
                },
                [`GET /api/games/${BATTLE.gameId}`]: { json: game },
                [`GET /api/versus/duels/${BATTLE.duelId}`]: { json: declared },
            }),
        );
        await page.addInitScript((id) => localStorage.setItem(`footy-vs-${id}`, 'true'), BATTLE.duelId);
        await page.goto('/versus/play');
        await expectGameLoaded(page);

        await finishPlay(page);

        await expect(versusResult(page).getByTestId('versus-headline')).toBeVisible();
        await expect(toast(page, 'This battle is over.')).toHaveCount(0);
        expect(finishCalls).toBe(1);
        expect(unexpected).toEqual([]);
    });
});

test.describe('a battle held before the versus store has loaded', () => {
    test('leaving /versus/play and coming back while GET /api/versus/current is pending keeps the game, with no second read', async ({ page }) => {
        // The shell's read of the battle is slow: the versus store has no battle yet while the page holds the game. The game
        // is not stale then; only a battle with another id than the game's makes it stale.
        let gameReads = 0;
        const unexpected = await stubApi(
            page,
            battleStubs({
                'GET /api/versus/current': () => ({ json: { ...fixture<object>('versus-current.json'), now: Date.now() }, delay: 4000 }),
                'GET /api/me/versus/stats': { json: { played: 3, won: 2, drawn: 0, lost: 1, points: 140 } },
                'GET /api/versus/current/game': () => {
                    gameReads++;
                    return { json: { ...fixture<object>('versus-game.json'), now: Date.now() } };
                },
            }),
        );
        await page.goto('/versus/play');
        await expectGameLoaded(page);
        expect(gameReads).toBe(1);

        await routerPush(page, '/versus');
        await expect(page).toHaveURL(/\/versus$/);
        await routerPush(page, '/versus/play');
        await expectGameLoaded(page);

        expect(gameReads).toBe(1);
        expect(unexpected).toEqual([]);
    });
});
