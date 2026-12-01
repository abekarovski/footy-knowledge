import type { Page } from '@playwright/test';
import {
    befriend,
    expect,
    expectOffline,
    inviteBanner,
    logout,
    playSteps,
    registerOnline,
    routerPush,
    sendChallenge,
    signedInStubs,
    startBattle,
    stubApi,
    tab,
    test,
    versusResult,
    type Contender,
    type Stub,
} from './support';

// The friend row's Battle and History buttons on /friends (issue #62): Battle sends the versus challenge of /versus
// (POST /api/versus/invites with the friend's id) and keeps the player on /friends, where the shell's invite banner
// shows the outgoing invite; a refusal shows under that friend's row. History opens /versus/history filtered to the
// friend (`?opponent=<id>`). The first tests run on the real API, Reverb and queue with players in browser contexts of
// their own; the refusals the real stack cannot easily provoke (429, "in a battle") run on a stubbed API.

async function firstPlayer(page: Page): Promise<Contender> {
    return { page, ...(await registerOnline(page)) };
}

/** The Friends tab's panel. */
function friendsPanel(page: Page) {
    return page.getByRole('tabpanel', { name: 'Friends', exact: true });
}

/** The row of this friend on the Friends tab. */
function friendRow(page: Page, name: string) {
    return friendsPanel(page).getByRole('listitem').filter({ hasText: name });
}

/** The refusal line under this friend's row. */
function battleError(page: Page, name: string) {
    return friendRow(page, name).getByTestId('battle-error');
}

/** Opens /friends through the app's router (no reload, so the realtime channel stays joined) and waits for the list. */
async function openFriends(page: Page): Promise<void> {
    await routerPush(page, '/friends');
    await expect(page).toHaveURL(/\/friends$/);
    await expect(page.getByTestId('loading')).toHaveCount(0);
    await expect(friendsPanel(page)).toBeVisible();
}

/** Clicks the Battle button of this friend and returns the challenge request it sent. */
async function battle(page: Page, name: string) {
    const sent = page.waitForRequest((r) => r.method() === 'POST' && new URL(r.url()).pathname === '/api/versus/invites');
    await page.getByRole('button', { name: `Battle ${name}`, exact: true }).click();
    return sent;
}

test('Battle sends the challenge with the friend id and stays on /friends; a second Battle is refused under that row', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    const c = await newPlayerPage();
    await befriend(a, b);
    await befriend(a, c);
    await openFriends(a.page);

    const request = await battle(a.page, b.player.name);
    expect(request.postDataJSON()).toEqual({ player: String(b.id) });
    expect((await request.response())?.status(), 'POST /api/versus/invites').toBe(201);
    await expect(inviteBanner(a.page)).toHaveAttribute('data-variant', 'outgoing');
    await expect(inviteBanner(a.page)).toContainText(`Waiting for ${b.player.name}`);
    await expect(a.page).toHaveURL(/\/friends$/);
    await expect(inviteBanner(b.page)).toHaveAttribute('data-variant', 'incoming');
    await expect(inviteBanner(b.page)).toContainText(`${a.player.name} challenged you.`);
    await expect(battleError(a.page, b.player.name)).toHaveCount(0);

    await battle(a.page, c.player.name);
    await expect(battleError(a.page, c.player.name)).toHaveText('You already have a challenge waiting.');
    await expect(battleError(a.page, b.player.name)).toHaveCount(0);
    await expect(inviteBanner(c.page)).toHaveCount(0);
    await expect(a.page).toHaveURL(/\/friends$/);
    // The waiting challenge to B stays.
    await expect(inviteBanner(a.page)).toContainText(`Waiting for ${b.player.name}`);
});

test('Battle on a friend who is offline: "<B> is offline." under the row, no invite, still on /friends', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    await befriend(a, b);
    await logout(b.page);
    await expectOffline(b.page);

    await openFriends(a.page);
    await battle(a.page, b.player.name);
    await expect(battleError(a.page, b.player.name)).toHaveText(`${b.player.name} is offline.`);
    await expect(inviteBanner(a.page)).toHaveCount(0);
    await expect(a.page).toHaveURL(/\/friends$/);
});

test('Battle on a friend who holds another challenge: "<B> is busy." under the row', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    const c = await newPlayerPage();
    await befriend(a, b);
    await sendChallenge(c.page, b.player.email);
    await expect(inviteBanner(b.page)).toContainText(`${c.player.name} challenged you.`);

    await openFriends(a.page);
    await battle(a.page, b.player.name);
    await expect(battleError(a.page, b.player.name)).toHaveText(`${b.player.name} is busy.`);
    await expect(inviteBanner(a.page)).toHaveCount(0);
    await expect(a.page).toHaveURL(/\/friends$/);
});

