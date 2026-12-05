import type { Page } from '@playwright/test';
import {
    apiCall,
    befriend,
    E2E_DOMAIN,
    expect,
    expectOnline,
    fakeRealtime,
    fixture,
    friendsBadge,
    friendsLink,
    gamesLink,
    openFriendsTab,
    playerId,
    register,
    registerOnline,
    routerPush,
    sendFriendRequest,
    signedInNoGameStubs,
    stubApi,
    test,
    type FakeRealtime,
    type Player,
    type Stub,
    type Stubs,
} from './support';

// Friends of issues #36 and #72 (pages/Friends.vue, stores/friends.ts, the nav's Friends link and badge in
// AppShell.vue). Real API: every test registers its own players, the others in browser contexts of their own (the
// otherPlayer and newPlayerPage fixtures close them after the test). The badge count is read once per app load, set from
// the Incoming list when /friends opens, lowered by the player's own actions in this tab, and read again
// (GET /api/friends/requests/count) on every `friends.changed` event of the player's channel and on every join of it,
// the first included. The lists of an open /friends page are live too: the page reads them again, quietly, on the same
// two. A test that reloads a receiver's page after a request first waits for the badge the live event raised, one
// request at a time (requestLive): no event then lands after the reload and reads the count again. A test that needs a
// page which hears nothing (its lists go stale on purpose) gives it the fake websocket (fakeRealtime) before it loads.
// The last block plays what the real stack cannot hold still on a stubbed API and a fake websocket (stubApi,
// fakeRealtime): reads in flight while the player answers a request or the Friends page sets the badge, the joins of
// the channel and a reconnect on /friends.

/** The toast with this text. */
function toast(page: Page, text: string) {
    return page.getByRole('status').filter({ hasText: text });
}

/** A section of the Requests tab ("Incoming", "Outgoing"). */
function section(page: Page, name: 'Incoming' | 'Outgoing') {
    return page.getByRole('region', { name, exact: true });
}

/** The row of this player in a list (a friend, an incoming or an outgoing request). */
function row(scope: Page | ReturnType<typeof section>, name: string) {
    return scope.getByRole('listitem').filter({ hasText: name });
}

/** The Friends tab's panel. */
function friendsPanel(page: Page) {
    return page.getByRole('tabpanel', { name: 'Friends', exact: true });
}

/** Opens /friends through the nav (or reloads it) and waits until the page and the badge count have loaded. */
async function openFriends(page: Page, reload = false): Promise<void> {
    if (reload) {
        await reloadOn(page, '/friends');
    } else {
        await friendsLink(page).click();
    }
    await expect(page).toHaveURL(/\/friends$/);
    await expect(page.getByRole('tab', { name: 'Friends', exact: true })).toBeVisible();
    await expect(page.getByTestId('loading')).toHaveCount(0);
}

/**
 * Reloads the app on `path` and waits for `reads` answers of the badge count: 1 the read on mount, 2 also the read on
 * the first join of the player's channel (an online page, `watchLive`).
 */
async function reloadOn(page: Page, path: string, reads: 1 | 2 = 1): Promise<void> {
    let seen = 0;
    const counted = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/friends/requests/count' && r.status() === 200 && ++seen === reads);
    await page.goto(path);
    await counted;
}

/** `from` sends a request to `to` by email; the API answers 201. */
async function request(from: Page, to: Player): Promise<void> {
    const answer = await sendFriendRequest(from, to.email);
    expect(answer.status(), `request from the page to ${to.email}`).toBe(201);
    await expect(row(section(from, 'Outgoing'), to.name)).toBeVisible();
}

/**
 * `from` sends `to` a request by email and `to`'s badge rises live to `count`: the request's `friends.changed` has
 * arrived on `toPage` (online: `registerOnline`, or `watchLive` before it loaded and `expectOnline`) and the count read
 * it started has answered. One request at a time, so each badge value belongs to the request just sent.
 */
async function requestLive(from: Page, to: Player, toPage: Page, count: number): Promise<void> {
    await request(from, to);
    await expect(friendsBadge(toPage)).toHaveText(String(count));
}

/** Accepts or declines the incoming request of `name` and waits for the API's answer. */
async function respond(page: Page, name: string, action: 'Accept' | 'Decline'): Promise<void> {
    const answered = page.waitForResponse((r) => r.request().method() === 'POST' && /\/api\/friends\/requests\/\d+\/(accept|decline)$/.test(new URL(r.url()).pathname));
    await row(section(page, 'Incoming'), name).getByRole('button', { name: action }).click();
    expect((await answered).status()).toBe(200);
    await expect(row(section(page, 'Incoming'), name)).toHaveCount(0);
}

/** Cancels the outgoing request to `name` and waits for the API's answer. */
async function cancelOutgoing(page: Page, name: string): Promise<void> {
    const answered = page.waitForResponse((r) => r.request().method() === 'DELETE' && /\/api\/friends\/requests\/\d+$/.test(new URL(r.url()).pathname));
    await row(section(page, 'Outgoing'), name).getByRole('button', { name: 'Cancel' }).click();
    expect((await answered).status()).toBe(204);
}

/** Marks the page's document: a reload or a full navigation would drop the mark (`expectNotReloaded`). */
async function markDocument(page: Page): Promise<void> {
    await page.evaluate(() => ((window as unknown as { footyKept?: boolean }).footyKept = true));
}

async function expectNotReloaded(page: Page): Promise<void> {
    expect(await page.evaluate(() => (window as unknown as { footyKept?: boolean }).footyKept), 'the page was not reloaded').toBe(true);
}

interface RequestLists {
    incoming: { user: { name: string } }[];
    outgoing: { user: { name: string } }[];
}

/**
 * The Requests tab (the one shown) and the badge hold what the server answers the page's player: Incoming and Outgoing
 * row for row as in GET /api/friends/requests, the badge as many as Incoming and GET /api/friends/requests/count.
 */
async function expectServerState(page: Page): Promise<void> {
    const lists = await apiCall<RequestLists>(page, 'GET', '/friends/requests');
    expect(lists.status, 'GET /api/friends/requests').toBe(200);
    const count = await apiCall<{ incoming: number }>(page, 'GET', '/friends/requests/count');
    expect(count.json.incoming, 'the count and the Incoming list of the server').toBe(lists.json.incoming.length);
    for (const [name, requests] of [['Incoming', lists.json.incoming], ['Outgoing', lists.json.outgoing]] as const) {
        const rows = section(page, name).getByRole('listitem');
        await expect(rows).toHaveCount(requests.length);
        for (const [i, r] of requests.entries()) await expect(rows.nth(i)).toContainText(r.user.name);
    }
    if (count.json.incoming === 0) {
        await expect(friendsBadge(page)).toHaveCount(0);
    } else {
        await expect(friendsBadge(page)).toHaveText(String(count.json.incoming));
    }
}

