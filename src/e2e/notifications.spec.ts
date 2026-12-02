import type { Browser, Locator, Page } from '@playwright/test';
import {
    bellMoved,
    chimes,
    exact,
    expect,
    expectHomeWithoutGame,
    fakeRealtime,
    fixture,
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
    type Player,
    type Stubs,
} from './support';

// The notifications bell (issue #37): the badge, the list in a sheet, opening marks read, new ones arrive live.
// The first block runs on a stubbed API and a fake websocket (support.ts: stubApi, fakeRealtime); the second plays the
// real API and the real Reverb with new accounts.
// The ring (issue #50): every live `notification.created` shakes the bell's icon (not under reduced motion) and plays
// the chime when Sound is on; what comes with a list load never rings. The chime is seen through the page's Web Audio
// oscillators (recordOscillators, chimes), the shake through the icon's computed transform (watchBellMotion,
// bellMoved). Friend requests and acceptances notify (issue #50); decline, cancel and remove do not, and a cancel or a
// decline deletes the request's notification on the server (nothing is broadcast for it: the list drops it on its
// next load).

interface Item {
    id: string;
    type: string;
    text: string;
    data: Record<string, unknown>;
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
        created_at: `2026-01-15T19:${String(n).padStart(2, '0')}:00+00:00`,
        read_at: readAt,
    };
}

/**
 * The API of the notifications, as the server keeps it: GET answers the list and counts the loads, POST read marks
 * every item read and counts the calls. `deliver` is what the server does when a notification is created: it stores
 * it, then the websocket pushes it.
 */
function notificationsApi(initial: Item[]) {
    const state = { items: structuredClone(initial), loads: 0, reads: 0 };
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
    };
    return { state, stubs };
}

function bell(page: Page) {
    return page.getByRole('button', { name: 'Notifications' });
}

function badge(page: Page) {
    return page.getByTestId('bell-badge');
}

function list(page: Page) {
    return page.getByRole('dialog', { name: 'Notifications' });
}

/** Home of a signed-in stubbed player, the fake socket connected and the bell loaded. */
async function openHome(page: Page, initial: Item[] = []) {
    const api = notificationsApi(initial);
    const unexpected = await stubApi(page, signedInNoGameStubs(api.stubs));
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
    // Notifier::forget() deletes a cancelled or declined request's notification and broadcasts nothing: the next list
    // answer, asked for after the item arrived, leaves it out, and the bell drops it.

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

    test('a cancelled request leaves the receiver quiet', async ({ page, newPlayerPage }) => {
        await readyForRing(page);
        const b = await registerOnline(page);
        const a = await newPlayerPage();
        expect((await sendFriendRequest(a.page, b.player.email)).status()).toBe(201);
        await expect(badge(page)).toHaveText('1');
        await expect.poll(() => chimes(page)).toBe(1);
        await readAll(page);

        const cancelled = a.page.waitForResponse((r) => r.request().method() === 'DELETE' && /\/api\/friends\/requests\/\d+$/.test(new URL(r.url()).pathname));
        await requestRow(a.page, 'Outgoing', b.player.name).getByRole('button', { name: 'Cancel' }).click();
        expect((await cancelled).status()).toBe(204);
        // The cancel deleted the request's notification: the list loaded when the bell opens holds only the Test one.
        await expectQuiet(page, 0, 1);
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

    test('a cancelled request’s notification is gone from the receiver’s list and unread count after a reload', async ({ page, newPlayerPage }) => {
        const b = await registerOnline(page);
        const a = await newPlayerPage();
        expect((await sendFriendRequest(a.page, b.player.email)).status()).toBe(201);
        // Live first: the request's notification has arrived before the cancel and the reload.
        await expect(badge(page)).toHaveText('1');

        const cancelled = a.page.waitForResponse((r) => r.request().method() === 'DELETE' && /\/api\/friends\/requests\/\d+$/.test(new URL(r.url()).pathname));
        await requestRow(a.page, 'Outgoing', b.player.name).getByRole('button', { name: 'Cancel' }).click();
        expect((await cancelled).status()).toBe(204);

        await reloadList(page);
        await expect(badge(page)).toHaveCount(0);
        await bell(page).click();
        await expect(list(page)).toContainText('No notifications yet.');
        await expect(rows(page)).toHaveCount(0);
        await expect(list(page)).not.toContainText(`${a.player.name} sent you a friend request.`);
    });

    test('a declined request’s notification is gone from the decliner’s list and unread count after a reload', async ({ page, newPlayerPage }) => {
        const b = await registerOnline(page);
        const a = await newPlayerPage();
        expect((await sendFriendRequest(a.page, b.player.email)).status()).toBe(201);
        await expect(badge(page)).toHaveText('1');

        await respond(page, a.player.name, 'Decline');

        await reloadList(page);
        await expect(badge(page)).toHaveCount(0);
        await bell(page).click();
        await expect(list(page)).toContainText('No notifications yet.');
        await expect(rows(page)).toHaveCount(0);
        await expect(list(page)).not.toContainText(`${a.player.name} sent you a friend request.`);
    });

    test('a request cancelled while the receiver’s tab is open leaves that tab’s bell when it opens: one read call, the badge clears', async ({
        page,
        newPlayerPage,
    }) => {
        const b = await registerOnline(page);
        const a = await newPlayerPage();
        expect((await sendFriendRequest(a.page, b.player.email)).status()).toBe(201);
        await expect(badge(page)).toHaveText('1');

        const cancelled = a.page.waitForResponse((r) => r.request().method() === 'DELETE' && /\/api\/friends\/requests\/\d+$/.test(new URL(r.url()).pathname));
        await requestRow(a.page, 'Outgoing', b.player.name).getByRole('button', { name: 'Cancel' }).click();
        expect((await cancelled).status()).toBe(204);

        let reads = 0;
        page.on('request', (r) => {
            if (r.method() === 'POST' && new URL(r.url()).pathname === '/api/notifications/read') reads++;
        });
        await bell(page).click();
        await expect(badge(page)).toHaveCount(0);
        await expect(list(page)).toContainText('No notifications yet.');
        await expect(rows(page)).toHaveCount(0);
        await page.waitForTimeout(1000);
        expect(reads, 'POST /api/notifications/read').toBe(1);

        await list(page).getByRole('button', { name: 'Close' }).click();
        await bell(page).click();
        await expect(rows(page)).toHaveCount(0);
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
