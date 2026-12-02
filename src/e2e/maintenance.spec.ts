import type { Page } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import { existsSync, rmSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { expect, expectHomeWithoutGame, kickOff, login, logout, register, test } from './support';
import { activeWorker } from './sw-support';

// Maintenance mode (issue #20): with Laravel's down file in place, every page is the 503 "coming soon" page (no app,
// no login form), /api/* answers JSON 503, /up stays 200, and the bypass URL gives one browser the full app. The
// e2e container has no PHP, so the spec writes the down file `artisan down --secret` would write (file driver) on
// the shared ./src mount and removes it afterwards. Runs in the chromium project only, its tests in order; the
// config's single worker keeps every other spec out of this window.

test.describe.configure({ mode: 'serial' });

const DOWN = fileURLToPath(new URL('../storage/framework/down', import.meta.url));
const SECRET = randomBytes(16).toString('hex');
const PAGE_PATHS = ['/', '/login', '/any/unknown/spa/path'];
const FONTS = ['/fonts/barlow-latin-400-normal.woff2', '/fonts/barlow-condensed-latin-800-italic.woff2'];

let wrote = false;

test.beforeAll(() => {
    // A down file that is already there is someone's real maintenance: never overwrite or remove it.
    expect(existsSync(DOWN), `${DOWN} already exists: the app is in maintenance, turn it off first`).toBe(false);
    const payload = { except: ['/up'], redirect: null, retry: null, refresh: null, secret: SECRET, status: 503, template: null };
    writeFileSync(DOWN, JSON.stringify(payload, null, 4));
    wrote = true;
});

test.afterAll(() => {
    if (wrote) rmSync(DOWN, { force: true });
    wrote = false;
});

/** The paths of every request the page makes from now on. */
function requestLog(page: Page): string[] {
    const paths: string[] = [];
    page.on('request', (r) => paths.push(new URL(r.url()).pathname));
    return paths;
}

/** The two body styles the 503 page shares with the app. */
async function bodyStyle(page: Page): Promise<{ fontFamily: string; backgroundColor: string }> {
    return page.evaluate(() => {
        const style = getComputedStyle(document.body);
        return { fontFamily: style.fontFamily, backgroundColor: style.backgroundColor };
    });
}

test('every page path is the 503 coming soon page, without the app or a login form', async ({ page }) => {
    const requests = requestLog(page);

    for (const path of PAGE_PATHS) {
        const response = await page.goto(path);
        expect(response?.status(), path).toBe(503);
        expect(response?.headers()['content-type'], path).toContain('text/html');
        await expect(page.locator('body'), path).toContainText('in development');
        await expect(page.locator('body'), path).toContainText('coming soon');
        await expect(page.locator('input[type=password]'), path).toHaveCount(0);
        expect(await page.content(), path).not.toContain(SECRET);
    }

    expect(requests.filter((p) => p.startsWith('/build/') || p.startsWith('/api/'))).toEqual([]);
});

test("the 503 page loads the app's fonts and has the app's body font and colour", async ({ page, browser }) => {
    const fonts = new Map<string, number>();
    page.on('response', (r) => {
        const path = new URL(r.url()).pathname;
        if (path.startsWith('/fonts/')) fonts.set(path, r.status());
    });

    expect((await page.goto('/'))?.status()).toBe(503);
    const loaded = await page.evaluate(async () => {
        await document.fonts.ready;
        const faces: string[] = [];
        document.fonts.forEach((f) => {
            if (f.status === 'loaded') faces.push(`${f.family.replace(/["']/g, '')} ${f.weight} ${f.style}`);
        });
        return faces;
    });
    expect(loaded).toEqual(expect.arrayContaining(['Barlow 400 normal', 'Barlow Condensed 800 italic']));
    for (const font of FONTS) await expect.poll(() => fonts.get(font), font).toBe(200);
    const maintenance = await bodyStyle(page);

    // The app's own body (tokens.css and base.css through the Vite build), seen through the bypass.
    const app = await browser.newContext();
    try {
        const appPage = await app.newPage();
        const bypass = await appPage.goto(`/${SECRET}`);
        expect(bypass?.status()).toBe(200);
        await expect(appPage.getByLabel('Email')).toBeVisible();
        expect(await bodyStyle(appPage)).toEqual(maintenance);
    } finally {
        await app.close();
    }
});

test('the bypass URL gives this browser the full app; a browser without the cookie still gets 503', async ({ page, browser }) => {
    // The bypass: a redirect to / with the laravel_maintenance cookie, then the app.
    const bypass = await page.goto(`/${SECRET}`);
    expect(bypass?.status()).toBe(200);
    expect(new URL(bypass!.url()).pathname).toBe('/');
    expect((await page.context().cookies()).map((c) => c.name)).toContain('laravel_maintenance');

    await page.goto('/login');
    await expect(page.getByLabel('Email')).toBeVisible();
    await expect(page.getByLabel('Password', { exact: true })).toBeVisible();

    const player = await register(page);
    await logout(page);
    await login(page, player);
    await expectHomeWithoutGame(page);
    await kickOff(page);

    // Full Time on an unfinished game: the confirm, then "Finish game" (as in match.spec.ts).
    await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
    await expect(page.getByRole('dialog')).toContainText('Finish the game now?');
    await page.getByRole('button', { name: 'Finish game' }).click();
    await expect(page.getByTestId('final-score')).toBeVisible();

    const leaderboard = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/leaderboard');
    await page.goto('/leaderboard');
    expect((await leaderboard).status()).toBe(200);
    await expect(page.getByRole('heading', { name: 'Leaderboard' })).toBeVisible();
    await expect(page.getByTestId('loading')).toHaveCount(0);

    // Another browser, which never opened the bypass URL.
    const other = await browser.newContext();
    try {
        const otherPage = await other.newPage();
        for (const path of ['/', '/login', '/play', '/leaderboard']) {
            const response = await otherPage.goto(path);
            expect(response?.status(), path).toBe(503);
            await expect(otherPage.locator('body'), path).toContainText('coming soon');
            await expect(otherPage.locator('input[type=password]'), path).toHaveCount(0);
        }

        const api = await other.request.get('/api/leaderboard');
        expect(api.status()).toBe(503);
        expect(api.headers()['content-type']).toContain('application/json');
        expect(await api.text()).not.toContain(SECRET);

        expect((await other.request.get('/up')).status()).toBe(200);
        expect((await other.cookies()).map((c) => c.name)).not.toContain('laravel_maintenance');
    } finally {
        await other.close();
    }
});

test('with the service worker active, a navigation shows the 503 page, not the offline screen or a cached page', async ({ browser }) => {
    // The config blocks service workers; this browser lets the worker (public/build/sw.js, issue #63) run. The bypass
    // gives it the app, which registers the worker; without the cookie every navigation must reach the server's 503.
    const context = await browser.newContext({ serviceWorkers: 'allow' });
    try {
        const page = await context.newPage();
        expect((await page.goto(`/${SECRET}`))?.status()).toBe(200);
        await expect(page.getByLabel('Email')).toBeVisible();
        await activeWorker(page);
        await context.clearCookies();

        for (const path of ['/', '/account']) {
            const response = await page.goto(path);
            expect(response?.status(), path).toBe(503);
            expect(response?.fromServiceWorker(), `${path} went through the worker`).toBe(true);
            await expect(page.locator('body'), path).toContainText('coming soon');
            await expect(page.getByText('You are offline'), path).toHaveCount(0);
        }
    } finally {
        await context.close();
    }
});
