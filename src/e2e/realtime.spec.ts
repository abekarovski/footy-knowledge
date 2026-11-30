import type { Browser, Page, WebSocket, WebSocketRoute } from '@playwright/test';
import { request as httpRequest } from 'node:http';
import { request as httpsRequest } from 'node:https';
import { expect, expectHomeWithoutGame, login, register, submitLogin, test, type Player } from './support';

// The realtime connection (issue #37), against the real Reverb of the stack: the client connects after login on a
// signed-in page, joins the player's private channel, reconnects by itself and closes on logout; a guest opens no
// socket. New accounts per test (support.ts register).

const TEST_TEXT = 'Test notification: the live connection works.';

function badge(page: Page) {
    return page.getByTestId('bell-badge');
}

function bell(page: Page) {
    return page.getByRole('button', { name: 'Notifications' });
}

function liveState(page: Page) {
    return page.getByTestId('live-state');
}

function testButton(page: Page) {
    return page.getByRole('button', { name: 'Test', exact: true });
}

/** Every websocket of the page to Reverb (`/app/`), with the frames it sent and received so far. */
interface Socket {
    ws: WebSocket;
    sent: string[];
    received: string[];
}

function watchSockets(page: Page): Socket[] {
    const sockets: Socket[] = [];
    page.on('websocket', (ws) => {
        if (!new URL(ws.url()).pathname.startsWith('/app/')) return;
        const socket: Socket = { ws, sent: [], received: [] };
        ws.on('framesent', (frame) => socket.sent.push(String(frame.payload)));
        ws.on('framereceived', (frame) => socket.received.push(String(frame.payload)));
        sockets.push(socket);
    });
    return sockets;
}

/** The frames of every socket that carry this Pusher event (and, when given, this channel). */
function frames(list: string[], event: string, channel?: string): string[] {
    return list.filter((payload) => {
        const message = JSON.parse(payload) as { event?: string; channel?: string; data?: { channel?: string } | string };
        if (message.event !== event) return false;
        if (channel === undefined) return true;
        const data = typeof message.data === 'string' ? (JSON.parse(message.data) as { channel?: string }) : message.data;
        return message.channel === channel || data?.channel === channel;
    });
}

async function userId(page: Page): Promise<number> {
    return page.evaluate(async () => ((await (await fetch('/api/auth/me', { headers: { Accept: 'application/json' } })).json()) as { user: { id: number } }).user.id);
}

async function openAccount(page: Page): Promise<void> {
    await page.getByTestId('app-nav').getByRole('link', { name: 'Account' }).click();
    await expect(page).toHaveURL(/\/account$/);
    await expect(liveState(page)).toHaveText('Connected');
}

test('the client connects after login and joins the private channel of the player', async ({ page }) => {
    const sockets = watchSockets(page);
    await register(page);
    await openAccount(page);

    const channel = `private-users.${await userId(page)}`;
    expect(sockets.length, 'sockets to /app/').toBeGreaterThan(0);
    await expect.poll(() => sockets.flatMap((s) => frames(s.sent, 'pusher:subscribe', channel)).length, 'a pusher:subscribe frame for the channel').toBeGreaterThan(0);
    await expect
        .poll(() => sockets.flatMap((s) => frames(s.received, 'pusher_internal:subscription_succeeded', channel)).length, 'the subscription was accepted')
        .toBeGreaterThan(0);
});

test('"Test" raises the bell badge live, without a reload', async ({ page }) => {
    await register(page);
    await openAccount(page);
    await page.evaluate(() => ((window as unknown as { __noReload: number }).__noReload = 1));

    await expect(badge(page)).toHaveCount(0);
    await testButton(page).click();
    await expect(badge(page)).toHaveText('1');
    expect(await page.evaluate(() => (window as unknown as { __noReload?: number }).__noReload), 'the page was not reloaded').toBe(1);

    await bell(page).click();
    const rows = page.getByRole('dialog', { name: 'Notifications' }).getByTestId('notification');
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText(TEST_TEXT);
});