test('/friends opens on the Friends tab with the empty text', async ({ page }) => {
    await register(page);
    await openFriends(page);

    await expect(page.getByRole('heading', { name: 'Friends', level: 1 })).toBeVisible();
    await expect(page.getByRole('tab', { name: 'Friends', exact: true })).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByRole('tab', { name: 'Requests', exact: true })).toHaveAttribute('aria-selected', 'false');
    await expect(friendsPanel(page)).toContainText('No friends yet. Send a request from Requests.');

    await openFriendsTab(page, 'Requests');
    await expect(section(page, 'Incoming')).toContainText('No incoming requests.');
    await expect(section(page, 'Outgoing')).toContainText('No outgoing requests.');
    await expect(page.getByLabel('Email or player id')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Send request' })).toBeVisible();
});

test('a player with no request has no badge, before and after a reload', async ({ page }) => {
    await register(page);
    await expect(friendsLink(page)).toHaveAccessibleName('Friends');
    await expect(friendsBadge(page)).toHaveCount(0);

    await reloadOn(page, '/leaderboard');
    await expect(friendsLink(page)).toBeVisible();
    await expect(friendsBadge(page)).toHaveCount(0);
});

test('a request that arrives while the player is on /games raises the badge live, without a reload', async ({ page, otherPlayer }) => {
    const { player: me } = await registerOnline(page);
    await gamesLink(page.getByTestId('app-nav')).click();
    await expect(page).toHaveURL(/\/games$/);
    await expect(friendsBadge(page)).toHaveCount(0);
    await expect(friendsLink(page)).toHaveAccessibleName('Friends');
    // A mark on this document: a reload or a full navigation would drop it.
    await page.evaluate(() => ((window as unknown as { footyKept?: boolean }).footyKept = true));
    const counted = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/friends/requests/count' && r.status() === 200);

    const other = await otherPlayer();
    await request(other.page, me);

    await counted;
    await expect(friendsBadge(page)).toHaveText('1');
    await expect(friendsLink(page)).toHaveAccessibleName('Friends, 1 pending request');
    await expect(page).toHaveURL(/\/games$/);
    expect(await page.evaluate(() => (window as unknown as { footyKept?: boolean }).footyKept), 'the page was not reloaded').toBe(true);
});

test('send by email (any case, padded): toast and Outgoing; the receiver’s badge rises live, stays after a reload, and the request shows', async ({
    page,
    newPlayerPage,
}) => {
    const me = await register(page);
    const other = await newPlayerPage();

    const answer = await sendFriendRequest(page, `  ${other.player.email.toUpperCase()}  `);
    expect(answer.status()).toBe(201);
    await expect(toast(page, 'Request sent.')).toBeVisible();
    await expect(row(section(page, 'Outgoing'), other.player.name)).toBeVisible();
    await expect(page.getByLabel('Email or player id')).toHaveValue('');
    // Sending changes no badge of the sender.
    await expect(friendsBadge(page)).toHaveCount(0);

    // Live first: the receiver's notification has arrived before the reload reads the count.
    await expect(friendsBadge(other.page)).toHaveText('1');
    await reloadOn(other.page, '/');
    await expect(friendsBadge(other.page)).toHaveText('1');
    await expect(friendsLink(other.page)).toHaveAccessibleName('Friends, 1 pending request');
    await openFriends(other.page);
    await openFriendsTab(other.page, 'Requests');
    const incoming = row(section(other.page, 'Incoming'), me.name);
    await expect(incoming.getByRole('button', { name: 'Accept' })).toBeVisible();
    await expect(incoming.getByRole('button', { name: 'Decline' })).toBeVisible();
    // No other player's email shows anywhere.
    await expect(other.page.getByText(me.email)).toHaveCount(0);
});

test('send by the player id shown on the other player’s Account page', async ({ page, otherPlayer }) => {
    await register(page);
    const other = await otherPlayer();

    await other.page.getByTestId('app-nav').getByRole('link', { name: 'Account' }).click();
    const id = (await other.page.getByTestId('account-id').textContent())?.trim() ?? '';
    expect(id).toMatch(/^\d+$/);
    expect(Number(id)).toBe(await playerId(other.page));

    const answer = await sendFriendRequest(page, id);
    expect(answer.status()).toBe(201);
    await expect(toast(page, 'Request sent.')).toBeVisible();
    await expect(row(section(page, 'Outgoing'), other.player.name)).toBeVisible();
});

test('an unknown email, your own email and your own id show the error under the input and add nothing', async ({ page }) => {
    const me = await register(page);
    const input = () => page.getByLabel('Email or player id');
    const error = page.getByTestId('field-error');

    const unknown = await sendFriendRequest(page, `nobody-${Date.now()}@${E2E_DOMAIN}`);
    expect(unknown.status()).toBe(422);
    await expect(error).toHaveText('No player matches that email or id.');
    await expect(input()).toHaveAttribute('aria-invalid', 'true');
    await expect(section(page, 'Outgoing')).toContainText('No outgoing requests.');
    await expect(section(page, 'Outgoing').getByRole('listitem')).toHaveCount(0);

    // Typing clears the error.
    await input().fill('x');
    await expect(error).toHaveCount(0);

    const ownEmail = await sendFriendRequest(page, me.email);
    expect(ownEmail.status()).toBe(422);
    await expect(error).toHaveText('You cannot add yourself.');

    const ownId = await sendFriendRequest(page, await playerId(page));
    expect(ownId.status()).toBe(422);
    await expect(error).toHaveText('You cannot add yourself.');
    await expect(section(page, 'Outgoing').getByRole('listitem')).toHaveCount(0);
});

test('an empty form asks for an email or player id, a player id too long for any player matches no player', async ({ page }) => {
    await register(page);
    const error = page.getByTestId('field-error');

    const empty = await sendFriendRequest(page, '');
    expect(empty.status()).toBe(422);
    await expect(error).toHaveText('Enter an email or player id.');

    const tooLong = await sendFriendRequest(page, '9'.repeat(25));
    expect(tooLong.status()).toBe(422);
    await expect(error).toHaveText('No player matches that email or id.');
    await expect(section(page, 'Outgoing').getByRole('listitem')).toHaveCount(0);
});

