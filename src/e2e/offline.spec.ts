import type { Page, Response } from '@playwright/test';
import { expect, expectHomeWithoutGame, ping, register, test } from './support';
import { activeWorker, cacheEntries, workerPrecache, workerScript, workerVersion } from './sw-support';

// The service worker (issue #63): public/build/sw.js, registered with scope / from a lazy chunk once the page has
// loaded. It serves the offline screen (/build/offline.html, precached with two fonts) when a navigation fails for lack
// of network, and nothing else: no /api, /broadcasting, /up or non-GET request, no app code, no cached page in place of
// a server answer. The config blocks service workers; this file allows them. Real stack, chromium and mobile.

test.use({ serviceWorkers: 'allow' });

const PRECACHED = [/^\/build\/assets\/barlow-condensed-latin-800-italic-[\w-]{8}\.woff2$/, /^\/build\/assets\/barlow-latin-400-normal-[\w-]{8}\.woff2$/, /^\/build\/offline\.html$/];

/** The two body styles the offline screen shares with the app. */
async function bodyStyle(page: Page): Promise<{ fontFamily: string; backgroundColor: string }> {
    return page.evaluate(() => {
        const style = getComputedStyle(document.body);
        return { fontFamily: style.fontFamily, backgroundColor: style.backgroundColor };
    });
}

async function expectOfflineScreen(page: Page): Promise<void> {
    await expect(page.getByRole('heading', { name: 'You are offline' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible();
}

/** A registered player on Home with the worker active, then a blank page and the network off. */
async function goOffline(page: Page): Promise<void> {
    await register(page);
    await activeWorker(page);
    // Leave the app first: its live connection would log errors when the network drops under it.
    await page.goto('about:blank');
    await page.context().setOffline(true);
}

test('the worker and the offline screen are served uncached, the worker with scope / allowed', async ({ request }) => {
    const worker = await request.get('/build/sw.js');
    expect(worker.status()).toBe(200);
    expect(worker.headers()['content-type']).toMatch(/javascript/);
    expect(worker.headers()['cache-control']).toContain('no-cache');
    expect(worker.headers()['service-worker-allowed']).toBe('/');

    const screen = await request.get('/build/offline.html');
    expect(screen.status()).toBe(200);
    expect(screen.headers()['content-type']).toContain('text/html');
    expect(screen.headers()['cache-control']).toContain('no-cache');
});

test("offline, / shows the offline screen with the app's fonts and colours", async ({ page }) => {
    await register(page);
    await activeWorker(page);
    const app = await bodyStyle(page);
    await page.goto('about:blank');
    await page.context().setOffline(true);

    await page.goto('/');
    await expectOfflineScreen(page);
    const loaded = await page.evaluate(async () => {
        await document.fonts.ready;
        const faces: string[] = [];
        document.fonts.forEach((f) => {
            if (f.status === 'loaded') faces.push(`${f.family.replace(/["']/g, '')} ${f.weight} ${f.style}`);
        });
        return faces;
    });
    expect(loaded).toEqual(expect.arrayContaining(['Barlow 400 normal', 'Barlow Condensed 800 italic']));
    expect(await bodyStyle(page)).toEqual(app);
});

test('offline, /account shows the offline screen; back online, Try again loads the page', async ({ page }) => {
    await goOffline(page);

    await page.goto('/account');
    await expectOfflineScreen(page);
    expect(new URL(page.url()).pathname).toBe('/account');

    await page.context().setOffline(false);
    await page.getByRole('button', { name: 'Try again' }).click();
    await expect(page.getByRole('heading', { name: 'Account', level: 1 })).toBeVisible();
});

test('/api, /broadcasting, /up and app code stay on the network; the cache holds only the offline screen and two fonts', async ({ page, request }) => {
    await register(page);
    await activeWorker(page);

    const responses: Response[] = [];
    page.on('response', (r) => responses.push(r));
    const stats = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/me/stats');
    const shell = await page.reload();
    await expectHomeWithoutGame(page);
    await stats;
    expect(await ping(page), 'POST /api/realtime/ping').toBe(202);

    expect(shell?.fromServiceWorker(), 'the page itself goes through the worker').toBe(true);
    const path = (r: Response): string => new URL(r.url()).pathname;
    const network = responses.filter((r) => /^\/(api|broadcasting)\//.test(path(r)) || /^\/build\/assets\/.+\.(js|css)$/.test(path(r)));
    expect(network.some((r) => r.request().method() === 'GET' && path(r).startsWith('/api/')), 'a GET /api call').toBe(true);
    expect(network.some((r) => r.request().method() === 'POST' && path(r).startsWith('/api/')), 'a POST /api call').toBe(true);
    expect(
        network.filter((r) => r.fromServiceWorker()).map((r) => `${r.request().method()} ${path(r)}`),
        'API, broadcasting and app code answered by the worker',
    ).toEqual([]);

    const up = await page.goto('/up');
    expect(up?.status()).toBe(200);
    expect(up?.fromServiceWorker(), '/up').toBe(false);
    await page.goto('/build/offline.html');

    const version = workerVersion(await workerScript(request));
    const entries = await cacheEntries(page);
    expect(Object.keys(entries)).toEqual([`footy-app-${version}`]);
    const stored = entries[`footy-app-${version}`];
    expect(stored).toHaveLength(PRECACHED.length);
    PRECACHED.forEach((pattern, i) => expect(stored[i]).toMatch(pattern));
    expect(stored.filter((p) => /^\/(api|broadcasting|up)(\/|$)/.test(p))).toEqual([]);

    // Offline the API fails: no cached body stands in for it.
    await page.context().setOffline(true);
    await page.goto('/');
    await expectOfflineScreen(page);
    const outcome = await page.evaluate(() =>
        fetch('/api/me/stats', { headers: { Accept: 'application/json' } }).then(
            (r) => `resolved ${r.status}`,
            () => 'rejected',
        ),
    );
    expect(outcome).toBe('rejected');
});

test('on activation the worker deletes every other cache and keeps footy-app-<VERSION>', async ({ page, request }) => {
    const script = await workerScript(request);
    const version = workerVersion(script);
    expect(workerPrecache(script)).toHaveLength(PRECACHED.length);

    // A static page of the origin that registers nothing: seed an old app cache and an unrelated one.
    await page.goto('/build/offline.html');
    await page.evaluate(async () => {
        await (await caches.open('footy-app-0000000000000000')).put('/build/old.txt', new Response('old'));
        await (await caches.open('other-cache')).put('/build/other.txt', new Response('other'));
    });
    expect(Object.keys(await cacheEntries(page)).sort()).toEqual(['footy-app-0000000000000000', 'other-cache']);

    await page.goto('/login');
    await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();
    await activeWorker(page);
    expect(await page.evaluate(() => caches.keys())).toEqual([`footy-app-${version}`]);
});
