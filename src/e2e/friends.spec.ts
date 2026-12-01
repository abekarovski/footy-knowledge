import type { Page } from '@playwright/test';
import {
    E2E_DOMAIN,
    expect,
    friendsBadge,
    friendsLink,
    openFriendsTab,
    playerId,
    register,
    sendFriendRequest,
    test,
    type Player,
} from './support';

// Friends of issue #36 (pages/Friends.vue, stores/friends.ts, the nav's Friends link and badge in AppShell.vue). Real
// API: every test registers its own players, the others in browser contexts of their own (the otherPlayer fixture closes
// them after the test). The badge count is read once per app load, set from the Incoming list when /friends opens, and
// then changed only by the player's own actions in this tab; nothing is live.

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

/** Reloads the app on `path` and waits for the badge count it reads on load. */
async function reloadOn(page: Page, path: string): Promise<void> {
    const counted = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/friends/requests/count' && r.status() === 200);
    await page.goto(path);
    await counted;
}

/** `from` sends a request to `to` by email; the API answers 201. */
async function request(from: Page, to: Player): Promise<void> {
    const answer = await sendFriendRequest(from, to.email);
    expect(answer.status(), `request from the page to ${to.email}`).toBe(201);
    await expect(row(section(from, 'Outgoing'), to.name)).toBeVisible();
}

/** Accepts or declines the incoming request of `name` and waits for the API's answer. */
async function respond(page: Page, name: string, action: 'Accept' | 'Decline'): Promise<void> {
    const answered = page.waitForResponse((r) => r.request().method() === 'POST' && /\/api\/friends\/requests\/\d+\/(accept|decline)$/.test(new URL(r.url()).pathname));
    await row(section(page, 'Incoming'), name).getByRole('button', { name: action }).click();
    expect((await answered).status()).toBe(200);
    await expect(row(section(page, 'Incoming'), name)).toHaveCount(0);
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

test('send by email (any case, padded): toast and Outgoing; the receiver sees the badge and the request after a reload', async ({ page, otherPlayer }) => {
    const me = await register(page);
    const other = await otherPlayer();

    const answer = await sendFriendRequest(page, `  ${other.player.email.toUpperCase()}  `);
    expect(answer.status()).toBe(201);
    await expect(toast(page, 'Request sent.')).toBeVisible();
    await expect(row(section(page, 'Outgoing'), other.player.name)).toBeVisible();
    await expect(page.getByLabel('Email or player id')).toHaveValue('');
    // Sending changes no badge of the sender.
    await expect(friendsBadge(page)).toHaveCount(0);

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

test('three requests: badge 3 after a reload, then 2, 1 and none as they are accepted and declined', async ({ page, otherPlayer }) => {
    const me = await register(page);
    const senders = [await otherPlayer(), await otherPlayer(), await otherPlayer()];
    for (const s of senders) await request(s.page, me);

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
    const me = await register(page);
    const other = await otherPlayer();
    await request(other.page, me);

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

/** Makes the player on `page` and the other player friends (the other sends, the page accepts) and shows the Friends tab. */
async function becomeFriends(page: Page, me: Player, other: { page: Page; player: Player }): Promise<void> {
    await request(other.page, me);
    await openFriends(page, true);
    await openFriendsTab(page, 'Requests');
    await respond(page, other.player.name, 'Accept');
    await openFriendsTab(page, 'Friends');
}

test('Remove asks first: Cancel keeps the friend and sends nothing, Remove drops them on both sides', async ({ page, otherPlayer }) => {
    const me = await register(page);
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
    const me = await register(page);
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

test('a request that arrives while the player is on /friends shows only after a reload', async ({ page, otherPlayer }) => {
    const me = await register(page);
    await openFriends(page);
    await expect(friendsBadge(page)).toHaveCount(0);

    const other = await otherPlayer();
    await request(other.page, me);

    await openFriendsTab(page, 'Requests');
    await openFriendsTab(page, 'Friends');
    await expect(friendsBadge(page)).toHaveCount(0);

    await reloadOn(page, '/friends');
    await expect(friendsBadge(page)).toHaveText('1');
});

test('while an Accept is in flight both Accept and Decline of that request are locked; the friend shows after the answer', async ({ page, otherPlayer }) => {
    const me = await register(page);
    const other = await otherPlayer();
    await request(other.page, me);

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

test('a send that accepts a request which arrived after the page loaded leaves the badge as it was', async ({ page, otherPlayer }) => {
    const me = await register(page);
    const counted = await otherPlayer();
    await request(counted.page, me);

    await openFriends(page, true);
    await expect(friendsBadge(page)).toHaveText('1');

    // This request arrives after the badge count and the page's lists were read: it was never counted.
    const late = await otherPlayer();
    await request(late.page, me);

    const answer = await sendFriendRequest(page, late.player.email);
    expect(answer.status()).toBe(200);
    await expect(toast(page, `You are now friends with ${late.player.name}.`)).toBeVisible();
    await expect(friendsBadge(page)).toHaveText('1');
    await expect(row(section(page, 'Incoming'), counted.player.name)).toBeVisible();

    await openFriendsTab(page, 'Friends');
    await expect(row(friendsPanel(page), late.player.name)).toBeVisible();

    // The server agrees after a reload: one request (the counted one) is still pending.
    await reloadOn(page, '/friends');
    await expect(friendsBadge(page)).toHaveText('1');
});

test('opening /friends sets the badge from the Incoming list it loads, without reading the count again', async ({ page, otherPlayer }) => {
    const me = await register(page);
    const stays = await otherPlayer();
    const leaves = await otherPlayer();
    await request(stays.page, me);
    await request(leaves.page, me);

    await reloadOn(page, '/');
    await expect(friendsBadge(page)).toHaveText('2');
    let counts = 0;
    page.on('request', (r) => {
        if (new URL(r.url()).pathname === '/api/friends/requests/count') counts++;
    });

    // One sender cancels after the badge was read and before the player opens /friends.
    const cancelled = leaves.page.waitForResponse((r) => r.request().method() === 'DELETE' && /\/api\/friends\/requests\/\d+$/.test(new URL(r.url()).pathname));
    await row(section(leaves.page, 'Outgoing'), me.name).getByRole('button', { name: 'Cancel' }).click();
    expect((await cancelled).status()).toBe(204);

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
    expect(counts, 'GET /api/friends/requests/count after the app load').toBe(0);
});