test('three requests: badge 1, 2 and 3 live, 3 after a reload, then 2, 1 and none as they are accepted and declined', async ({ page, otherPlayer }) => {
    const { player: me } = await registerOnline(page);
    const senders = [await otherPlayer(), await otherPlayer(), await otherPlayer()];
    for (const [i, s] of senders.entries()) await requestLive(s.page, me, page, i + 1);
    await expect(friendsLink(page)).toHaveAccessibleName('Friends, 3 pending requests');

    await reloadOn(page, '/');
    await expect(friendsBadge(page)).toHaveText('3');
    await expect(friendsLink(page)).toHaveAccessibleName('Friends, 3 pending requests');

    await openFriends(page);
    await openFriendsTab(page, 'Requests');
    await expect(section(page, 'Incoming').getByRole('listitem')).toHaveCount(3);

    await respond(page, senders[0].player.name, 'Accept');
    await expect(toast(page, `You are now friends with ${senders[0].player.name}.`)).toBeVisible();
    await expect(friendsBadge(page)).toHaveText('2');
    await expect(friendsLink(page)).toHaveAccessibleName('Friends, 2 pending requests');

    await respond(page, senders[1].player.name, 'Decline');
    await expect(toast(page, 'Request declined.')).toBeVisible();
    await expect(friendsBadge(page)).toHaveText('1');

    await respond(page, senders[2].player.name, 'Accept');
    await expect(friendsBadge(page)).toHaveCount(0);
    await expect(friendsLink(page)).toHaveAccessibleName('Friends');
    await expect(section(page, 'Incoming')).toContainText('No incoming requests.');

    await openFriendsTab(page, 'Friends');
    const panel = friendsPanel(page);
    await expect(panel.getByRole('listitem')).toHaveCount(2);
    for (const s of [senders[0], senders[2]]) {
        await expect(row(panel, s.player.name)).toContainText(`Player id ${await playerId(s.page)}`);
    }
    await expect(row(panel, senders[1].player.name)).toHaveCount(0);

    // After a reload the badge stays gone (the server agrees).
    await reloadOn(page, '/friends');
    await expect(friendsBadge(page)).toHaveCount(0);
});

test('sending to a player who already asked you accepts that request and lowers the badge', async ({ page, otherPlayer }) => {
    const { player: me } = await registerOnline(page);
    const other = await otherPlayer();
    await requestLive(other.page, me, page, 1);

    await reloadOn(page, '/');
    await expect(friendsBadge(page)).toHaveText('1');

    const answer = await sendFriendRequest(page, other.player.email);
    expect(answer.status()).toBe(200);
    await expect(toast(page, `You are now friends with ${other.player.name}.`)).toBeVisible();
    await expect(friendsBadge(page)).toHaveCount(0);
    await expect(row(section(page, 'Incoming'), other.player.name)).toHaveCount(0);
    await expect(section(page, 'Outgoing').getByRole('listitem')).toHaveCount(0);

    await openFriendsTab(page, 'Friends');
    await expect(row(friendsPanel(page), other.player.name)).toBeVisible();
});

test('cancelling an outgoing request removes it and changes no badge', async ({ page, otherPlayer }) => {
    await register(page);
    const other = await otherPlayer();
    await request(page, other.player);

    const cancelled = page.waitForResponse((r) => r.request().method() === 'DELETE' && /\/api\/friends\/requests\/\d+$/.test(new URL(r.url()).pathname));
    await row(section(page, 'Outgoing'), other.player.name).getByRole('button', { name: 'Cancel' }).click();
    expect((await cancelled).status()).toBe(204);
    await expect(toast(page, 'Request cancelled.')).toBeVisible();
    await expect(section(page, 'Outgoing')).toContainText('No outgoing requests.');
    await expect(friendsBadge(page)).toHaveCount(0);

    await reloadOn(other.page, '/');
    await expect(friendsBadge(other.page)).toHaveCount(0);
});

/** Makes the player on `page` (online) and the other player friends (the other sends, the page accepts) and shows the Friends tab. */
async function becomeFriends(page: Page, me: Player, other: { page: Page; player: Player }): Promise<void> {
    await requestLive(other.page, me, page, 1);
    await openFriends(page, true);
    await openFriendsTab(page, 'Requests');
    await respond(page, other.player.name, 'Accept');
    await openFriendsTab(page, 'Friends');
}

test('Remove asks first: Cancel keeps the friend and sends nothing, Remove drops them on both sides', async ({ page, otherPlayer }) => {
    const { player: me } = await registerOnline(page);
    const other = await otherPlayer();
    await becomeFriends(page, me, other);

    let deletes = 0;
    page.on('request', (r) => {
        if (r.method() === 'DELETE' && /\/api\/friends\/\d+$/.test(new URL(r.url()).pathname)) deletes++;
    });
    const friend = row(friendsPanel(page), other.player.name);
    const remove = friend.getByRole('button', { name: `Remove ${other.player.name}`, exact: true });
    await remove.click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toContainText(`Remove ${other.player.name} from your friends?`);
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(friend).toBeVisible();
    expect(deletes, 'DELETE /api/friends/{user} after Cancel').toBe(0);

    await remove.click();
    const removed = page.waitForResponse((r) => r.request().method() === 'DELETE' && /\/api\/friends\/\d+$/.test(new URL(r.url()).pathname));
    await page.getByRole('dialog').getByRole('button', { name: 'Remove', exact: true }).click();
    expect((await removed).status()).toBe(204);
    expect(deletes, 'DELETE /api/friends/{user} after confirming').toBe(1);
    await expect(toast(page, `${other.player.name} is no longer your friend.`)).toBeVisible();
    await expect(friend).toHaveCount(0);
    await expect(friendsPanel(page)).toContainText('No friends yet. Send a request from Requests.');

    await openFriends(other.page, true);
    await expect(row(friendsPanel(other.page), me.name)).toHaveCount(0);
    await expect(friendsPanel(other.page)).toContainText('No friends yet. Send a request from Requests.');
});

test('a friend row has three icon buttons, Battle, Battle history and Remove, and the Remove icon is red', async ({ page, otherPlayer }) => {
    const { player: me } = await registerOnline(page);
    const other = await otherPlayer();
    await becomeFriends(page, me, other);

    const name = other.player.name;
    const friend = row(friendsPanel(page), name);
    const buttons = friend.getByRole('button');
    await expect(buttons).toHaveCount(3);
    const names = await buttons.evaluateAll((els) => els.map((el) => [el.tagName, el.getAttribute('aria-label'), el.textContent?.trim() ?? '']));
    expect(names).toEqual([
        ['BUTTON', `Battle ${name}`, ''],
        ['BUTTON', `Battle history with ${name}`, ''],
        ['BUTTON', `Remove ${name}`, ''],
    ]);
    await expect(friendsPanel(page).getByRole('button', { name: 'Remove', exact: true })).toHaveCount(0);

    // The trash icon draws with the button's colour (currentColor): the --c-red token, read from the page.
    const colours = await friend.getByRole('button', { name: `Remove ${name}`, exact: true }).evaluate((button) => {
        const probe = document.createElement('span');
        probe.style.color = 'var(--c-red)';
        document.body.append(probe);
        const red = getComputedStyle(probe).color;
        probe.remove();
        const svg = button.querySelector('svg');
        return { red, icon: svg ? getComputedStyle(svg).color : null, stroke: svg?.getAttribute('stroke') ?? null };
    });
    expect(colours.icon).toBe(colours.red);
    expect(colours.stroke).toBe('currentColor');
    const battleIcon = await friend.getByRole('button', { name: `Battle ${name}`, exact: true }).evaluate((b) => {
        const svg = b.querySelector('svg');
        return svg ? getComputedStyle(svg).color : null;
    });
    expect(battleIcon, 'only Remove is red').not.toBe(colours.red);
});