test('with the websocket blocked the badge changes only after a reload', async ({ page }) => {
    // A mocked socket that never answers: the page never connects to the server.
    await page.routeWebSocket(/\/app\//, () => {});
    await register(page);
    await page.getByTestId('app-nav').getByRole('link', { name: 'Account' }).click();
    await expect(liveState(page)).toHaveText(/Connecting|Offline/);

    const pinged = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/realtime/ping' && r.request().method() === 'POST');
    await testButton(page).click();
    expect((await pinged).status()).toBe(202);
    await page.waitForTimeout(3000);
    await expect(badge(page)).toHaveCount(0);

    await page.reload();
    await expect(badge(page)).toHaveText('1');
    await bell(page).click();
    await expect(page.getByRole('dialog', { name: 'Notifications' }).getByTestId('notification')).toContainText(TEST_TEXT);
});

test('a second player gets no notification and no badge change', async ({ page, browser }) => {
    await register(page);
    await openAccount(page);

    const context = await browser.newContext();
    const other = await context.newPage();
    await register(other);
    await openAccount(other);

    await testButton(page).click();
    await expect(badge(page)).toHaveText('1');
    await other.waitForTimeout(3000);
    await expect(badge(other)).toHaveCount(0);
    const stored = await other.evaluate(async () => (await (await fetch('/api/notifications', { headers: { Accept: 'application/json' } })).json()) as { data: unknown[]; unread: number });
    expect(stored).toEqual({ data: [], unread: 0 });
    await context.close();
});

test('the client reconnects by itself after the socket is dropped', async ({ page }) => {
    const routes: WebSocketRoute[] = [];
    await page.routeWebSocket(/\/app\//, (ws) => {
        routes.push(ws);
        ws.connectToServer();
    });
    const sockets = watchSockets(page);
    await register(page);
    await openAccount(page);
    const channel = `private-users.${await userId(page)}`;
    const subscribes = () => sockets.flatMap((s) => frames(s.sent, 'pusher:subscribe', channel)).length;
    await page.evaluate(() => ((window as unknown as { __noReload: number }).__noReload = 1));
    const before = subscribes();
    expect(routes.length, 'sockets before the drop').toBeGreaterThan(0);

    // Close the page's side of the socket with Pusher's "reconnect at once" code.
    await routes[routes.length - 1].close({ code: 4200, reason: 'dropped by the test' });
    await expect.poll(subscribes, 'a second pusher:subscribe frame').toBeGreaterThan(before);
    await expect(liveState(page)).toHaveText('Connected');
    expect(await page.evaluate(() => (window as unknown as { __noReload?: number }).__noReload), 'the page was not reloaded').toBe(1);

    await testButton(page).click();
    await expect(badge(page)).toHaveText('1');
});

test('after a log-out and a log-in in the same tab the private channel still subscribes and "Test" raises the badge', async ({ page }) => {
    const sockets = watchSockets(page);
    const player = await register(page);
    await openAccount(page);

    await page.getByRole('button', { name: 'Log out', exact: true }).click();
    await expect(page).toHaveURL(/\/login/);
    // No reload from here on: the page shell (and its csrf-token meta) is the one of the first sign-in.
    await page.evaluate(() => ((window as unknown as { __noReload: number }).__noReload = 1));
    await submitLogin(page, player);
    await expectHomeWithoutGame(page);
    await openAccount(page);

    const channel = `private-users.${await userId(page)}`;
    await expect
        .poll(() => sockets.flatMap((s) => frames(s.received, 'pusher_internal:subscription_succeeded', channel)).length, 'the channel was accepted after the second login')
        .toBeGreaterThan(0);
    await expect(badge(page)).toHaveCount(0);
    await testButton(page).click();
    await expect(badge(page)).toHaveText('1');
    expect(await page.evaluate(() => (window as unknown as { __noReload?: number }).__noReload), 'the page was not reloaded').toBe(1);
});

test('logout closes the websocket', async ({ page }) => {
    const sockets = watchSockets(page);
    await register(page);
    await openAccount(page);
    const socket = sockets[sockets.length - 1];
    expect(socket.ws.isClosed(), 'the socket is open before logout').toBe(false);

    await page.getByRole('button', { name: 'Log out', exact: true }).click();
    await expect(page).toHaveURL(/\/login/);
    await expect.poll(() => socket.ws.isClosed(), 'the socket closed').toBe(true);
});

/** The same player signed in on a second device (its own browser context), on Account with the live connection up. */
async function secondDevice(browser: Browser, player: Player): Promise<{ device: Page; sockets: Socket[] }> {
    const context = await browser.newContext();
    const device = await context.newPage();
    const sockets = watchSockets(device);
    await login(device, player);
    await expectHomeWithoutGame(device);
    await openAccount(device);
    return { device, sockets };
}

/** A device whose session was ended elsewhere leaves the app and the channel by itself, and gets nothing after that. */
async function expectEnded(device: Page, sockets: Socket[], sender: Page): Promise<void> {
    await expect(device).toHaveURL(/\/login/);
    await expect(bell(device)).toHaveCount(0);
    await expect.poll(() => sockets.every((s) => s.ws.isClosed()), 'every socket of the ended device closed').toBe(true);

    // A notification sent afterwards reaches the device that kept its session, never the ended one.
    await expect(badge(sender)).toHaveCount(0);
    await testButton(sender).click();
    await expect(badge(sender)).toHaveText('1');
    await device.waitForTimeout(2000);
    expect(sockets.flatMap((s) => frames(s.received, 'notification.created')), 'notification.created frames on the ended device').toEqual([]);
    await expect(liveState(sender)).toHaveText('Connected');
}