test('History opens the battles against that friend only, by name, and "No battles yet." for a friend never battled', async ({ page, newPlayerPage }) => {
    test.setTimeout(240_000);
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    const c = await newPlayerPage();
    const d = await newPlayerPage();
    await befriend(a, b);
    await befriend(a, c);
    await befriend(a, d);

    // Battle 1: A scores on Step by Step and B forfeits. Battle 2: C forfeits with nobody scoring.
    await startBattle(a, b);
    await tab(a.page, 'Step by Step');
    const points = await playSteps(a.page);
    await b.page.getByTestId('hud-forfeit').click();
    await b.page.getByRole('dialog').getByRole('button', { name: 'Forfeit' }).click();
    await expect(versusResult(a.page).getByTestId('versus-headline')).toHaveText(`${a.player.name} wins.`);
    await startBattle(a, c);
    await c.page.getByTestId('hud-forfeit').click();
    await c.page.getByRole('dialog').getByRole('button', { name: 'Forfeit' }).click();
    await expect(versusResult(a.page).getByTestId('versus-headline')).toHaveText(`${a.player.name} wins.`);

    await openFriends(a.page);
    // The Friends page shows other players by name and id only.
    const friendsHtml = await a.page.content();
    for (const friend of [b, c, d]) expect(friendsHtml).not.toContain(friend.player.email);

    const read = a.page.waitForRequest((r) => r.method() === 'GET' && new URL(r.url()).pathname === '/api/me/versus');
    await a.page.getByRole('button', { name: `Battle history with ${b.player.name}`, exact: true }).click();
    await expect(a.page).toHaveURL(new RegExp(`/versus/history\\?opponent=${b.id}$`));
    expect(new URL((await read).url()).searchParams.get('opponent')).toBe(String(b.id));
    await expect(a.page.getByTestId('loading')).toHaveCount(0);
    const rows = a.page.getByTestId('versus-row');
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText(b.player.name);
    await expect(rows.first().getByTestId('versus-outcome')).toHaveText('Win');
    await expect(rows.first().getByTestId('versus-score')).toHaveText(`${points} - 0`);
    await expect(rows.first().locator('.vh-date')).toHaveText(/\S/);
    await expect(a.page.getByText(c.player.name)).toHaveCount(0);
    const historyHtml = await a.page.content();
    for (const friend of [b, c]) expect(historyHtml).not.toContain(friend.player.email);

    // A friend A never battled: the filtered history is empty although A has battles.
    await openFriends(a.page);
    await a.page.getByRole('button', { name: `Battle history with ${d.player.name}`, exact: true }).click();
    await expect(a.page).toHaveURL(new RegExp(`/versus/history\\?opponent=${d.id}$`));
    await expect(a.page.getByTestId('loading')).toHaveCount(0);
    await expect(a.page.getByText('No battles yet.')).toBeVisible();
    await expect(a.page.getByTestId('versus-row')).toHaveCount(0);
});

// --- stubbed (fixtures/friends.json: Alex Winger 12, Jo Striker 15) ----------------------------------------------

/** Opens /friends on a stubbed API whose challenge answers `invite`. */
async function openStubbedFriends(page: Page, invite: Stub): Promise<void> {
    await stubApi(page, signedInStubs({ 'POST /api/versus/invites': invite }));
    await page.goto('/friends');
    await expect(page.getByTestId('loading')).toHaveCount(0);
    await expect(friendRow(page, 'Jo Striker')).toBeVisible();
}

const REFUSALS: { status: number; message: string; reason?: string }[] = [
    { status: 409, message: 'Jo Striker is offline.', reason: 'offline' },
    { status: 409, message: 'Jo Striker is busy.', reason: 'busy' },
    { status: 409, message: 'Jo Striker is in a battle.', reason: 'in_battle' },
    { status: 409, message: 'You already have a challenge waiting.' },
    { status: 409, message: 'You are in a battle.' },
    { status: 404, message: 'No player found.' },
];

for (const refusal of REFUSALS) {
    test(`stubbed: a ${refusal.status} "${refusal.message}" shows under Jo Striker's row only, and the player stays on /friends`, async ({ page }) => {
        const json = refusal.reason ? { message: refusal.message, reason: refusal.reason } : { message: refusal.message };
        await openStubbedFriends(page, { status: refusal.status, json });

        const request = await battle(page, 'Jo Striker');
        expect(request.postDataJSON()).toEqual({ player: '15' });
        await expect(battleError(page, 'Jo Striker')).toHaveText(refusal.message);
        await expect(battleError(page, 'Jo Striker')).toHaveAttribute('role', 'alert');
        await expect(battleError(page, 'Alex Winger')).toHaveCount(0);
        await expect(inviteBanner(page)).toHaveCount(0);
        await expect(page).toHaveURL(/\/friends$/);
    });
}

test.describe('stubbed: too many challenges', () => {
    test.use({ allowProblems: [{ method: 'POST', path: '/api/versus/invites', status: 429 }] });

    test('a 429 shows "Too Many Attempts." under the row, and the player stays on /friends', async ({ page }) => {
        await openStubbedFriends(page, { status: 429, json: { message: 'Too Many Attempts.' } });
        await battle(page, 'Jo Striker');
        await expect(battleError(page, 'Jo Striker')).toHaveText('Too Many Attempts.');
        await expect(battleError(page, 'Alex Winger')).toHaveCount(0);
        await expect(page).toHaveURL(/\/friends$/);
    });
});

test('stubbed: a refusal on one friend goes when Battle on another friend is clicked', async ({ page }) => {
    await openStubbedFriends(page, { status: 409, json: { message: 'You already have a challenge waiting.' } });
    await battle(page, 'Jo Striker');
    await expect(battleError(page, 'Jo Striker')).toBeVisible();
    await battle(page, 'Alex Winger');
    await expect(battleError(page, 'Alex Winger')).toHaveText('You already have a challenge waiting.');
    await expect(battleError(page, 'Jo Striker')).toHaveCount(0);
});

test('stubbed: History opens /versus/history?opponent=<friend id>', async ({ page }) => {
    await stubApi(
        page,
        signedInStubs({
            'GET /api/me/versus': { json: { data: [], current_page: 1, last_page: 1, per_page: 10, total: 0 } },
        }),
    );
    await page.goto('/friends');
    await expect(page.getByTestId('loading')).toHaveCount(0);
    await page.getByRole('button', { name: 'Battle history with Jo Striker', exact: true }).click();
    await expect(page).toHaveURL(/\/versus\/history\?opponent=15$/);
    await expect(page.getByText('No battles yet.')).toBeVisible();
});