test.describe('the open Friends page is live', () => {
    test('Incoming: a request that arrives shows with the badge, and goes when the sender cancels it, without a reload', async ({ page, newPlayerPage }) => {
        const { player: me } = await registerOnline(page);
        await openFriends(page);
        await openFriendsTab(page, 'Requests');
        await expect(friendsBadge(page)).toHaveCount(0);
        // The read is quiet: no skeleton, the tab and what is typed stay.
        await page.getByLabel('Email or player id').fill('half typed');
        await markDocument(page);

        const a = await newPlayerPage();
        await request(a.page, me);
        await expect(row(section(page, 'Incoming'), a.player.name)).toBeVisible();
        await expect(friendsBadge(page)).toHaveText('1');
        await expect(friendsLink(page)).toHaveAccessibleName('Friends, 1 pending request');
        await expectServerState(page);
        await expect(page.getByTestId('loading')).toHaveCount(0);
        await expect(page.getByRole('tab', { name: 'Requests', exact: true })).toHaveAttribute('aria-selected', 'true');
        await expect(page.getByLabel('Email or player id')).toHaveValue('half typed');

        await cancelOutgoing(a.page, me.name);
        await expect(row(section(page, 'Incoming'), a.player.name)).toHaveCount(0);
        await expect(friendsBadge(page)).toHaveCount(0);
        await expect(section(page, 'Incoming')).toContainText('No incoming requests.');
        await expectServerState(page);
        await expectNotReloaded(page);
    });

    test('Outgoing: when the other player accepts, the request goes and they show under Friends, without a reload', async ({ page, newPlayerPage }) => {
        const { player: me } = await registerOnline(page);
        const b = await newPlayerPage();
        await request(page, b.player);
        await markDocument(page);

        await openFriends(b.page);
        await openFriendsTab(b.page, 'Requests');
        await respond(b.page, me.name, 'Accept');

        await expect(row(section(page, 'Outgoing'), b.player.name)).toHaveCount(0);
        await expectServerState(page);
        await openFriendsTab(page, 'Friends');
        await expect(row(friendsPanel(page), b.player.name)).toContainText(`Player id ${b.id}`);
        await expectNotReloaded(page);
    });

    test('Outgoing: when the other player declines, the request goes without a reload, and the sender gets no notification', async ({
        page,
        newPlayerPage,
    }) => {
        const { player: me } = await registerOnline(page);
        const b = await newPlayerPage();
        await request(page, b.player);
        await markDocument(page);

        await openFriends(b.page);
        await openFriendsTab(b.page, 'Requests');
        await respond(b.page, me.name, 'Decline');

        await expect(row(section(page, 'Outgoing'), b.player.name)).toHaveCount(0);
        await expect(section(page, 'Outgoing')).toContainText('No outgoing requests.');
        await expectServerState(page);
        const notifications = await apiCall<{ data: unknown[]; unread: number }>(page, 'GET', '/notifications');
        expect(notifications.json.data, 'the sender’s notifications after a decline').toEqual([]);
        await openFriendsTab(page, 'Friends');
        await expect(friendsPanel(page)).toContainText('No friends yet. Send a request from Requests.');
        await expectNotReloaded(page);
    });

    test('Friends: a friendship made elsewhere shows, and goes when the other player removes it, without a reload', async ({ page, newPlayerPage }) => {
        const me = { page, ...(await registerOnline(page)) };
        const a = await newPlayerPage();
        await openFriends(page);
        await expect(friendsPanel(page)).toContainText('No friends yet. Send a request from Requests.');
        await markDocument(page);

        await befriend(a, me);
        await expect(row(friendsPanel(page), a.player.name)).toBeVisible();

        await openFriends(a.page);
        await row(friendsPanel(a.page), me.player.name).getByRole('button', { name: `Remove ${me.player.name}`, exact: true }).click();
        const removed = a.page.waitForResponse((r) => r.request().method() === 'DELETE' && /\/api\/friends\/\d+$/.test(new URL(r.url()).pathname));
        await a.page.getByRole('dialog').getByRole('button', { name: 'Remove', exact: true }).click();
        expect((await removed).status()).toBe(204);

        await expect(row(friendsPanel(page), a.player.name)).toHaveCount(0);
        await expect(friendsPanel(page)).toContainText('No friends yet. Send a request from Requests.');
        expect((await apiCall<{ friends: unknown[] }>(page, 'GET', '/friends')).json.friends).toEqual([]);
        await openFriendsTab(page, 'Requests');
        await expectServerState(page);
        await expectNotReloaded(page);
    });
});

test('while an Accept is in flight both Accept and Decline of that request are locked; the friend shows after the answer', async ({ page, otherPlayer }) => {
    const { player: me } = await registerOnline(page);
    const other = await otherPlayer();
    await requestLive(other.page, me, page, 1);

    let release!: () => void;
    const held = new Promise<void>((resolve) => (release = resolve));
    await page.route(/\/api\/friends\/requests\/\d+\/accept$/, async (route) => {
        await held;
        await route.continue();
    });

    await openFriends(page, true);
    await openFriendsTab(page, 'Requests');
    await expect(friendsBadge(page)).toHaveText('1');
    const incoming = row(section(page, 'Incoming'), other.player.name);
    await incoming.getByRole('button', { name: 'Accept' }).click();
    await expect(incoming.getByRole('button', { name: 'Accept' })).toHaveAttribute('aria-busy', 'true');
    await expect(incoming.getByRole('button', { name: 'Decline' })).toBeDisabled();

    const answered = page.waitForResponse((r) => r.request().method() === 'POST' && /\/api\/friends\/requests\/\d+\/accept$/.test(new URL(r.url()).pathname));
    release();
    expect((await answered).status()).toBe(200);
    await expect(toast(page, `You are now friends with ${other.player.name}.`)).toBeVisible();
    await expect(incoming).toHaveCount(0);
    await expect(friendsBadge(page)).toHaveCount(0);
    await openFriendsTab(page, 'Friends');
    await expect(row(friendsPanel(page), other.player.name)).toBeVisible();
});