test('"Log out other devices" sends an open tab of another device to the login page and cuts its channel', async ({ page, browser }) => {
    const player = await register(page);
    await openAccount(page);
    const { device, sockets } = await secondDevice(browser, player);
    await device.evaluate(() => ((window as unknown as { __noReload: number }).__noReload = 1));

    await page.getByRole('region', { name: 'Other devices', exact: true }).getByRole('button', { name: 'Log out other devices' }).click();

    await expectEnded(device, sockets, page);
    expect(await device.evaluate(() => (window as unknown as { __noReload?: number }).__noReload), 'the ended device was not reloaded').toBe(1);
    await device.context().close();
});

test('a password change sends an open tab of another device to the login page and cuts its channel', async ({ page, browser }) => {
    const player = await register(page);
    await openAccount(page);
    const { device, sockets } = await secondDevice(browser, player);

    const password = page.getByRole('region', { name: 'Password', exact: true });
    const next = `${player.password}-new`;
    await password.getByLabel('Current password').fill(player.password);
    await password.getByLabel('New password', { exact: true }).fill(next);
    await password.getByLabel('New password again', { exact: true }).fill(next);
    await password.getByRole('button', { name: 'Change password' }).click();

    await expectEnded(device, sockets, page);
    await device.context().close();
});

test.describe('a guest', () => {
    for (const path of ['/login', '/register']) {
        test(`opens no websocket and has no bell on ${path}`, async ({ page }) => {
            const sockets = watchSockets(page);
            await page.goto(path);
            await expect(page.getByRole('heading', { name: path === '/login' ? 'Log in' : 'Create an account' })).toBeVisible();
            await page.waitForLoadState('networkidle');
            expect(sockets.length, 'sockets to /app/').toBe(0);
            await expect(bell(page)).toHaveCount(0);
        });
    }
});

test.describe('the origin of the handshake', () => {
    /**
     * A websocket handshake to Reverb written by hand, so the Origin header is the one given (a browser page on
     * another origin is blocked from reaching a local address before Reverb sees it). Resolves with the HTTP status
     * and the text Reverb sends first: the frames after the 101, as far as they are text.
     */
    function handshake(url: URL, origin: string): Promise<{ status: number; text: string }> {
        return new Promise((resolve, reject) => {
            // The main stack serves https through Traefik with a local certificate (the config ignores HTTPS errors).
            const send = url.protocol === 'https:' ? httpsRequest : httpRequest;
            const request = send(url, {
                rejectUnauthorized: false,
                headers: {
                    Connection: 'Upgrade',
                    Upgrade: 'websocket',
                    'Sec-WebSocket-Version': '13',
                    'Sec-WebSocket-Key': 'dGhlIHNhbXBsZSBub25jZQ==',
                    Origin: origin,
                },
            });
            const timer = setTimeout(() => request.destroy(new Error('no answer from Reverb')), 8000);
            request.on('upgrade', (response, socket, head) => {
                const chunks: Buffer[] = [head];
                socket.on('data', (chunk: Buffer) => chunks.push(chunk));
                // Reverb closes a refused connection by itself; an accepted one is closed here after the first frames.
                setTimeout(() => socket.destroy(), 1500);
                socket.on('close', () => {
                    clearTimeout(timer);
                    resolve({ status: response.statusCode ?? 0, text: Buffer.concat(chunks).toString('utf8') });
                });
            });
            request.on('response', (response) => {
                clearTimeout(timer);
                resolve({ status: response.statusCode ?? 0, text: '' });
            });
            request.on('error', (error) => {
                clearTimeout(timer);
                reject(error);
            });
            request.end();
        });
    }

    test('another origin is refused, the own origin is let in', async ({ page }) => {
        await page.goto('/login');
        const key = await page.locator('meta[name="reverb-key"]').getAttribute('content');
        expect(key, 'the reverb-key meta').toBeTruthy();
        const meta = await page.locator('meta[name="reverb-port"]').getAttribute('content');
        const app = new URL(page.url());
        const port = meta ?? (app.port || (app.protocol === 'https:' ? '443' : '80'));
        const url = new URL(`${app.protocol === 'https:' ? 'https' : 'http'}://${app.hostname}:${port}/app/${key}?protocol=7&client=js&version=8.6.0`);

        const own = await handshake(url, app.origin);
        expect(own.status).toBe(101);
        expect(own.text).toContain('pusher:connection_established');

        const other = await handshake(url, 'http://other.test');
        expect(other.text).toContain('pusher:error');
        expect(other.text).toContain('4009');
        expect(other.text).not.toContain('pusher:connection_established');
    });
});
