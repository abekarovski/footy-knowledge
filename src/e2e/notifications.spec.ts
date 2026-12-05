import type { Browser, Locator, Page } from '@playwright/test';
import {
    apiCall,
    bellMoved,
    chimes,
    exact,
    expect,
    expectBattleLoaded,
    expectHomeWithoutGame,
    expectOnline,
    fakeRealtime,
    fixture,
    friendsBadge,
    friendsLink,
    inviteBanner,
    kickOff,
    login,
    openFriendsTab,
    ping,
    recordOscillators,
    register,
    registerOnline,
    routerPush,
    sendChallenge,
    sendFriendRequest,
    signedInNoGameStubs,
    signedInStubs,
    soundOn,
    startSingle,
    submitLogin,
    stubApi,
    test,
    watchBellMotion,
    watchLive,
    type Contender,
    type Player,
    type Stubs,
} from './support';

// The notifications bell (issue #37): the badge, the list in a sheet, opening marks read, new ones arrive live.
// The first block runs on a stubbed API and a fake websocket (support.ts: stubApi, fakeRealtime); the second plays the
// real API and the real Reverb with new accounts.
// The ring (issue #50): every live `notification.created` shakes the bell's icon (not under reduced motion) and plays
// the chime when Sound is on; what comes with a list load never rings. The chime is seen through the page's Web Audio
// oscillators (recordOscillators, chimes), the shake through the icon's computed transform (watchBellMotion,
// bellMoved). Friend requests and acceptances notify (issue #50); decline, cancel and remove create no notification.
// Actions, links and deletes (issue #72): a row offers the buttons its `actions` name, a tap on its body opens its
// `link`, and an answered, declined or cancelled request or invite stays as a row with its outcome and no buttons. A row
// is deleted on its own or with all the others ("Delete all", behind the confirm), in every tab of the player.

interface Item {
    id: string;
    type: string;
    text: string;
    data: Record<string, unknown>;
    actions: string[];
    link: string | null;
    created_at: string;
    read_at: string | null;
}

const NOW = '2026-01-15T20:00:00+00:00';

function item(n: number, text: string, readAt: string | null = null): Item {
    return {
        id: `0194f8a0-0000-7000-8000-${String(1000 + n).padStart(12, '0')}`,
        type: 'test',
        text,
        data: {},
        actions: [],
        link: null,
        created_at: `2026-01-15T19:${String(n).padStart(2, '0')}:00+00:00`,
        read_at: readAt,
    };
}

/** A friend request's row as the server sends it while the request is open. */
function requestItem(n: number, requestId: number, name: string, readAt: string | null = NOW): Item {
    return {
        ...item(n, `${name} sent you a friend request.`, readAt),
        type: 'friend_request',
        data: { request_id: requestId, user_id: 8 },
        actions: ['accept', 'decline'],
        link: '/friends?tab=requests',
    };
}

/** A versus invite's row as the server sends it while the invite is open. */
function inviteItem(n: number, inviteId: number, name: string, readAt: string | null = NOW): Item {
    return {
        ...item(n, `${name} challenged you.`, readAt),
        type: 'invite',
        data: { invite_id: inviteId, challenger_id: 8, outcome: null },
        actions: ['accept', 'decline'],
        link: '/versus',
    };
}

/** The same row once it has an outcome: the outcome in the text and the data, no actions. */
function closed(open: Item, outcome: string, suffix: string): Item {
    return { ...open, text: `${open.text} ${suffix}`, data: { ...open.data, outcome }, actions: [] };
}

/**
 * The API of the notifications, as the server keeps it: GET answers the list and counts the loads, POST read marks
 * every item read and counts the calls, DELETE removes one of the initial items (`deleted` holds their ids) or all of
 * them (`deletedAll` counts the calls). `deliver` is what the server does when a notification is created: it stores
 * it, then the websocket pushes it.
 */
function notificationsApi(initial: Item[]) {
    const state = { items: structuredClone(initial), loads: 0, reads: 0, deleted: [] as string[], deletedAll: 0 };
    const body = () => ({ data: state.items, unread: state.items.filter((i) => i.read_at === null).length });
    const stubs: Stubs = {
        'GET /api/notifications': () => {
            state.loads++;
            return { json: body() };
        },
        'POST /api/notifications/read': () => {
            state.reads++;
            state.items = state.items.map((i) => ({ ...i, read_at: i.read_at ?? NOW }));
            return { json: body() };
        },
        'DELETE /api/notifications': () => {
            state.deletedAll++;
            state.items = [];
            return { status: 204 };
        },
    };
    for (const { id } of initial) {
        stubs[`DELETE /api/notifications/${id}`] = () => {
            state.deleted.push(id);
            state.items = state.items.filter((i) => i.id !== id);
            return { status: 204 };
        };
    }
    return { state, stubs, body };
}

function bell(page: Page) {
    return page.getByRole('button', { name: 'Notifications' });
}

function badge(page: Page) {
    return page.getByTestId('bell-badge');
}

function list(page: Page) {
    return page.getByRole('dialog', { name: 'Notifications', exact: true });
}

/** An action button of a row. */
function action(row: Locator, name: 'Accept' | 'Decline') {
    return row.getByRole('button', { name, exact: true });
}

function deleteButton(row: Locator) {
    return row.getByRole('button', { name: 'Delete notification', exact: true });
}

/** The list's "Delete all". */
function deleteAll(page: Page) {
    return list(page).getByTestId('notifications-delete-all');
}

/** The confirm "Delete all" asks, over the list. */
function confirmDelete(page: Page) {
    return page.getByRole('dialog', { name: 'Delete all notifications?', exact: true });
}

/** A row that offers no action: its only button deletes it. */
async function expectNoActions(row: Locator): Promise<void> {
    await expect(row.getByRole('button')).toHaveCount(1);
    await expect(deleteButton(row)).toBeVisible();
}

/** Home of a signed-in stubbed player, the fake socket connected and the bell loaded. `extra` adds or replaces stubs. */
async function openHome(page: Page, initial: Item[] = [], extra: (api: ReturnType<typeof notificationsApi>) => Stubs = () => ({})) {
    const api = notificationsApi(initial);
    const unexpected = await stubApi(page, signedInNoGameStubs({ ...api.stubs, ...extra(api) }));
    const fake = await fakeRealtime(page);
    await page.goto('/');
    await expectHomeWithoutGame(page);
    await expect(bell(page)).toBeVisible();
    await expect.poll(() => api.state.loads).toBeGreaterThanOrEqual(1);
    return { api, fake, unexpected };
}

async function deliver(api: ReturnType<typeof notificationsApi>, fake: Awaited<ReturnType<typeof fakeRealtime>>, created: Item): Promise<void> {
    api.state.items.unshift(created);
    await fake.push('notification.created', created);
}