test('Accept on a request already accepted in another tab: "Request not found.", and the friend shows without a reload', async ({ page, otherPlayer }) => {
    // This tab hears nothing (the fake websocket), so its Incoming list still holds the request the other tab accepts.
    await fakeRealtime(page);
    const me = await register(page);
    const other = await otherPlayer();
    await request(other.page, me);

    await openFriends(page, true);
    await openFriendsTab(page, 'Requests');
    await expect(friendsBadge(page)).toHaveText('1');

    // The same player accepts it in a second tab of the same session.
    const tab2 = await page.context().newPage();
    await tab2.goto('/friends');
    await openFriendsTab(tab2, 'Requests');
    await respond(tab2, other.player.name, 'Accept');
    await tab2.close();

    const answered = page.waitForResponse((r) => r.request().method() === 'POST' && /\/api\/friends\/requests\/\d+\/accept$/.test(new URL(r.url()).pathname));
    await row(section(page, 'Incoming'), other.player.name).getByRole('button', { name: 'Accept' }).click();
    expect((await answered).status()).toBe(404);
    await expect(toast(page, 'Request not found.')).toBeVisible();
    await expect(row(section(page, 'Incoming'), other.player.name)).toHaveCount(0);
    await expect(friendsBadge(page)).toHaveCount(0);

    await openFriendsTab(page, 'Friends');
    await expect(row(friendsPanel(page), other.player.name)).toBeVisible();
});

test('Cancel on a request the other player has accepted meanwhile: "Request not found.", and the friend shows without a reload', async ({ page, otherPlayer }) => {
    // This tab hears nothing (the fake websocket), so its Outgoing list still holds the request the other player accepts.
    await fakeRealtime(page);
    const me = await register(page);
    const other = await otherPlayer();
    await request(page, other.player);

    await openFriends(other.page, true);
    await openFriendsTab(other.page, 'Requests');
    await respond(other.page, me.name, 'Accept');

    const cancelled = page.waitForResponse((r) => r.request().method() === 'DELETE' && /\/api\/friends\/requests\/\d+$/.test(new URL(r.url()).pathname));
    await row(section(page, 'Outgoing'), other.player.name).getByRole('button', { name: 'Cancel' }).click();
    expect((await cancelled).status()).toBe(404);
    await expect(toast(page, 'Request not found.')).toBeVisible();
    await expect(section(page, 'Outgoing')).toContainText('No outgoing requests.');
    await expect(friendsBadge(page)).toHaveCount(0);

    await openFriendsTab(page, 'Friends');
    await expect(row(friendsPanel(page), other.player.name)).toBeVisible();
});

test('a request that arrives after the page loaded shows under Incoming and raises the badge to 2; a send that accepts it lowers it to 1', async ({
    page,
    otherPlayer,
}) => {
    const { player: me } = await registerOnline(page);
    const counted = await otherPlayer();
    await requestLive(counted.page, me, page, 1);

    await openFriends(page, true);
    await expect(friendsBadge(page)).toHaveText('1');
    await expectOnline(page);
    await openFriendsTab(page, 'Requests');

    const late = await otherPlayer();
    await requestLive(late.page, me, page, 2);
    await expect(friendsLink(page)).toHaveAccessibleName('Friends, 2 pending requests');
    await expect(row(section(page, 'Incoming'), late.player.name)).toBeVisible();

    const answer = await sendFriendRequest(page, late.player.email);
    expect(answer.status()).toBe(200);
    await expect(toast(page, `You are now friends with ${late.player.name}.`)).toBeVisible();
    await expect(friendsBadge(page)).toHaveText('1');
    await expect(row(section(page, 'Incoming'), late.player.name)).toHaveCount(0);
    await expect(row(section(page, 'Incoming'), counted.player.name)).toBeVisible();

    await openFriendsTab(page, 'Friends');
    await expect(row(friendsPanel(page), late.player.name)).toBeVisible();

    // The server agrees after a reload: one request (the counted one) is still pending.
    await reloadOn(page, '/friends');
    await expect(friendsBadge(page)).toHaveText('1');
});

test('opening /friends sets the badge from the Incoming list it loads, without reading the count again', async ({ page, otherPlayer }) => {
    // This page hears nothing (the fake websocket): the badge keeps what it read on load until /friends sets it.
    await fakeRealtime(page);
    const me = await register(page);
    const stays = await otherPlayer();
    const leaves = await otherPlayer();
    await request(stays.page, me);
    await request(leaves.page, me);

    // The count is read on mount and on the first join: both have answered before the counting starts.
    await reloadOn(page, '/', 2);
    await expect(friendsBadge(page)).toHaveText('2');
    let counts = 0;
    page.on('request', (r) => {
        if (new URL(r.url()).pathname === '/api/friends/requests/count') counts++;
    });

    // One sender cancels after the badge was read and before the player opens /friends.
    await cancelOutgoing(leaves.page, me.name);

    await openFriends(page);
    await expect(friendsBadge(page)).toHaveText('1');
    await expect(friendsLink(page)).toHaveAccessibleName('Friends, 1 pending request');
    await openFriendsTab(page, 'Requests');
    await expect(section(page, 'Incoming').getByRole('listitem')).toHaveCount(1);
    await expect(row(section(page, 'Incoming'), stays.player.name)).toBeVisible();

    await respond(page, stays.player.name, 'Accept');
    await expect(friendsBadge(page)).toHaveCount(0);
    await expect(friendsLink(page)).toHaveAccessibleName('Friends');
    await expect(section(page, 'Incoming')).toContainText('No incoming requests.');
    expect(counts, 'GET /api/friends/requests/count after the app load and the first join').toBe(0);
});

/** A pending incoming request as GET /api/friends/requests lists it. */
interface StubRequest {
    id: number;
    status: string;
    direction: string;
    created_at: string;
    user: { id: number; name: string };
}

function incomingRequest(id: number, userId: number, name: string): StubRequest {
    return { id, status: 'pending', direction: 'incoming', created_at: '2026-01-15T19:30:00+00:00', user: { id: userId, name } };
}

const PAT = fixture<{ incoming: StubRequest[] }>('friend-requests.json').incoming[0];
const KIM = incomingRequest(33, 23, 'Kim Keeper');
const ALI = incomingRequest(34, 24, 'Ali Libero');

/** `friends.changed` as the server pushes it on the player's channel. */
function changed(fake: FakeRealtime, change: 'sent' | 'accepted' | 'declined' | 'cancelled' | 'removed', requestId: number | null): Promise<void> {
    return fake.push('friends.changed', { change, request_id: requestId });
}

/** A promise a test resolves when it wants a held answer to go out. */
function gate(): { wait: Promise<void>; release: () => void } {
    let release!: () => void;
    const wait = new Promise<void>((resolve) => (release = resolve));
    return { wait, release };
}

/**
 * The stubbed server of the badge and live-list tests: the pending incoming requests, which the count and the list
 * answer (as they are when asked), the reads of both and the notification loads (one per join of the channel).
 * `holdNext()` holds the answer of the next count read until `release()`; `holdList()` holds the answer of the next list
 * read until the function it returns is called.
 */
function badgeApi(...pending: StubRequest[]) {
    const server = { incoming: pending, reads: 0, lists: 0, loads: 0, holding: false };
    let held: ReturnType<typeof gate> | null = null;
    let release = (): void => undefined;
    let heldList: ReturnType<typeof gate> | null = null;
    const stubs: Stubs = {
        'GET /api/friends/requests/count': async (): Promise<Stub> => {
            server.reads++;
            const answer = { json: { incoming: server.incoming.length } };
            if (held) {
                const { wait } = held;
                held = null;
                server.holding = true;
                await wait;
            }
            return answer;
        },
        'GET /api/friends/requests': async (): Promise<Stub> => {
            server.lists++;
            const answer = { json: { incoming: [...server.incoming], outgoing: [] } };
            if (heldList) {
                const { wait } = heldList;
                heldList = null;
                await wait;
            }
            return answer;
        },
        'GET /api/notifications': () => {
            server.loads++;
            return { json: fixture('notifications-empty.json') };
        },
    };
    return {
        server,
        stubs,
        add: (request: StubRequest): void => {
            server.incoming = [...server.incoming, request];
        },
        drop: (request: StubRequest): void => {
            server.incoming = server.incoming.filter((r) => r.id !== request.id);
        },
        holdNext: (): void => {
            held = gate();
            release = held.release;
        },
        release: (): void => release(),
        holdList: (): (() => void) => {
            heldList = gate();
            return heldList.release;
        },
    };
}

/**
 * The stub of POST /api/friends/requests/{id}/accept or /decline of `request`: the server answers it at once (the
 * request is no longer pending), the page gets the answer only when `wait` resolves. `asked()` tells whether it was
 * sent.
 */
function answerStub(api: ReturnType<typeof badgeApi>, request: StubRequest, status: 'accepted' | 'declined', wait: Promise<void> = Promise.resolve()) {
    let sent = false;
    const stub = async (): Promise<Stub> => {
        api.drop(request);
        sent = true;
        await wait;
        return { json: { request: { ...request, status } } };
    };
    return { stubs: { [`POST /api/friends/requests/${request.id}/${status === 'accepted' ? 'accept' : 'decline'}`]: stub }, asked: () => sent };
}

/** Opens /games on a stubbed page and waits for the shell's two count reads: on mount and on the first join. */
async function openGamesJoined(page: Page, api: ReturnType<typeof badgeApi>) {
    const fake = await fakeRealtime(page);
    await page.goto('/games');
    await expect.poll(() => api.server.loads, 'the list loaded on the first join').toBe(1);
    await expect.poll(() => api.server.reads, 'GET /api/friends/requests/count on mount and on the first join').toBe(2);
    return fake;
}

/** Opens the Requests tab of /friends on a joined stubbed page: one list read, none again for the join already made. */
async function openRequests(page: Page, api: ReturnType<typeof badgeApi>): Promise<void> {
    await openFriends(page);
    await openFriendsTab(page, 'Requests');
    expect(api.server.lists, 'GET /api/friends/requests on opening /friends').toBe(1);
}

/** Waits for the next answer of GET /api/friends/requests/count after `release()`, then a moment for it to be written. */
async function releaseCount(page: Page, api: ReturnType<typeof badgeApi>): Promise<void> {
    const late = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/friends/requests/count');
    api.release();
    await late;
    await page.waitForTimeout(300);
}