test.describe('the bell on a stubbed API', () => {
    test('one page load asks for the list once, also after the socket has connected', async ({ page }) => {
        const { api, fake } = await openHome(page, [item(1, 'One')]);
        await expect.poll(() => fake.opened(), 'the socket connected').toBe(1);
        // Give a second load (on the first connection) time to show.
        await page.waitForTimeout(1000);
        expect(api.state.loads, 'GET /api/notifications on one page load').toBe(1);
        await expect(badge(page)).toHaveText('1');
    });

    test('with nothing unread there is no badge', async ({ page }) => {
        const { unexpected } = await openHome(page);
        await expect(badge(page)).toHaveCount(0);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('the badge shows 9+ above nine unread', async ({ page }) => {
        await openHome(page, fixture<{ data: Item[] }>('notifications.json').data);
        await expect(badge(page)).toHaveText('9+');
        await expect(badge(page)).toHaveAttribute('aria-hidden', 'true');
        await expect(bell(page)).toHaveAccessibleDescription('10 unread');
    });

    test('the badge shows the count up to nine', async ({ page }) => {
        await openHome(page, [item(3, 'Three'), item(2, 'Two'), item(1, 'One', NOW)]);
        await expect(badge(page)).toHaveText('2');
    });

    test('an empty list says so, in a sheet titled Notifications', async ({ page }) => {
        await openHome(page);
        await bell(page).click();
        await expect(list(page)).toBeVisible();
        await expect(list(page).getByRole('heading', { name: 'Notifications' })).toBeVisible();
        await expect(list(page)).toContainText('No notifications yet.');
        await expect(list(page).getByTestId('notification')).toHaveCount(0);
    });

    test('the list is newest first, each with its text and time, unread ones marked', async ({ page }) => {
        const { api } = await openHome(page, fixture<{ data: Item[] }>('notifications.json').data);
        await bell(page).click();
        const rows = list(page).getByTestId('notification');
        await expect(rows).toHaveCount(12);
        await expect(rows.first()).toContainText('Notification 12');
        await expect(rows.last()).toContainText('Notification 1');
        const stamps = await rows.locator('time').evaluateAll((els) => els.map((el) => Date.parse(el.getAttribute('datetime') ?? '')));
        expect(stamps.every((t) => !Number.isNaN(t)), 'every time has a datetime').toBe(true);
        expect(stamps, 'newest first').toEqual([...stamps].sort((a, b) => b - a));
        await expect(rows.locator('time').first()).not.toHaveText('');
        // The ten that were unread still show as new while the list is open; the two read ones do not.
        await expect(rows.nth(0)).toHaveAttribute('data-unread', 'true');
        await expect(rows.nth(9)).toHaveAttribute('data-unread', 'true');
        await expect(rows.nth(10)).toHaveAttribute('data-unread', 'false');
        await expect(rows.nth(11)).toHaveAttribute('data-unread', 'false');
        expect(api.state.reads, 'POST /api/notifications/read calls').toBe(1);
    });

    test('opening the list marks them read: one call, the badge goes, the marks go when it is opened again', async ({ page }) => {
        const { api } = await openHome(page, fixture<{ data: Item[] }>('notifications.json').data);
        await expect(badge(page)).toHaveText('9+');
        await bell(page).click();
        await expect(badge(page)).toHaveCount(0);
        await expect.poll(() => api.state.reads).toBe(1);
        await expect(list(page).getByTestId('notification').first()).toHaveAttribute('data-unread', 'true');

        await list(page).getByRole('button', { name: 'Close' }).click();
        await expect(list(page)).toHaveCount(0);
        await bell(page).click();
        await expect(list(page).getByTestId('notification').first()).toHaveAttribute('data-unread', 'false');
        // Nothing was unread the second time, so nothing is sent.
        expect(api.state.reads).toBe(1);
    });

    test('a notification created while the list is closed raises the badge and is first when opened', async ({ page }) => {
        const { api, fake } = await openHome(page, [item(1, 'Old one', NOW)]);
        await expect(badge(page)).toHaveCount(0);
        await deliver(api, fake, item(2, 'Fresh one'));
        await expect(badge(page)).toHaveText('1');
        await bell(page).click();
        await expect(list(page).getByTestId('notification').first()).toContainText('Fresh one');
        await expect(list(page).getByTestId('notification')).toHaveCount(2);
        await expect(badge(page)).toHaveCount(0);
    });

    test('a notification created while the list is open appears on top and is marked read again', async ({ page }) => {
        const { api, fake } = await openHome(page, [item(1, 'Old one', NOW)]);
        await bell(page).click();
        await expect(list(page).getByTestId('notification')).toHaveCount(1);
        const reads = api.state.reads;
        await deliver(api, fake, item(2, 'Arrived while open'));
        const rows = list(page).getByTestId('notification');
        await expect(rows).toHaveCount(2);
        await expect(rows.first()).toContainText('Arrived while open');
        await expect(rows.first()).toHaveAttribute('data-unread', 'true');
        await expect.poll(() => api.state.reads, 'a second POST /api/notifications/read').toBeGreaterThan(reads);
        await expect(badge(page)).toHaveCount(0);
    });

    test('a notification pushed twice with the same id is shown once', async ({ page }) => {
        const { api, fake } = await openHome(page);
        const created = item(2, 'Once');
        await deliver(api, fake, created);
        await fake.push('notification.created', created);
        await expect(badge(page)).toHaveText('1');
        await bell(page).click();
        await expect(list(page).getByTestId('notification')).toHaveCount(1);
    });

    test('an update replaces the notification in place', async ({ page }) => {
        const { fake } = await openHome(page, fixture<{ data: Item[] }>('notifications.json').data);
        // The list is loaded (the badge) and its read call has answered (no badge) before the update comes.
        await expect(badge(page)).toHaveText('9+');
        await bell(page).click();
        const rows = list(page).getByTestId('notification');
        await expect(rows).toHaveCount(12);
        await expect(badge(page)).toHaveCount(0);
        const newest = fixture<{ data: Item[] }>('notifications.json').data[0];
        await fake.push('notification.updated', { ...newest, text: 'Changed.' });
        await expect(rows.first()).toContainText('Changed.');
        await expect(rows).toHaveCount(12);
        await expect(list(page)).not.toContainText('Notification 12');
        // An update for a notification this page does not hold changes nothing.
        await fake.push('notification.updated', item(40, 'Stranger'));
        await expect(rows).toHaveCount(12);
        await expect(list(page)).not.toContainText('Stranger');
    });

    test('the list is loaded again when the socket reconnects', async ({ page }) => {
        const { api, fake } = await openHome(page);
        expect(fake.opened(), 'sockets opened').toBe(1);
        const before = api.state.loads;
        fake.drop();
        await expect.poll(() => fake.opened(), 'the client reconnected').toBe(2);
        await expect.poll(() => api.state.loads, 'GET /api/notifications after the reconnect').toBeGreaterThan(before);
    });
});

test.describe('actions, links and deletes on a stubbed API', () => {
    /** The answer of a friend request call: the row it closes on the server, as the next list answer shows it. */
    const answerRequest = (api: ReturnType<typeof notificationsApi>, requestId: number, outcome: 'accepted' | 'declined', suffix: string) => () => {
        api.state.items = api.state.items.map((i) => (i.data.request_id === requestId ? closed(i, outcome, suffix) : i));
        return { json: { request: { id: requestId, status: outcome } }, delay: 1000 };
    };

    test('a row shows Accept and Decline when its actions name them, a delete button on every row and a link only where it has one', async ({ page }) => {
        const { unexpected } = await openHome(page, [requestItem(2, 41, 'Jo Striker'), item(1, 'Plain one', NOW)]);
        await bell(page).click();
        const request = rows(page).nth(0);
        await expectPlainText(request, 'Jo Striker sent you a friend request.');
        await expect(action(request, 'Accept')).toBeVisible();
        await expect(action(request, 'Decline')).toBeVisible();
        await expect(deleteButton(request)).toBeVisible();
        await expect(request.getByRole('button')).toHaveCount(3);
        await expect(request.getByTestId('notification-open')).toHaveAttribute('href', '/friends?tab=requests');

        const plain = rows(page).nth(1);
        await expectPlainText(plain, 'Plain one');
        await expectNoActions(plain);
        await expect(plain.getByRole('link')).toHaveCount(0);
        await expect(plain.getByTestId('notification-open')).toHaveCount(0);
        await expect(list(page).getByTestId('notification-gone')).toHaveCount(0);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('"Delete all" is there with rows and not on an empty list', async ({ page }) => {
        const { api, fake } = await openHome(page);
        await bell(page).click();
        await expect(list(page)).toContainText('No notifications yet.');
        await expect(deleteAll(page)).toHaveCount(0);
        await deliver(api, fake, item(1, 'One'));
        await expect(deleteAll(page)).toHaveAccessibleName('Delete all');
    });

    for (const [what, row, url] of [
        ['friend request', requestItem(1, 41, 'Jo Striker'), /\/friends\?tab=requests$/],
        ['invite', inviteItem(1, 5, 'Jo Striker'), /\/versus$/],
    ] as const) {
        test(`a tap on the body of the ${what} row closes the sheet and opens its link`, async ({ page }) => {
            const { unexpected } = await openHome(page, [row], () => ({
                'GET /api/me/versus/stats': { json: { played: 0, won: 0, drawn: 0, lost: 0, points: 0 } },
            }));
            await bell(page).click();
            await rows(page).first().getByTestId('notification-open').click();
            await expect(page).toHaveURL(url);
            await expect(list(page)).toHaveCount(0);
            if (what === 'invite') await expect(page.getByRole('heading', { name: 'Versus', level: 1 })).toBeVisible();
            else await expect(page.getByRole('tab', { name: 'Requests', exact: true })).toHaveAttribute('aria-selected', 'true');
            expect(unexpected, 'API calls the test did not stub').toEqual([]);
        });
    }

    test('Accept and Decline on a friend request row answer it in place: busy while it runs, the outcome, no buttons, the same URL', async ({ page }) => {
        const { unexpected } = await openHome(page, [requestItem(2, 41, 'Jo Striker'), requestItem(1, 42, 'Lee Fullback')], (api) => ({
            'POST /api/friends/requests/41/accept': answerRequest(api, 41, 'accepted', 'Accepted.'),
            'POST /api/friends/requests/42/decline': answerRequest(api, 42, 'declined', 'Declined.'),
        }));
        await bell(page).click();
        const first = rows(page).nth(0);
        const second = rows(page).nth(1);

        await action(first, 'Accept').click();
        await expect(action(first, 'Accept')).toHaveAttribute('aria-busy', 'true');
        await expect(action(first, 'Decline')).toBeDisabled();
        await expect(action(second, 'Accept')).toBeEnabled();
        await expectPlainText(first, 'Jo Striker sent you a friend request. Accepted.');
        await expectNoActions(first);
        await expect(action(second, 'Decline')).toBeVisible();

        await action(second, 'Decline').click();
        await expectPlainText(second, 'Lee Fullback sent you a friend request. Declined.');
        await expectNoActions(second);
        await expect(list(page).getByTestId('notification-gone')).toHaveCount(0);
        await expect(list(page)).toBeVisible();
        expect(new URL(page.url()).pathname).toBe('/');
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('an invite Accept refused with 409 reads the list again and shows the row it answers', async ({ page }) => {
        const invite = inviteItem(1, 5, 'Jo Striker');
        const { api, unexpected } = await openHome(page, [invite], (api) => ({
            'POST /api/versus/invites/5/accept': () => {
                api.state.items = [closed(invite, 'expired', 'Expired.')];
                return { status: 409, json: { message: 'This challenge is no longer open.' } };
            },
        }));
        await bell(page).click();
        const row = rows(page).first();
        const loads = api.state.loads;
        await action(row, 'Accept').click();
        await expectPlainText(row, 'Jo Striker challenged you. Expired.');
        await expectNoActions(row);
        await expect(row.getByTestId('notification-gone')).toHaveCount(0);
        expect(api.state.loads, 'the list was read again').toBeGreaterThan(loads);
        await expect(page.getByText('This challenge is no longer open.')).toBeVisible();
        expect(new URL(page.url()).pathname).toBe('/');
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('an Accept answered 404 whose row still offers actions reads "No longer pending." and has no buttons', async ({ page }) => {
        // A request answered before rows had outcomes: the server knows nothing to write on its row.
        const { api, unexpected } = await openHome(page, [requestItem(1, 41, 'Jo Striker')], () => ({
            'POST /api/friends/requests/41/accept': { status: 404, json: { message: 'Request not found.' } },
        }));
        await bell(page).click();
        const row = rows(page).first();
        const loads = api.state.loads;
        await action(row, 'Accept').click();
        await expect(row.getByTestId('notification-gone')).toHaveText('No longer pending.');
        await expectNoActions(row);
        await expectPlainText(row, 'Jo Striker sent you a friend request.');
        expect(api.state.loads, 'the list was read again').toBeGreaterThan(loads);
        await expect(page.getByText('Request not found.')).toHaveCount(0);
        expect(new URL(page.url()).pathname).toBe('/');

        // It stays closed when the list is opened again.
        await list(page).getByRole('button', { name: 'Close' }).click();
        await bell(page).click();
        await expect(rows(page).first().getByTestId('notification-gone')).toBeVisible();
        await expectNoActions(rows(page).first());
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('the delete button removes its row, and an unread one lowers the badge', async ({ page }) => {
        // The read call is held back, so the rows stay unread while the list is open.
        let release = (): void => {};
        const held = new Promise<void>((done) => (release = done));
        const [three, two, one] = [item(3, 'Three'), item(2, 'Two'), item(1, 'One', NOW)];
        const { api, unexpected } = await openHome(page, [three, two, one], (api) => ({
            'POST /api/notifications/read': async () => {
                await held;
                api.state.items = api.state.items.map((i) => ({ ...i, read_at: i.read_at ?? NOW }));
                return { json: api.body() };
            },
        }));
        await expect(badge(page)).toHaveText('2');
        await bell(page).click();
        await expect(rows(page)).toHaveCount(3);

        await deleteButton(rows(page).filter({ hasText: 'Two' })).click();
        await expect(rows(page)).toHaveCount(2);
        await expect(list(page)).not.toContainText('Two');
        await expect(badge(page)).toHaveText('1');

        await deleteButton(rows(page).filter({ hasText: 'One' })).click();
        await expect(rows(page)).toHaveCount(1);
        await expect(badge(page)).toHaveText('1');
        expect(api.state.deleted, 'DELETE /api/notifications/{id}').toEqual([two.id, one.id]);

        release();
        await expect(badge(page)).toHaveCount(0);
        await expect(rows(page)).toHaveCount(1);
        await expect(list(page)).toContainText('Three');
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('a delete answered 404 removes the row all the same, without an error', async ({ page }) => {
        const gone = item(2, 'Already gone', NOW);
        const { unexpected } = await openHome(page, [gone, item(1, 'Kept', NOW)], () => ({
            [`DELETE /api/notifications/${gone.id}`]: { status: 404, json: { message: 'Notification not found.' } },
        }));
        await bell(page).click();
        await deleteButton(rows(page).first()).click();
        await expect(rows(page)).toHaveCount(1);
        await expect(list(page)).toContainText('Kept');
        await expect(page.getByText('Notification not found.')).toHaveCount(0);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('"Delete all": Cancel keeps the list, confirming empties it', async ({ page }) => {
        const { api, unexpected } = await openHome(page, [item(2, 'Two', NOW), item(1, 'One', NOW)]);
        await bell(page).click();
        await deleteAll(page).click();
        await confirmDelete(page).getByRole('button', { name: 'Cancel', exact: true }).click();
        await expect(confirmDelete(page)).toHaveCount(0);
        await expect(rows(page)).toHaveCount(2);
        expect(api.state.deletedAll, 'DELETE /api/notifications after Cancel').toBe(0);

        await deleteAll(page).click();
        await confirmDelete(page).getByRole('button', { name: 'Delete all', exact: true }).click();
        await expect(confirmDelete(page)).toHaveCount(0);
        await expect(rows(page)).toHaveCount(0);
        await expect(list(page)).toContainText('No notifications yet.');
        await expect(deleteAll(page)).toHaveCount(0);
        expect(api.state.deletedAll, 'DELETE /api/notifications').toBe(1);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('Escape on the "Delete all" confirm closes only the confirm', async ({ page }) => {
        const { api } = await openHome(page, [item(2, 'Two', NOW), item(1, 'One', NOW)]);
        await bell(page).click();
        await deleteAll(page).click();
        await expect(confirmDelete(page).getByRole('button', { name: 'Delete all', exact: true })).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(confirmDelete(page)).toHaveCount(0);
        await expect(list(page)).toBeVisible();
        await expect(rows(page)).toHaveCount(2);
        expect(api.state.deletedAll, 'DELETE /api/notifications').toBe(0);
        await page.keyboard.press('Escape');
        await expect(list(page)).toHaveCount(0);
    });

    test('a pushed notification.deleted removes the rows and lowers the badge, with the list closed or open', async ({ page }) => {
        const [three, two, one] = [item(3, 'Three'), item(2, 'Two'), item(1, 'One')];
        const { api, fake, unexpected } = await openHome(page, [three, two, one]);
        await expect(badge(page)).toHaveText('3');
        api.state.items = [two, one];
        await fake.push('notification.deleted', { ids: [three.id], unread: 2 });
        await expect(badge(page)).toHaveText('2');

        await bell(page).click();
        await expect(rows(page)).toHaveCount(2);
        await expect(list(page)).not.toContainText('Three');
        api.state.items = [];
        await fake.push('notification.deleted', { ids: [two.id, one.id], unread: 0 });
        await expect(rows(page)).toHaveCount(0);
        await expect(list(page)).toContainText('No notifications yet.');
        await expect(deleteAll(page)).toHaveCount(0);
        await expect(badge(page)).toHaveCount(0);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('after a dropped socket the list and the unread count are the server’s again', async ({ page }) => {
        const { api, fake, unexpected } = await openHome(page, [item(1, 'Before the drop')]);
        await expect(badge(page)).toHaveText('1');
        api.state.items = [item(3, 'Second answer, newest'), item(2, 'Second answer, older')];
        fake.drop();
        await expect.poll(() => fake.opened(), 'the client reconnected').toBe(2);
        await expect(badge(page)).toHaveText('2');
        await bell(page).click();
        await expect(rows(page)).toHaveCount(2);
        await expectPlainText(rows(page).nth(0), 'Second answer, newest');
        await expectPlainText(rows(page).nth(1), 'Second answer, older');
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });
});

/** How many oscillators the page has created (needs `recordOscillators`). */
function oscillators(page: Page): Promise<number> {
    return page.evaluate(() => (window as unknown as { __oscillators: unknown[] }).__oscillators.length);
}

/** The bell's icon, the element that shakes. */
function ringIcon(page: Page) {
    return page.getByTestId('bell-ring');
}

/** Longer than a shake (`.fx-shake`: `--dur-reveal`, 420 ms). */
const AFTER_SHAKE_MS = 700;

test.describe('the ring on a stubbed API, motion on', () => {
    test.use({ reducedMotion: 'no-preference' });

    test('a live notification shakes the bell icon and moves neither the bell nor the page', async ({ page }) => {
        await watchBellMotion(page);
        const { api, fake } = await openHome(page);
        await page.waitForTimeout(AFTER_SHAKE_MS);
        expect(await bellMoved(page), 'the bell before any notification').toBe(false);
        const bellBefore = await bell(page).boundingBox();
        const mainBefore = await page.locator('main').boundingBox();

        await deliver(api, fake, item(2, 'Fresh one'));
        await expect(badge(page)).toHaveText('1');
        await expect(ringIcon(page)).toHaveClass(/\bfx-shake\b/);
        expect(await bell(page).boundingBox(), 'the bell during the shake').toEqual(bellBefore);
        await expect.poll(() => bellMoved(page), 'the icon moved').toBe(true);

        await page.waitForTimeout(AFTER_SHAKE_MS);
        await expect(ringIcon(page)).toHaveCSS('transform', 'none');
        expect(await bell(page).boundingBox(), 'the bell after the shake').toEqual(bellBefore);
        expect(await page.locator('main').boundingBox(), 'main after the shake').toEqual(mainBefore);
    });

    test('notifications loaded with the list, on load or on a re-join, neither shake nor chime', async ({ page }) => {
        await soundOn(page);
        await recordOscillators(page);
        await watchBellMotion(page);
        const { api, fake } = await openHome(page, [item(1, 'Loaded one')]);
        await expect(badge(page)).toHaveText('1');

        const before = api.state.loads;
        api.state.items.unshift(item(2, 'Loaded on the re-join'));
        fake.resubscribe();
        await expect(badge(page)).toHaveText('2');
        expect(api.state.loads).toBe(before + 1);

        await page.waitForTimeout(AFTER_SHAKE_MS);
        await expect(ringIcon(page)).not.toHaveClass(/\bfx-shake\b/);
        expect(await bellMoved(page), 'the icon moved').toBe(false);
        expect(await oscillators(page), 'oscillators').toBe(0);
    });
});

/**
 * The autoplay policy of a browser that has not seen the player act yet (Playwright's Chromium counts the page as
 * activated from the start, so its contexts always run): `navigator.userActivation.hasBeenActive` is false and a new
 * AudioContext stays suspended, its `resume()` pending, until the first trusted pointerdown or keydown. Counts the
 * contexts created in `window.__audioContexts`. Call before the page loads.
 */
async function emulateAutoplayPolicy(page: Page): Promise<void> {
    await page.addInitScript(() => {
        const w = window as unknown as { AudioContext: typeof AudioContext; __audioContexts: number };
        w.__audioContexts = 0;
        let active = false;
        const waiting: (() => void)[] = [];
        const activate = (e: Event): void => {
            if (!e.isTrusted || active) return;
            active = true;
            waiting.splice(0).forEach((go) => go());
        };
        for (const type of ['pointerdown', 'keydown']) window.addEventListener(type, activate, { capture: true });
        Object.defineProperty(Navigator.prototype, 'userActivation', {
            configurable: true,
            get: () => ({ hasBeenActive: active, isActive: active }),
        });
        const Native = w.AudioContext;
        class Policy extends Native {
            private held: boolean;
            constructor(options?: AudioContextOptions) {
                super(options);
                w.__audioContexts++;
                this.held = !active;
                if (this.held) void super.suspend();
            }
            get state(): AudioContextState {
                return this.held ? 'suspended' : super.state;
            }
            resume(): Promise<void> {
                if (active) {
                    this.held = false;
                    return super.resume();
                }
                // Refused for now: the promise settles once the player acts.
                return new Promise<void>((done) =>
                    waiting.push(() => {
                        this.held = false;
                        void super.resume().then(done);
                    }),
                );
            }
        }
        w.AudioContext = Policy;
    });
}

test.describe('the ring on a stubbed API', () => {
    test('under reduced motion a live notification raises the badge and the icon does not shake', async ({ page }) => {
        await watchBellMotion(page);
        const { api, fake } = await openHome(page);
        await deliver(api, fake, item(2, 'Fresh one'));
        await expect(badge(page)).toHaveText('1');
        await expect(ringIcon(page)).toHaveCSS('transform', 'none');
        await page.waitForTimeout(AFTER_SHAKE_MS);
        expect(await bellMoved(page), 'the icon moved').toBe(false);
    });

    test('with Sound on a live notification plays the chime once; the same id pushed again plays nothing', async ({ page }) => {
        await soundOn(page);
        await recordOscillators(page);
        const { api, fake } = await openHome(page);
        expect(await oscillators(page), 'oscillators before the notification').toBe(0);

        const created = item(2, 'Chimes');
        await deliver(api, fake, created);
        await expect(badge(page)).toHaveText('1');
        await expect.poll(() => chimes(page), 'chimes').toBe(1);
        // The chime is two notes and nothing else played.
        expect(await oscillators(page), 'oscillators').toBe(2);

        await fake.push('notification.created', created);
        await page.waitForTimeout(500);
        expect(await chimes(page), 'chimes after the same id again').toBe(1);
        expect(await oscillators(page), 'oscillators after the same id again').toBe(2);

        await deliver(api, fake, item(3, 'Chimes again'));
        await expect(badge(page)).toHaveText('2');
        await expect.poll(() => chimes(page), 'chimes after a second notification').toBe(2);
    });

    test('with Sound on and no gesture yet a live notification plays nothing, a later tap plays no queued chime, the next one chimes', async ({
        page,
    }) => {
        await soundOn(page);
        await recordOscillators(page);
        await emulateAutoplayPolicy(page);
        const { api, fake } = await openHome(page);
        const contexts = () => page.evaluate(() => (window as unknown as { __audioContexts: number }).__audioContexts);

        await deliver(api, fake, item(2, 'Before any tap'));
        await expect(badge(page)).toHaveText('1');
        await page.waitForTimeout(500);
        expect(await oscillators(page), 'oscillators before any gesture').toBe(0);
        expect(await contexts(), 'audio contexts before any gesture').toBe(0);

        // A tap on the page outside any control: it plays no sound of its own and nothing queued plays now.
        await page.locator('main').click({ position: { x: 2, y: 2 } });
        await page.waitForTimeout(500);
        expect(await oscillators(page), 'oscillators after the tap').toBe(0);

        await deliver(api, fake, item(3, 'After the tap'));
        await expect(badge(page)).toHaveText('2');
        await expect.poll(() => chimes(page), 'chimes after the tap').toBe(1);
        expect(await oscillators(page), 'the chime is two notes and nothing else played').toBe(2);
    });

    test('with Sound off (the default) a live notification plays nothing', async ({ page }) => {
        await recordOscillators(page);
        const { api, fake } = await openHome(page);
        await deliver(api, fake, item(2, 'Silent'));
        await expect(badge(page)).toHaveText('1');
        await page.waitForTimeout(500);
        expect(await oscillators(page), 'oscillators').toBe(0);
    });
});

test.describe('the list loads when the channel is joined', () => {
    test('a notification created before the channel was joined shows once the subscription succeeds, with no socket event', async ({ page }) => {
        const api = notificationsApi([]);
        const unexpected = await stubApi(page, signedInNoGameStubs(api.stubs));
        const fake = await fakeRealtime(page);
        fake.hold();
        await page.goto('/');
        await expectHomeWithoutGame(page);
        await expect(bell(page)).toBeVisible();
        await expect.poll(() => fake.opened(), 'the socket connected').toBe(1);
        // The page has started and the channel is not joined: the server gets a notification no socket event announces.
        api.state.items.unshift(item(1, 'Created before the join'));
        await expect(badge(page)).toHaveCount(0);
        expect(api.state.loads, 'no GET before the subscription').toBe(0);
        fake.release();
        await expect(badge(page)).toHaveText('1');
        expect(api.state.loads, 'GET /api/notifications on one page load').toBe(1);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('a re-subscription loads the list again', async ({ page }) => {
        const { api, fake } = await openHome(page);
        const before = api.state.loads;
        api.state.items.unshift(item(1, 'Created while unsubscribed'));
        fake.resubscribe();
        await expect(badge(page)).toHaveText('1');
        expect(api.state.loads).toBe(before + 1);
    });

    test('after a drop the list is loaded when the channel is joined again, not before', async ({ page }) => {
        const { api, fake } = await openHome(page);
        const before = api.state.loads;
        fake.hold();
        fake.drop();
        await expect.poll(() => fake.opened(), 'the client reconnected').toBe(2);
        // Connected again, channel not joined yet: no load.
        await page.waitForTimeout(500);
        expect(api.state.loads, 'GET /api/notifications before the channel is joined').toBe(before);
        api.state.items.unshift(item(1, 'Created during the drop'));
        fake.release();
        await expect(badge(page)).toHaveText('1');
        expect(api.state.loads, 'GET /api/notifications after the re-subscription').toBe(before + 1);
    });

    test('a channel that is never joined still loads the list after a few seconds', async ({ page }) => {
        const api = notificationsApi([item(1, 'One')]);
        await stubApi(page, signedInNoGameStubs(api.stubs));
        const fake = await fakeRealtime(page);
        fake.hold();
        await page.goto('/');
        await expectHomeWithoutGame(page);
        await expect(badge(page)).toHaveText('1', { timeout: 10_000 });
        expect(api.state.loads).toBe(1);
    });
});

test.describe('the list on a route change', () => {
    test('stays closed when the route changes within the app shell, also on Back', async ({ page }) => {
        const { api } = await openHome(page, [item(1, 'Unread one')]);
        await routerPush(page, '/games');
        await expect(page).toHaveURL(/\/games$/);
        await bell(page).click();
        await expect(list(page)).toBeVisible();

        await page.goBack();
        await expect(page).toHaveURL(/\/$/);
        await expectHomeWithoutGame(page);
        await expect(list(page)).toHaveCount(0);
        expect(api.state.reads, 'POST /api/notifications/read calls').toBe(1);

        // It opens again as before.
        await bell(page).click();
        await expect(list(page)).toBeVisible();
        await routerPush(page, '/games');
        await expect(list(page)).toHaveCount(0);
    });

    test('the match opens without the list when it was open on the page before', async ({ page }) => {
        const api = notificationsApi([item(1, 'Unread one')]);
        const unexpected = await stubApi(page, signedInStubs(api.stubs));
        await fakeRealtime(page);
        await page.goto('/games');
        await expect(bell(page)).toBeVisible();
        await bell(page).click();
        await expect(list(page)).toBeVisible();

        await routerPush(page, '/play');
        await expect(page).toHaveURL(/\/play$/);
        await expect(bell(page)).toBeVisible();
        await expect(list(page)).toHaveCount(0);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });
});

test.describe('a notification that arrives while the list is loading', () => {
    test('an empty answer asked for before the insert does not drop the one the socket delivered', async ({ page }) => {
        // The server answers [] (asked for before the insert) late; the socket event is handled before that answer lands.
        const loads = { count: 0 };
        const arrived = item(1, 'Arrived during the load');
        const unexpected = await stubApi(
            page,
            signedInNoGameStubs({
                'GET /api/notifications': () => {
                    loads.count++;
                    return { json: { data: [], unread: 0 }, delay: 2500 };
                },
                // Asked for after the insert: the server holds it and marks it read.
                'POST /api/notifications/read': { json: { data: [{ ...arrived, read_at: NOW }], unread: 0 } },
            }),
        );
        const fake = await fakeRealtime(page);
        await page.goto('/');
        await expectHomeWithoutGame(page);
        await expect.poll(() => loads.count, 'the list was asked for').toBe(1);

        await fake.push('notification.created', arrived);
        await expect(badge(page)).toHaveText('1');

        // The empty answer lands about now; wait past it.
        await page.waitForTimeout(3000);
        await expect(badge(page)).toHaveText('1');
        await bell(page).click();
        await expect(list(page).getByTestId('notification')).toHaveCount(1);
        await expect(list(page)).toContainText('Arrived during the load');
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });
});

test.describe('a live notification the server no longer holds', () => {
    // A row deleted on the server whose `notification.deleted` never reached the page (or a pruned one, which has no
    // event): the next list answer, asked for after the item arrived, leaves it out, and the bell drops it.

    test('a list load asked for after the push and answering without it drops it, and the badge clears', async ({ page }) => {
        const { api, fake, unexpected } = await openHome(page);
        // Pushed live, but not in the server's list (deleted before the next load).
        await fake.push('notification.created', item(1, 'Forgotten'));
        await expect(badge(page)).toHaveText('1');

        const before = api.state.loads;
        fake.resubscribe();
        await expect.poll(() => api.state.loads, 'the list loaded on the re-join').toBe(before + 1);
        await expect(badge(page)).toHaveCount(0);
        await bell(page).click();
        await expect(list(page)).toContainText('No notifications yet.');
        await expect(rows(page)).toHaveCount(0);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('opening the bell with it unread marks read once, drops it and clears the badge; opening again calls nothing', async ({ page }) => {
        const { api, fake, unexpected } = await openHome(page, [item(1, 'Kept')]);
        await fake.push('notification.created', item(2, 'Forgotten'));
        await expect(badge(page)).toHaveText('2');

        await bell(page).click();
        await expect(badge(page)).toHaveCount(0);
        await expect(rows(page)).toHaveCount(1);
        await expect(list(page)).toContainText('Kept');
        await expect(list(page)).not.toContainText('Forgotten');
        await page.waitForTimeout(1000);
        expect(api.state.reads, 'POST /api/notifications/read').toBe(1);

        await list(page).getByRole('button', { name: 'Close' }).click();
        await bell(page).click();
        await expect(rows(page)).toHaveCount(1);
        await page.waitForTimeout(1000);
        expect(api.state.reads, 'POST /api/notifications/read after opening again').toBe(1);
        await expect(badge(page)).toHaveCount(0);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });
});

test.describe('a player change on a stubbed API', () => {
    const other = { id: 8, name: 'Alex Winger', email: 'alex.winger@e2e.test' };

    test('an answer for the first player is dropped after the log-out, the second player sees no notifications', async ({ page }) => {
        let player: 'first' | 'second' = 'first';
        const loads = { first: 0, second: 0 };
        const first = item(1, 'For the first player');
        const unexpected = await stubApi(
            page,
            signedInNoGameStubs({
                // The first player's list answers late, after the log-out and the log-in; the second player's answers at once.
                'GET /api/notifications': () => {
                    loads[player]++;
                    return player === 'first' ? { json: { data: [first], unread: 1 }, delay: 3000 } : { json: { data: [], unread: 0 } };
                },
                'POST /api/auth/logout': { status: 204 },
                'POST /api/auth/login': () => {
                    player = 'second';
                    return { json: { user: other } };
                },
            }),
        );
        await page.goto('/account');
        await expect(page.getByTestId('live-state')).toHaveText('Connected');
        await expect.poll(() => loads.first, 'the first list was asked for').toBeGreaterThanOrEqual(1);

        await page.getByRole('button', { name: 'Log out', exact: true }).click();
        await expect(page).toHaveURL(/\/login/);
        await submitLogin(page, { name: other.name, email: other.email, password: 'pw-other-secret' });
        await expectHomeWithoutGame(page);
        await expect.poll(() => loads.second, 'the second list was asked for').toBeGreaterThanOrEqual(1);

        // The first answer arrives about now; wait past it.
        await page.waitForTimeout(3500);
        await expect(badge(page)).toHaveCount(0);
        await bell(page).click();
        await expect(list(page)).toContainText('No notifications yet.');
        await expect(list(page).getByTestId('notification')).toHaveCount(0);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });
});

// Real API and real Reverb. The Account page's "Test" sends the player a test notification; it arrives over the
// websocket.

const TEST_TEXT = 'Test notification: the live connection works.';

async function openAccount(page: Page): Promise<void> {
    await page.goto('/account');
    await expect(page.getByTestId('live-state')).toHaveText('Connected');
}

async function secondDevice(browser: Browser, player: Player): Promise<Page> {
    const context = await browser.newContext();
    const page2 = await context.newPage();
    await login(page2, player);
    await expectHomeWithoutGame(page2);
    return page2;
}

test.describe('the bell on the real stack', () => {
    test('opening marks the notifications read and the list survives a reload', async ({ page }) => {
        await register(page);
        await openAccount(page);
        await page.getByRole('button', { name: 'Test', exact: true }).click();
        await expect(badge(page)).toHaveText('1');
        await bell(page).click();
        await expect(list(page).getByTestId('notification')).toContainText(TEST_TEXT);
        await expect(badge(page)).toHaveCount(0);
        await list(page).getByRole('button', { name: 'Close' }).click();

        const loaded = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/notifications' && r.request().method() === 'GET');
        await page.reload();
        await loaded;
        await expect(bell(page)).toBeVisible();
        await expect(badge(page)).toHaveCount(0);
        await bell(page).click();
        await expect(list(page).getByTestId('notification')).toHaveCount(1);
    });

    test('a second device of the same player shows the list and gets new ones live', async ({ page, browser }) => {
        const player = await register(page);
        await openAccount(page);
        await page.getByRole('button', { name: 'Test', exact: true }).click();
        await expect(badge(page)).toHaveText('1');

        const page2 = await secondDevice(browser, player);
        await expect(badge(page2)).toHaveText('1');
        await bell(page2).click();
        await expect(list(page2).getByTestId('notification')).toHaveCount(1);
        await list(page2).getByRole('button', { name: 'Close' }).click();
        await openAccount(page2);
        await expect(badge(page2)).toHaveCount(0);

        // Both devices are on /account and connected: "Test" on the first raises the badge of the second, live.
        await page.getByRole('button', { name: 'Test', exact: true }).click();
        await expect(badge(page2)).toHaveText('1');
        await page2.context().close();
    });

    test('the bell is in the match HUD and a new notification raises its badge there', async ({ page }) => {
        await register(page);
        await kickOff(page);
        await expect(bell(page)).toBeVisible();
        await expect(badge(page)).toHaveCount(0);
        expect(await ping(page)).toBe(202);
        await expect(badge(page)).toHaveText('1');
        await bell(page).click();
        await expect(list(page).getByTestId('notification')).toContainText(TEST_TEXT);
    });

    test('the bell is in the HUD of a single play too', async ({ page }) => {
        await register(page);
        await startSingle(page, 'Quickfire');
        await expect(bell(page)).toBeVisible();
        expect(await ping(page)).toBe(202);
        await expect(badge(page)).toHaveText('1');
    });
});

// The ring on the real stack (issue #50): friend requests, acceptances and versus challenges arrive over the real
// Reverb. A page that should ring is prepared before it loads (readyForRing); the other player is a newPlayerPage.

/** A page that records the ring from its first load: online tracking, Sound on, its oscillators, the bell's motion, motion on. */
async function readyForRing(page: Page): Promise<void> {
    watchLive(page);
    await soundOn(page);
    await recordOscillators(page);
    await watchBellMotion(page);
    await page.emulateMedia({ reducedMotion: 'no-preference' });
}

/** The notification rows of the open list. */
function rows(page: Page) {
    return list(page).getByTestId('notification');
}

/** The row's text is exactly `text`, as plain text (no element inside it). */
async function expectPlainText(row: Locator, text: string): Promise<void> {
    const p = row.locator('p');
    await expect(p).toHaveText(exact(text));
    expect(await p.evaluate((el) => el.childElementCount), 'elements inside the text').toBe(0);
}

/** A request row of the Requests tab ("Incoming" or "Outgoing") with this player's name. */
function requestRow(page: Page, region: 'Incoming' | 'Outgoing', name: string) {
    return page.getByRole('region', { name: region, exact: true }).getByRole('listitem').filter({ hasText: name });
}

/** Opens the Requests tab of /friends through the nav. */
async function openRequests(page: Page): Promise<void> {
    await friendsLink(page).click();
    await expect(page).toHaveURL(/\/friends$/);
    await openFriendsTab(page, 'Requests');
}

/** Accepts or declines the incoming request of `name` on `page` and waits for the API's 200. */
async function respond(page: Page, name: string, action: 'Accept' | 'Decline'): Promise<void> {
    await openRequests(page);
    const answered = page.waitForResponse((r) => r.request().method() === 'POST' && /\/api\/friends\/requests\/\d+\/(accept|decline)$/.test(new URL(r.url()).pathname));
    await requestRow(page, 'Incoming', name).getByRole('button', { name: action }).click();
    expect((await answered).status()).toBe(200);
}

/** Cancels the outgoing request to `name` on `page`, which stands on the Requests tab, and waits for the API's 204. */
async function cancelRequest(page: Page, name: string): Promise<void> {
    const cancelled = page.waitForResponse((r) => r.request().method() === 'DELETE' && /\/api\/friends\/requests\/\d+$/.test(new URL(r.url()).pathname));
    await requestRow(page, 'Outgoing', name).getByRole('button', { name: 'Cancel' }).click();
    expect((await cancelled).status()).toBe(204);
}

/** Reloads the page and waits for the bell's list it loads (GET /api/notifications). */
async function reloadList(page: Page): Promise<void> {
    const loaded = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/notifications' && r.request().method() === 'GET' && r.status() === 200);
    await page.reload();
    await loaded;
}

/** Opens the bell's list (marking everything read) and closes it again. */
async function readAll(page: Page): Promise<void> {
    await bell(page).click();
    await expect(badge(page)).toHaveCount(0);
    await list(page).getByRole('button', { name: 'Close' }).click();
    await expect(list(page)).toHaveCount(0);
}

/**
 * After a friend action the other page got nothing: a Test notification sent now (the one queue worker delivers in
 * order) is its only new one. `known` is how many of its earlier notifications (all read) the server still holds: the
 * list the open bell marks read comes back with those and the Test one. `heard` chimes had played.
 */
async function expectQuiet(page: Page, known: number, heard: number): Promise<void> {
    expect(await chimes(page), 'chimes before the Test notification').toBe(heard);
    expect(await ping(page)).toBe(202);
    await expect(badge(page)).toHaveText('1');
    await expect.poll(() => chimes(page), 'chimes after the Test notification').toBe(heard + 1);
    await bell(page).click();
    await expect(rows(page)).toHaveCount(known + 1);
    await expectPlainText(rows(page).first(), TEST_TEXT);
    expect(await chimes(page), 'chimes once the list is open').toBe(heard + 1);
}

test.describe('the ring on the real stack', () => {
    test('a friend request rings the receiver live: badge, shake, one chime, the text as plain text', async ({ page, newPlayerPage }) => {
        await readyForRing(page);
        const b = await registerOnline(page);
        const a = await newPlayerPage();
        expect(await bellMoved(page), 'the bell before the request').toBe(false);

        expect((await sendFriendRequest(a.page, b.player.email)).status()).toBe(201);
        await expect(badge(page)).toHaveText('1');
        await expect.poll(() => bellMoved(page), 'the bell shook').toBe(true);
        await expect.poll(() => chimes(page), 'chimes').toBe(1);

        await bell(page).click();
        await expect(rows(page)).toHaveCount(1);
        await expectPlainText(rows(page).first(), `${a.player.name} sent you a friend request.`);
        await expect(badge(page)).toHaveCount(0);
        expect(await chimes(page), 'chimes once the list is open').toBe(1);
    });

    test('an accepted request rings the original sender live with the accepted text', async ({ page, newPlayerPage }) => {
        await readyForRing(page);
        const a = await registerOnline(page);
        const b = await newPlayerPage();
        expect((await sendFriendRequest(page, b.player.email)).status()).toBe(201);
        await expect(badge(b.page)).toHaveText('1');
        expect(await chimes(page), 'the sender heard nothing for its own request').toBe(0);
        await expect(badge(page)).toHaveCount(0);

        await respond(b.page, a.player.name, 'Accept');
        await expect(badge(page)).toHaveText('1');
        await expect.poll(() => bellMoved(page), 'the bell shook').toBe(true);
        await expect.poll(() => chimes(page), 'chimes').toBe(1);

        await bell(page).click();
        await expect(rows(page)).toHaveCount(1);
        await expectPlainText(rows(page).first(), `${b.player.name} accepted your friend request.`);
        await expect(badge(page)).toHaveCount(0);
    });

    test('a declined request leaves the sender quiet', async ({ page, newPlayerPage }) => {
        await readyForRing(page);
        const a = await registerOnline(page);
        const b = await newPlayerPage();
        expect((await sendFriendRequest(page, b.player.email)).status()).toBe(201);
        await expect(badge(b.page)).toHaveText('1');

        await respond(b.page, a.player.name, 'Decline');
        await expectQuiet(page, 0, 0);
    });

    test('a cancel updates the receiver’s row in place and rings nothing', async ({ page, newPlayerPage }) => {
        await readyForRing(page);
        const b = await registerOnline(page);
        const a = await newPlayerPage();
        expect((await sendFriendRequest(a.page, b.player.email)).status()).toBe(201);
        await expect(badge(page)).toHaveText('1');
        await expect.poll(() => chimes(page)).toBe(1);
        await readAll(page);

        await cancelRequest(a.page, b.player.name);
        // No new notification: the list holds the request's row, now with its outcome, and the Test one.
        await expectQuiet(page, 1, 1);
        await expectPlainText(rows(page).nth(1), `${a.player.name} sent you a friend request. Request cancelled.`);
        await expectNoActions(rows(page).nth(1));
    });

    test('a removed friend stays quiet', async ({ page, newPlayerPage }) => {
        await readyForRing(page);
        const b = await registerOnline(page);
        const a = await newPlayerPage();
        expect((await sendFriendRequest(a.page, b.player.email)).status()).toBe(201);
        await expect(badge(page)).toHaveText('1');
        await expect.poll(() => chimes(page)).toBe(1);
        await readAll(page);
        await respond(page, a.player.name, 'Accept');
        await expect(badge(a.page)).toHaveText('1');

        // The sender's Friends list shows the new friend after a reload.
        await a.page.reload();
        await openFriendsTab(a.page, 'Friends');
        const friend = a.page.getByRole('tabpanel', { name: 'Friends', exact: true }).getByRole('listitem').filter({ hasText: b.player.name });
        await friend.getByRole('button', { name: 'Remove' }).click();
        const removed = a.page.waitForResponse((r) => r.request().method() === 'DELETE' && /\/api\/friends\/\d+$/.test(new URL(r.url()).pathname));
        await a.page.getByRole('dialog').getByRole('button', { name: 'Remove', exact: true }).click();
        expect((await removed).status()).toBe(204);
        await expectQuiet(page, 1, 1);
    });

    test('a cancelled request’s notification stays after a reload, unread, with its outcome and no buttons', async ({ page, newPlayerPage }) => {
        const b = await registerOnline(page);
        const a = await newPlayerPage();
        expect((await sendFriendRequest(a.page, b.player.email)).status()).toBe(201);
        // Live first: the request's notification has arrived before the cancel and the reload.
        await expect(badge(page)).toHaveText('1');

        await cancelRequest(a.page, b.player.name);

        await reloadList(page);
        await expect(badge(page)).toHaveText('1');
        await bell(page).click();
        await expect(rows(page)).toHaveCount(1);
        await expectPlainText(rows(page).first(), `${a.player.name} sent you a friend request. Request cancelled.`);
        await expectNoActions(rows(page).first());
    });

    test('a request declined on the Friends page stays in the decliner’s list after a reload, with its outcome and no buttons', async ({ page, newPlayerPage }) => {
        const b = await registerOnline(page);
        const a = await newPlayerPage();
        expect((await sendFriendRequest(a.page, b.player.email)).status()).toBe(201);
        await expect(badge(page)).toHaveText('1');

        await respond(page, a.player.name, 'Decline');

        await reloadList(page);
        await expect(badge(page)).toHaveText('1');
        await bell(page).click();
        await expect(rows(page)).toHaveCount(1);
        await expectPlainText(rows(page).first(), `${a.player.name} sent you a friend request. Declined.`);
        await expectNoActions(rows(page).first());
    });

    test('a request cancelled while the receiver’s tab is open shows its outcome when the bell opens: one read call, the badge clears', async ({
        page,
        newPlayerPage,
    }) => {
        const b = await registerOnline(page);
        const a = await newPlayerPage();
        expect((await sendFriendRequest(a.page, b.player.email)).status()).toBe(201);
        await expect(badge(page)).toHaveText('1');

        await cancelRequest(a.page, b.player.name);

        let reads = 0;
        page.on('request', (r) => {
            if (r.method() === 'POST' && new URL(r.url()).pathname === '/api/notifications/read') reads++;
        });
        await bell(page).click();
        await expect(badge(page)).toHaveCount(0);
        await expect(rows(page)).toHaveCount(1);
        await expectPlainText(rows(page).first(), `${a.player.name} sent you a friend request. Request cancelled.`);
        await expectNoActions(rows(page).first());
        await page.waitForTimeout(1000);
        expect(reads, 'POST /api/notifications/read').toBe(1);

        await list(page).getByRole('button', { name: 'Close' }).click();
        await bell(page).click();
        await expect(rows(page)).toHaveCount(1);
        await page.waitForTimeout(1000);
        expect(reads, 'POST /api/notifications/read after opening again').toBe(1);
    });

    test('a versus challenge rings the opponent live and its Invite text is still listed', async ({ page, newPlayerPage }) => {
        await readyForRing(page);
        const b = await registerOnline(page);
        const a = await newPlayerPage();

        await sendChallenge(a.page, b.player.email);
        await expect(inviteBanner(page)).toContainText(`${a.player.name} challenged you.`);
        await expect(badge(page)).toHaveText('1');
        await expect.poll(() => bellMoved(page), 'the bell shook').toBe(true);
        await expect.poll(() => chimes(page), 'chimes').toBe(1);

        await bell(page).click();
        await expect(rows(page)).toHaveCount(1);
        await expectPlainText(rows(page).first(), `${a.player.name} challenged you.`);
    });
});

// Answering from the bell on the real stack (issue #72). `page` is the player who is asked (B); A is a newPlayerPage.

/** The answer of the POST whose path matches. */
function answerOf(page: Page, path: RegExp) {
    return page.waitForResponse((r) => r.request().method() === 'POST' && path.test(new URL(r.url()).pathname));
}

const REQUEST_ANSWER = /\/api\/friends\/requests\/\d+\/(accept|decline)$/;
const INVITE_ANSWER = /\/api\/versus\/invites\/\d+\/(accept|decline)$/;

/** A sends `page`'s player a friend request while their bell is closed: the Friends badge and the bell's rise live. */
async function receiveRequest(page: Page, newPlayerPage: () => Promise<Contender>): Promise<{ a: Contender; b: Contender }> {
    const b: Contender = { page, ...(await registerOnline(page)) };
    const a = await newPlayerPage();
    await expect(friendsBadge(page)).toHaveCount(0);
    await expect(badge(page)).toHaveCount(0);
    expect((await sendFriendRequest(a.page, b.player.email)).status()).toBe(201);
    await expect(friendsBadge(page)).toHaveText('1');
    await expect(badge(page)).toHaveText('1');
    return { a, b };
}

/** Opens the bell and returns its only row, which shows `text` with Accept and Decline. */
async function openOffer(page: Page, text: string): Promise<Locator> {
    await bell(page).click();
    await expect(rows(page)).toHaveCount(1);
    const row = rows(page).first();
    await expectPlainText(row, text);
    await expect(action(row, 'Accept')).toBeVisible();
    await expect(action(row, 'Decline')).toBeVisible();
    return row;
}

test.describe('friend requests answered from the bell, on the real stack', () => {
    test('Accept: the row reads Accepted without buttons, the Friends badge drops and the sender is told live', async ({ page, newPlayerPage }) => {
        const { a, b } = await receiveRequest(page, newPlayerPage);
        const row = await openOffer(page, `${a.player.name} sent you a friend request.`);

        const answered = answerOf(page, REQUEST_ANSWER);
        await action(row, 'Accept').click();
        expect((await answered).status()).toBe(200);
        await expectPlainText(row, `${a.player.name} sent you a friend request. Accepted.`);
        await expectNoActions(row);
        await expect(friendsBadge(page)).toHaveCount(0);
        await expect(list(page)).toBeVisible();
        expect(new URL(page.url()).pathname, 'no navigation').toBe('/');

        await expect(badge(a.page)).toHaveText('1');
        await bell(a.page).click();
        await expect(rows(a.page)).toHaveCount(1);
        await expectPlainText(rows(a.page).first(), `${b.player.name} accepted your friend request.`);
    });

    test('Decline: the row reads Declined without buttons, the Friends badge drops and the sender gets nothing', async ({ page, newPlayerPage }) => {
        const { a } = await receiveRequest(page, newPlayerPage);
        const row = await openOffer(page, `${a.player.name} sent you a friend request.`);

        const answered = answerOf(page, REQUEST_ANSWER);
        await action(row, 'Decline').click();
        expect((await answered).status()).toBe(200);
        await expectPlainText(row, `${a.player.name} sent you a friend request. Declined.`);
        await expectNoActions(row);
        await expect(friendsBadge(page)).toHaveCount(0);
        expect(new URL(page.url()).pathname, 'no navigation').toBe('/');

        const theirs = await apiCall<{ data: unknown[] }>(a.page, 'GET', '/notifications');
        expect(theirs.json.data, 'the sender’s notifications').toEqual([]);
        await expect(badge(a.page)).toHaveCount(0);
    });

    test('a cancel while the receiver’s bell is open turns the row into Request cancelled, without a reload', async ({ page, newPlayerPage }) => {
        const { a, b } = await receiveRequest(page, newPlayerPage);
        const row = await openOffer(page, `${a.player.name} sent you a friend request.`);

        await cancelRequest(a.page, b.player.name);
        await expectPlainText(row, `${a.player.name} sent you a friend request. Request cancelled.`);
        await expectNoActions(row);
        await expect(rows(page)).toHaveCount(1);
        await expect(friendsBadge(page)).toHaveCount(0);
    });

    test('accepted in another tab: Accept on the stale row gets 404 and the row reads Accepted without buttons', async ({ page, newPlayerPage }) => {
        // This tab's socket is a fake one: it gets no live update, as a tab that has not heard yet.
        await fakeRealtime(page);
        const player = await register(page);
        const a = await newPlayerPage();
        expect((await sendFriendRequest(a.page, player.email)).status()).toBe(201);
        await reloadList(page);
        await expect(badge(page)).toHaveText('1');
        const row = await openOffer(page, `${a.player.name} sent you a friend request.`);

        const requests = await apiCall<{ incoming: { id: number }[] }>(page, 'GET', '/friends/requests');
        const elsewhere = await apiCall(page, 'POST', `/friends/requests/${requests.json.incoming[0].id}/accept`);
        expect(elsewhere.status, 'the accept in the other tab').toBe(200);
        await expect(action(row, 'Accept')).toBeVisible();

        const answered = answerOf(page, REQUEST_ANSWER);
        await action(row, 'Accept').click();
        expect((await answered).status()).toBe(404);
        await expectPlainText(row, `${a.player.name} sent you a friend request. Accepted.`);
        await expectNoActions(row);
        await expect(row.getByTestId('notification-gone')).toHaveCount(0);
        await expect(page.getByText('Request not found.')).toHaveCount(0);
    });

    test('a tap on the row closes the sheet and opens the Requests tab with the request under Incoming', async ({ page, newPlayerPage }) => {
        const { a } = await receiveRequest(page, newPlayerPage);
        const row = await openOffer(page, `${a.player.name} sent you a friend request.`);

        await row.getByTestId('notification-open').click();
        await expect(page).toHaveURL(/\/friends\?tab=requests$/);
        await expect(list(page)).toHaveCount(0);
        await expect(page.getByRole('tab', { name: 'Requests', exact: true })).toHaveAttribute('aria-selected', 'true');
        await expect(requestRow(page, 'Incoming', a.player.name)).toBeVisible();
    });
});

// The invite is open for 15 seconds from the challenge.
test.describe('invites answered from the bell, on the real stack', () => {
    /** A challenges `page`'s player and that player opens the bell on the invite's row. */
    async function challenged(page: Page, newPlayerPage: () => Promise<Contender>): Promise<{ a: Contender; row: Locator }> {
        const b = await registerOnline(page);
        const a = await newPlayerPage();
        await sendChallenge(a.page, b.player.email);
        await expect(badge(page)).toHaveText('1');
        return { a, row: await openOffer(page, `${a.player.name} challenged you.`) };
    }

    test('Decline: the row reads Declined without buttons, the banner goes for both and the URL stays', async ({ page, newPlayerPage }) => {
        const { a, row } = await challenged(page, newPlayerPage);

        const answered = answerOf(page, INVITE_ANSWER);
        await action(row, 'Decline').click();
        expect((await answered).status()).toBe(200);
        await expectPlainText(row, `${a.player.name} challenged you. Declined.`);
        await expectNoActions(row);
        expect(new URL(page.url()).pathname, 'no navigation').toBe('/');
        await expect(inviteBanner(a.page)).toHaveCount(0);
        // The open list hides the banner anyway: it is looked for once the list is closed.
        await list(page).getByRole('button', { name: 'Close' }).click();
        await expect(list(page)).toHaveCount(0);
        await expect(inviteBanner(page)).toHaveCount(0);
    });

    test('Accept: both players go into the battle and the row reads Accepted without buttons', async ({ page, newPlayerPage }) => {
        const { a, row } = await challenged(page, newPlayerPage);

        const answered = answerOf(page, INVITE_ANSWER);
        await action(row, 'Accept').click();
        expect((await answered).status()).toBe(201);
        await expectBattleLoaded(page);
        await expectBattleLoaded(a.page);
        await expect(list(page)).toHaveCount(0);

        await bell(page).click();
        await expectPlainText(rows(page).first(), `${a.player.name} challenged you. Accepted.`);
        await expectNoActions(rows(page).first());
    });

    test('a tap on the row closes the sheet and opens /versus', async ({ page, newPlayerPage }) => {
        const { row } = await challenged(page, newPlayerPage);

        await row.getByTestId('notification-open').click();
        await expect(page).toHaveURL(/\/versus$/);
        await expect(list(page)).toHaveCount(0);
        await expect(page.getByRole('heading', { name: 'Versus', level: 1 })).toBeVisible();
    });
});

test.describe('deletes reach the player’s other tab, on the real stack', () => {
    test('one deleted row leaves the other tab, and "Delete all" empties it, without a reload', async ({ page }) => {
        await registerOnline(page);
        const other = await page.context().newPage();
        watchLive(other);
        await other.goto('/');
        await expectHomeWithoutGame(other);
        await expectOnline(other);

        expect(await ping(page)).toBe(202);
        expect(await ping(page)).toBe(202);
        await expect(badge(page)).toHaveText('2');
        await expect(badge(other)).toHaveText('2');
        await bell(other).click();
        await expect(rows(other)).toHaveCount(2);
        await bell(page).click();
        await expect(rows(page)).toHaveCount(2);

        const one = page.waitForResponse((r) => r.request().method() === 'DELETE' && /\/api\/notifications\/[^/]+$/.test(new URL(r.url()).pathname));
        await deleteButton(rows(page).first()).click();
        expect((await one).status()).toBe(204);
        await expect(rows(page)).toHaveCount(1);
        await expect(rows(other)).toHaveCount(1);

        expect(await ping(page)).toBe(202);
        await expect(rows(page)).toHaveCount(2);
        await expect(rows(other)).toHaveCount(2);
        const every = page.waitForResponse((r) => r.request().method() === 'DELETE' && new URL(r.url()).pathname === '/api/notifications');
        await deleteAll(page).click();
        await confirmDelete(page).getByRole('button', { name: 'Delete all', exact: true }).click();
        expect((await every).status()).toBe(204);
        await expect(rows(page)).toHaveCount(0);
        await expect(rows(other)).toHaveCount(0);
        await expect(list(other)).toContainText('No notifications yet.');

        const left = await apiCall<{ data: unknown[]; unread: number }>(page, 'GET', '/notifications');
        expect(left.json).toEqual({ data: [], unread: 0 });
    });
});