test.describe('the badge and the live lists on a stubbed API', () => {
    test('a count read in flight when the player accepts a request does not write the old count over the decrement', async ({ page }) => {
        // The server: Pat Sweeper's request is pending, a second one arrives.
        const api = badgeApi(PAT);
        const accept = answerStub(api, PAT, 'accepted');
        const unexpected = await stubApi(page, signedInNoGameStubs({ ...api.stubs, ...accept.stubs }));
        const fake = await openGamesJoined(page, api);
        await expect(friendsBadge(page)).toHaveText('1');
        // No count read in flight: the Friends page sets the badge from its Incoming list without reading again.
        await openRequests(page, api);
        await expect(friendsBadge(page)).toHaveText('1');
        const reads = api.server.reads;

        // A second request arrives live: the count read it starts is answered (2) before the accept commits, and held;
        // the page's own read of the lists, asked before the accept too, is held as well.
        api.add(KIM);
        api.holdNext();
        const releaseList = api.holdList();
        await changed(fake, 'sent', KIM.id);
        await expect.poll(() => api.server.holding, 'the count read is held').toBe(true);
        await expect.poll(() => api.server.lists, 'the page asked for the lists again').toBe(2);
        await expect(friendsBadge(page)).toHaveText('1');

        await section(page, 'Incoming').getByRole('button', { name: 'Accept' }).click();
        await expect(toast(page, `You are now friends with ${PAT.user.name}.`)).toBeVisible();
        // The accept discards the held read and reads the count again: the server's number after the accept.
        await expect.poll(() => api.server.reads, 'GET /api/friends/requests/count after the accept').toBe(reads + 2);
        await expect(friendsBadge(page)).toHaveText('1');

        // The held answer (2, from before the accept) lands and changes nothing.
        await releaseCount(page, api);
        await expect(friendsBadge(page)).toHaveText('1');

        // So do the held lists (Pat and Kim): the accepted request does not come back, the lists are read once more.
        releaseList();
        await expect(row(section(page, 'Incoming'), KIM.user.name)).toBeVisible();
        await expect.poll(() => api.server.lists, 'the lists read again after the accept').toBe(3);
        await expect(row(section(page, 'Incoming'), PAT.user.name)).toHaveCount(0);
        await expect(friendsBadge(page)).toHaveText('1');
        await expect(friendsLink(page)).toHaveAccessibleName('Friends, 1 pending request');
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('a count read in flight when the Friends page sets the badge from an older list is read again', async ({ page }) => {
        const api = badgeApi();
        const unexpected = await stubApi(page, signedInNoGameStubs(api.stubs));
        const fake = await openGamesJoined(page, api);
        await expect(friendsBadge(page)).toHaveCount(0);
        // The lists are read before the request below exists: no incoming request.
        const releaseList = api.holdList();
        await friendsLink(page).click();
        await expect.poll(() => api.server.lists, 'the Friends page asked for the lists').toBe(1);
        const reads = api.server.reads;

        // A request arrives live while the lists are in flight: its count read (1) is held.
        api.add(PAT);
        api.holdNext();
        await changed(fake, 'sent', PAT.id);
        await expect.poll(() => api.server.holding, 'the count read is held').toBe(true);

        // The lists answer none (set(0)): the read in flight no longer writes, and the count is read again. The read of
        // the lists the event asked for goes out after the first one, and is held here, so the badge is the count's.
        const releaseAgain = api.holdList();
        releaseList();
        await expect(page.getByTestId('loading')).toHaveCount(0);
        await expect.poll(() => api.server.reads, 'GET /api/friends/requests/count after the lists').toBeGreaterThanOrEqual(reads + 2);
        await expect(friendsBadge(page)).toHaveText('1');
        await expect.poll(() => api.server.lists, 'the lists read again for the event that came while they were in flight').toBe(2);
        await openFriendsTab(page, 'Requests');
        await expect(section(page, 'Incoming')).toContainText('No incoming requests.');

        releaseAgain();
        await expect(row(section(page, 'Incoming'), PAT.user.name)).toBeVisible();
        await releaseCount(page, api);
        await expect(friendsBadge(page)).toHaveText('1');
        await expect(friendsLink(page)).toHaveAccessibleName('Friends, 1 pending request');
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('a count read that answered after the lists were asked for is not overwritten by the older list', async ({ page }) => {
        const api = badgeApi(PAT, KIM);
        const unexpected = await stubApi(page, signedInNoGameStubs(api.stubs));
        const fake = await openGamesJoined(page, api);
        await expect(friendsBadge(page)).toHaveText('2');
        // The lists are read with the two requests pending; they answer after the third request was counted.
        const releaseList = api.holdList();
        await friendsLink(page).click();
        await expect.poll(() => api.server.lists, 'the Friends page asked for the lists').toBe(1);
        const reads = api.server.reads;

        // A third request arrives live: its count read answers 3 at once, while the lists are still in flight.
        api.add(ALI);
        await changed(fake, 'sent', ALI.id);
        await expect(friendsBadge(page)).toHaveText('3');
        expect(api.server.reads).toBe(reads + 1);

        // The lists answer 2 (set(2)): a count read started after they were asked for, so the count is read again. The
        // second read of the lists is held, so the badge is the count's.
        const releaseAgain = api.holdList();
        releaseList();
        await expect(page.getByTestId('loading')).toHaveCount(0);
        await expect.poll(() => api.server.reads, 'GET /api/friends/requests/count after the lists').toBeGreaterThanOrEqual(reads + 2);
        await expect(friendsBadge(page)).toHaveText('3');
        await expect(friendsLink(page)).toHaveAccessibleName('Friends, 3 pending requests');

        releaseAgain();
        await openFriendsTab(page, 'Requests');
        await expect(section(page, 'Incoming').getByRole('listitem')).toHaveCount(3);
        await expect(friendsBadge(page)).toHaveText('3');
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('a count read that answered while a Decline was in flight is not lowered from', async ({ page }) => {
        const api = badgeApi(PAT);
        const answered = gate();
        // The decline commits at once; its answer reaches the page only after answered.release().
        const decline = answerStub(api, PAT, 'declined', answered.wait);
        const unexpected = await stubApi(page, signedInNoGameStubs({ ...api.stubs, ...decline.stubs }));
        const fake = await openGamesJoined(page, api);
        await openRequests(page, api);
        await expect(friendsBadge(page)).toHaveText('1');
        const reads = api.server.reads;

        await section(page, 'Incoming').getByRole('button', { name: 'Decline' }).click();
        await expect.poll(decline.asked, 'the decline was sent').toBe(true);

        // A request arrives live after the decline committed: its count read answers 1 (the new request only). The
        // page's read of the lists is held, so the declined row is still there when the decline answers.
        api.add(KIM);
        const releaseList = api.holdList();
        await changed(fake, 'sent', KIM.id);
        await expect.poll(() => api.server.reads, 'GET /api/friends/requests/count on the live request').toBe(reads + 1);
        await expect(friendsBadge(page)).toHaveText('1');

        // The decline's answer lands (lower()): that read already held the decline, so the count is read again.
        answered.release();
        await expect(toast(page, 'Request declined.')).toBeVisible();
        await expect.poll(() => api.server.reads, 'GET /api/friends/requests/count after the decline').toBe(reads + 2);
        await expect(friendsBadge(page)).toHaveText('1');

        releaseList();
        await expect(row(section(page, 'Incoming'), KIM.user.name)).toBeVisible();
        await expect(section(page, 'Incoming').getByRole('listitem')).toHaveCount(1);
        await expect(friendsBadge(page)).toHaveText('1');
        await expect(friendsLink(page)).toHaveAccessibleName('Friends, 1 pending request');
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('an Accept the live read of the lists overtakes still toasts, adds the friend and leaves the badge at the server’s number', async ({ page }) => {
        const api = badgeApi(PAT, KIM);
        const answered = gate();
        const accept = answerStub(api, PAT, 'accepted', answered.wait);
        const unexpected = await stubApi(page, signedInNoGameStubs({ ...api.stubs, ...accept.stubs }));
        const fake = await openGamesJoined(page, api);
        await openRequests(page, api);
        await expect(friendsBadge(page)).toHaveText('2');

        await section(page, 'Incoming').getByRole('listitem').filter({ hasText: PAT.user.name }).getByRole('button', { name: 'Accept' }).click();
        await expect.poll(accept.asked, 'the accept was sent').toBe(true);
        // The event of the accept arrives before the accept's own answer: the page's read takes the row away.
        await changed(fake, 'accepted', PAT.id);
        await expect(row(section(page, 'Incoming'), PAT.user.name)).toHaveCount(0);
        await expect(friendsBadge(page)).toHaveText('1');

        answered.release();
        await expect(toast(page, `You are now friends with ${PAT.user.name}.`)).toBeVisible();
        await expect(friendsBadge(page)).toHaveText('1');
        await expect(row(section(page, 'Incoming'), KIM.user.name)).toBeVisible();
        await openFriendsTab(page, 'Friends');
        await expect(row(friendsPanel(page), PAT.user.name)).toBeVisible();
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('events that arrive while the lists are being read give one more read, however many they are', async ({ page }) => {
        const api = badgeApi(PAT);
        const unexpected = await stubApi(page, signedInNoGameStubs(api.stubs));
        const fake = await openGamesJoined(page, api);
        await openRequests(page, api);

        const releaseList = api.holdList();
        const reads = api.server.reads;
        await changed(fake, 'sent', PAT.id);
        await expect.poll(() => api.server.lists, 'the page asked for the lists again').toBe(2);
        api.add(KIM);
        await changed(fake, 'sent', KIM.id);
        api.add(ALI);
        await changed(fake, 'sent', ALI.id);
        // All three events have reached the page (each reads the count); the lists wait for the read in flight.
        await expect.poll(() => api.server.reads, 'GET /api/friends/requests/count on the three events').toBeGreaterThanOrEqual(reads + 3);
        expect(api.server.lists, 'one read of the lists at a time').toBe(2);
        await expect(page.getByTestId('loading')).toHaveCount(0);

        releaseList();
        await expect(section(page, 'Incoming').getByRole('listitem')).toHaveCount(3);
        await page.waitForTimeout(300);
        expect(api.server.lists, 'one more read for both events').toBe(3);
        await expect(friendsBadge(page)).toHaveText('3');
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test.describe('a read of the lists that fails', () => {
        test.use({ allowProblems: [{ method: 'GET', path: '/api/friends/requests', status: 500 }] });

        test('keeps the lists on screen', async ({ page }) => {
            const api = badgeApi(PAT);
            let failing = false;
            let failed = 0;
            const list = api.stubs['GET /api/friends/requests'] as () => Promise<Stub>;
            const unexpected = await stubApi(
                page,
                signedInNoGameStubs({
                    ...api.stubs,
                    'GET /api/friends/requests': async (): Promise<Stub> => {
                        if (!failing) return list();
                        failed++;
                        return { status: 500, json: { message: 'Server Error' } };
                    },
                }),
            );
            const fake = await openGamesJoined(page, api);
            await openRequests(page, api);

            failing = true;
            await changed(fake, 'sent', KIM.id);
            await expect.poll(() => failed, 'the page asked for the lists again').toBe(1);
            await page.waitForTimeout(300);
            await expect(row(section(page, 'Incoming'), PAT.user.name)).toBeVisible();
            await expect(page.getByTestId('loading')).toHaveCount(0);
            await expect(page.getByText('Something went wrong')).toHaveCount(0);
            expect(unexpected, 'API calls the test did not stub').toEqual([]);
        });
    });

    test('after a drop and a re-join on /friends, Incoming and the badge are the server’s again', async ({ page }) => {
        const api = badgeApi(PAT);
        const unexpected = await stubApi(page, signedInNoGameStubs(api.stubs));
        const fake = await openGamesJoined(page, api);
        await openRequests(page, api);
        await expect(friendsBadge(page)).toHaveText('1');
        const reads = api.server.reads;

        // A request arrives while the socket is down: no event announces it.
        api.add(KIM);
        fake.drop();
        await expect.poll(() => fake.opened(), 'the client reconnected').toBe(2);
        await expect.poll(() => api.server.loads, 'the notification list loaded on the re-join').toBe(2);
        await expect(row(section(page, 'Incoming'), KIM.user.name)).toBeVisible();
        await expect(section(page, 'Incoming').getByRole('listitem')).toHaveCount(2);
        await expect(friendsBadge(page)).toHaveText('2');
        await expect(friendsLink(page)).toHaveAccessibleName('Friends, 2 pending requests');
        expect(api.server.lists, 'GET /api/friends/requests after the re-join').toBe(2);
        expect(api.server.reads, 'GET /api/friends/requests/count after the re-join').toBeGreaterThanOrEqual(reads + 1);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('a join while the first read of the lists is in flight reads them once more', async ({ page }) => {
        const api = badgeApi();
        const unexpected = await stubApi(page, signedInNoGameStubs(api.stubs));
        const fake = await fakeRealtime(page);
        // The subscription is left unanswered: the channel is not joined while the page asks for the lists.
        fake.hold();
        const releaseList = api.holdList();
        await page.goto('/friends');
        await expect.poll(() => api.server.lists, 'the page asked for the lists').toBe(1);

        // A request made after the lists were read and before the join: its event went to nobody.
        api.add(PAT);
        fake.release();
        await expect.poll(() => api.server.loads, 'the notification list loaded on the first join').toBe(1);
        releaseList();
        await openFriendsTab(page, 'Requests');
        await expect(row(section(page, 'Incoming'), PAT.user.name)).toBeVisible();
        await expect(friendsBadge(page)).toHaveText('1');
        expect(api.server.lists, 'GET /api/friends/requests on opening /friends and on the join').toBe(2);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('/friends?tab=requests opens on Requests; a tab switch drops the query, and the same link selects Requests again', async ({ page }) => {
        const unexpected = await stubApi(page, signedInNoGameStubs());
        await page.goto('/friends?tab=requests');
        const requests = page.getByRole('tab', { name: 'Requests', exact: true });
        const friendsTab = page.getByRole('tab', { name: 'Friends', exact: true });
        await expect(requests).toHaveAttribute('aria-selected', 'true');
        await expect(row(section(page, 'Incoming'), PAT.user.name)).toBeVisible();

        await openFriendsTab(page, 'Friends');
        await expect(page).toHaveURL(/\/friends$/);
        await expect(friendsPanel(page)).toBeVisible();

        // A link there from inside the app (a tap on a notification) while the page is open.
        await routerPush(page, '/friends?tab=requests');
        await expect(requests).toHaveAttribute('aria-selected', 'true');
        await expect(page).toHaveURL(/\/friends\?tab=requests$/);
        await expect(section(page, 'Incoming')).toBeVisible();

        // The keyboard switches tabs the same way.
        await requests.focus();
        await requests.press('ArrowLeft');
        await expect(friendsTab).toHaveAttribute('aria-selected', 'true');
        await expect(friendsTab).toBeFocused();
        await expect(page).toHaveURL(/\/friends$/);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('a request made between the app load and the first join shows once the channel is joined', async ({ page }) => {
        const api = badgeApi();
        const unexpected = await stubApi(page, signedInNoGameStubs(api.stubs));
        const fake = await fakeRealtime(page);
        // The subscription is left unanswered: the channel is not joined yet.
        fake.hold();
        await page.goto('/games');
        await expect.poll(() => api.server.reads, 'GET /api/friends/requests/count on mount').toBe(1);
        await expect(friendsBadge(page)).toHaveCount(0);

        // Its event went out while nobody was on the channel.
        api.add(PAT);
        fake.release();
        await expect.poll(() => api.server.loads, 'the list loaded on the first join').toBe(1);
        await expect(friendsBadge(page)).toHaveText('1');
        expect(api.server.reads, 'GET /api/friends/requests/count on mount and on the first join').toBe(2);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('every join of the channel reads the count again, a re-join after a drop too', async ({ page }) => {
        const api = badgeApi();
        const unexpected = await stubApi(page, signedInNoGameStubs(api.stubs));
        const fake = await openGamesJoined(page, api);
        expect(fake.opened(), 'sockets opened').toBe(1);
        await expect(friendsBadge(page)).toHaveCount(0);

        // A request arrives while the socket is down: no event announces it.
        api.add(PAT);
        fake.drop();
        await expect.poll(() => fake.opened(), 'the client reconnected').toBe(2);
        await expect.poll(() => api.server.loads, 'the list loaded on the re-join').toBe(2);
        await expect(friendsBadge(page)).toHaveText('1');
        await expect(friendsLink(page)).toHaveAccessibleName('Friends, 1 pending request');
        expect(api.server.reads, 'GET /api/friends/requests/count after the re-join').toBe(3);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });
});
