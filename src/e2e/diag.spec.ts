import type { Page, Request } from '@playwright/test';
import { expect, IPHONE_UA, test } from './support';

// TEMPORARY (issue #77, deleted with the reporter in step 3): the white-screen reporter, resources/views/partials/diag.blade.php.
// It is the first script in the head and sends what it sees to GET /__diag (nginx answers 204 and logs the query
// string): a snapshot at 3 s and one at 8 s, and one at 17 s when the page had not mounted at 8 s (it carries the
// probes), each part twice (an image request and a fetch), real stack.

interface Probe {
    url: string;
    mode: string;
    error?: string;
    status?: number;
    hop?: string | null;
    xfer?: number | null;
}

interface Asset {
    url: string;
    tag: string;
    pending: boolean;
    loadedAt: number | null;
    failedAt: number | null;
    responseEnd: number | null;
}

interface Payload {
    v: number;
    id: string;
    snap: number;
    path: string;
    readyState: string;
    mounted: boolean;
    rtFull: boolean;
    appChildren: number | null;
    marks: { dcl: number | null; load: number | null };
    assets: Asset[];
    resources: { url: string; initiatorType: string | null; startTime: number | null }[];
    errors: string[];
    sheetsForeign: number;
    cookies: string[] | null;
    storage: string[] | null;
    previous: Payload | null;
    sent?: boolean;
    probes: { expected: number; done: Probe[]; pending: { url: string; mode: string }[] } | null;
}

const KEYS = [
    'v', 'id', 'snap', 'at', 't',
    'path', 'ua', 'standalone', 'displayMode', 'visibility', 'online',
    'readyState', 'marks', 'mounted', 'appChildren',
    'nav', 'rtFull', 'assets', 'resources', 'sheets', 'sheetsForeign', 'beacon', 'errors', 'sw', 'caches', 'cookies', 'storage', 'previous', 'probes',
].sort();

/** The /__diag requests a page makes. */
function watchDiag(page: Page): URL[] {
    const urls: URL[] = [];
    page.on('request', (r) => {
        const url = new URL(r.url());
        if (url.pathname === '/__diag') urls.push(url);
    });
    return urls;
}

/** The /__diag requests a page makes, as Playwright requests, to read their headers. */
function watchDiagRequests(page: Page): Request[] {
    const requests: Request[] = [];
    page.on('request', (r) => {
        if (new URL(r.url()).pathname === '/__diag') requests.push(r);
    });
    return requests;
}

/** Whether any /__diag request carries snapshot `snap`. */
function sent(urls: URL[], snap: number): boolean {
    return urls.some((u) => u.searchParams.get('s') === String(snap));
}

/** The complete reports among the requests, keyed `<snapshot>/<transport>`, decoded. A report with a part missing is left out. */
function reports(urls: URL[], id?: string): Map<string, Payload> {
    const groups = new Map<string, Map<number, string>>();
    const counts = new Map<string, number>();
    for (const url of urls) {
        const q = url.searchParams;
        if (id !== undefined && q.get('r') !== id) continue;
        const key = `${q.get('r')}/${q.get('s')}/${q.get('v')}`;
        const parts = groups.get(key) ?? new Map<number, string>();
        parts.set(Number(q.get('i')), q.get('d') ?? '');
        groups.set(key, parts);
        counts.set(key, Number(q.get('n')));
    }
    const out = new Map<string, Payload>();
    for (const [key, parts] of groups) {
        const n = counts.get(key) ?? 0;
        if (n < 1 || parts.size !== n) continue;
        const data = Array.from({ length: n }, (_, i) => parts.get(i + 1) ?? '').join('');
        out.set(key.split('/').slice(1).join('/'), JSON.parse(Buffer.from(data, 'base64url').toString('utf8')) as Payload);
    }
    return out;
}

/** Waits until snapshot `snap` has arrived complete over both transports and returns the two (they are the same text). */
async function snapshot(urls: URL[], snap: number, id?: string): Promise<Payload> {
    await expect
        .poll(() => [...reports(urls, id).keys()].filter((k) => k.startsWith(`${snap}/`)).sort(), { timeout: 30_000, message: `snapshot ${snap} over both transports` })
        .toEqual([`${snap}/fetch`, `${snap}/img`]);
    const all = reports(urls, id);
    const viaImage = all.get(`${snap}/img`) as Payload;
    expect(all.get(`${snap}/fetch`), 'both transports carry the same snapshot').toEqual(viaImage);
    return viaImage;
}

const app = (p: Payload): Asset => p.assets.find((a) => /\/build\/assets\/app-[\w-]+\.js$/.test(a.url)) as Asset;

test.describe('normal load', () => {
    test.setTimeout(60_000);

    test('both snapshots arrive over both transports with one id, the app mounted and every asset loaded, no third snapshot', async ({ page }) => {
        const urls = watchDiag(page);
        await page.goto('/login');
        await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();

        const first = await snapshot(urls, 1);
        const second = await snapshot(urls, 2);
        expect(second.id).toBe(first.id);
        expect(first.id).toMatch(/^[0-9a-z]{10}$/);
        expect([first.snap, second.snap]).toEqual([1, 2]);

        for (const p of [first, second]) {
            expect(Object.keys(p).sort(), `snapshot ${p.snap} keys`).toEqual(KEYS);
            expect(p.v).toBe(1);
            expect(p.path).toBe('/login');
            expect(p.marks.dcl).not.toBeNull();
            expect(p.errors).toEqual([]);
            expect(p.rtFull, `snapshot ${p.snap} resource timing buffer full`).toBe(false);
            expect(p.assets.length).toBeGreaterThan(2);
            expect(p.assets.some((a) => a.tag === 'script' && /\/app-/.test(a.url))).toBe(true);
            expect(p.assets.some((a) => a.tag === 'link' && a.url.endsWith('.css'))).toBe(true);
            expect(p.resources.length).toBeLessThanOrEqual(60);
        }
        // Snapshot 1 is taken at 3 s: under load the page may still be interactive, so only snapshot 2 (8 s) checks the load.
        expect(first, 'snapshot 1 carries the previous key').toHaveProperty('previous');
        expect(second.mounted).toBe(true);
        expect(second.appChildren).toBeGreaterThan(0);
        expect(second.readyState).toBe('complete');
        expect(second.marks.load).not.toBeNull();
        for (const a of second.assets) {
            expect(a.pending, `${a.url} pending`).toBe(false);
            expect(a.failedAt, `${a.url} failed`).toBeNull();
            expect(a.responseEnd, `${a.url} resource timing`).toBeGreaterThan(0);
        }
        // A page on a non-iOS browser runs no probes at 3 s; one mounted at 8 s runs none at all, so there is no snapshot 3.
        expect(first.probes).toBeNull();
        expect(second.probes).toBeNull();
        expect(first.previous).toBeNull();
        // The /__diag requests are not listed among the page's resources.
        expect(JSON.stringify(second.resources)).not.toContain('__diag');
        // Each part is at most 6000 characters of the encoded text.
        for (const url of urls) expect((url.searchParams.get('d') ?? '').length).toBeLessThanOrEqual(6000);
        // Snapshot 3 is due at 17 s, 9 s after snapshot 2: it never comes.
        await page.waitForTimeout(10_000);
        expect(sent(urls, 3), 'a snapshot 3').toBe(false);
    });
});

test.describe('a load that does not finish', () => {
    test.setTimeout(60_000);

    test('the entry module is aborted: every snapshot says not mounted, the app asset failed, snapshot 3 carries the probes', async ({ page }) => {
        await page.route(/\/build\/assets\/app-[\w-]+\.js$/, (route) => route.abort());
        const urls = watchDiag(page);
        await page.goto('/');

        const first = await snapshot(urls, 1);
        const second = await snapshot(urls, 2);
        const third = await snapshot(urls, 3);
        expect(third.id).toBe(first.id);
        expect(third.previous, 'snapshot 3 carries no previous').toBeNull();
        for (const p of [first, second, third]) {
            expect(p.mounted, `snapshot ${p.snap} mounted`).toBe(false);
            expect(app(p).failedAt, `snapshot ${p.snap} app asset failedAt`).not.toBeNull();
            expect(app(p).pending).toBe(false);
        }
        // No full re-download while the page may still be loading: the probes start at 8 s and come in snapshot 3.
        expect(first.probes, 'probes in snapshot 1').toBeNull();
        expect(second.probes, 'probes in snapshot 2').toBeNull();
        expect(third.probes, 'probes in snapshot 3').not.toBeNull();
        expect(third.probes?.expected).toBeGreaterThan(0);
        expect(third.probes?.done.length).toBe(third.probes?.expected);
        const probesOfApp = third.probes?.done.filter((p) => /\/app-[\w-]+\.js$/.test(p.url)) ?? [];
        expect(probesOfApp.map((p) => p.mode).sort()).toEqual(['force-cache', 'no-store', 'no-store-q']);
        // The route matches the module's URL without a query string: the two plain probes fail, the one with ?r=<id> does not.
        for (const p of probesOfApp) {
            if (p.mode === 'no-store-q') expect(p.status, 'probe no-store-q').toBe(200);
            else expect(p.error, `probe ${p.mode} of the aborted module`).toBeTruthy();
        }
        // The probes that were not aborted read the real answers.
        expect(third.probes?.done.some((p) => p.status === 200)).toBe(true);
    });

    test('the entry module hangs: snapshot 1 arrives with the page still loading and the app asset pending, the probes come at 17 s', async ({ page }) => {
        await page.route(/\/build\/assets\/app-[\w-]+\.js$/, () => {
            // Never answered.
        });
        const urls = watchDiag(page);
        await page.goto('/', { waitUntil: 'commit' });

        const first = await snapshot(urls, 1);
        expect(first.readyState).not.toBe('complete');
        expect(first.mounted).toBe(false);
        expect(app(first).pending).toBe(true);
        expect(app(first).loadedAt).toBeNull();
        expect(app(first).failedAt).toBeNull();
        expect(first.marks.load).toBeNull();
        expect(first.probes).toBeNull();

        const second = await snapshot(urls, 2);
        expect(second.probes).toBeNull();
        const third = await snapshot(urls, 3);
        // The force-cache probe of the hung module is aborted after 4 s; then the no-store probe (same URL, aborted after 4 s)
        // and the no-store-q probe (?r=<id>, which the route does not match) start together: all three are done at 17 s.
        const probesOfApp = third.probes?.done.filter((p) => /\/app-[\w-]+\.js$/.test(p.url)) ?? [];
        expect(probesOfApp.map((p) => p.mode).sort()).toEqual(['force-cache', 'no-store', 'no-store-q']);
        for (const p of probesOfApp) {
            if (p.mode === 'no-store-q') expect(p.status, 'probe no-store-q').toBe(200);
            else expect(p.error, `probe ${p.mode} of the hung module`).toBe('AbortError');
        }
        expect(third.probes?.pending, 'no probe left unsettled').toEqual([]);
        expect(third.probes?.done.length).toBe(third.probes?.expected);
        expect(app(third).pending, 'the module is still pending').toBe(true);
    });

    test('the stylesheet hangs: the reporter still reports, the CSS pending', async ({ page }) => {
        await page.route(/\/build\/assets\/[\w-]+\.css$/, () => {
            // Never answered.
        });
        const urls = watchDiag(page);
        await page.goto('/', { waitUntil: 'commit' });

        const first = await snapshot(urls, 1);
        const css = first.assets.filter((a) => a.url.endsWith('.css'));
        expect(css.length).toBeGreaterThan(0);
        for (const a of css) expect(a.pending, `${a.url} pending`).toBe(true);
        expect(first.mounted).toBe(false);
        expect(first.readyState).not.toBe('complete');
        expect(first.probes).toBeNull();

        const second = await snapshot(urls, 2);
        expect(second.probes).toBeNull();
        const third = await snapshot(urls, 3);
        const probesOfCss = third.probes?.done.filter((p) => p.url.endsWith('.css')) ?? [];
        expect(probesOfCss.map((p) => p.mode).sort()).toEqual(['force-cache', 'no-store', 'no-store-q']);
        expect(probesOfCss.find((p) => p.mode === 'no-store-q')?.status).toBe(200);
        expect(third.probes?.pending).toEqual([]);
        for (const a of third.assets.filter((x) => x.url.endsWith('.css'))) expect(a.pending, `${a.url} pending in snapshot 3`).toBe(true);
    });
});

test.describe('on an iPhone', () => {
    test.setTimeout(60_000);
    test.use({ userAgent: IPHONE_UA });

    test('a mounted page runs the force-cache probe of each asset at 3 s, and snapshot 2 carries them', async ({ page }) => {
        const urls = watchDiag(page);
        // The probes are the only fetches of the built assets: none of them may carry a Referer (the page's query string).
        const probeRequests: Request[] = [];
        page.on('request', (r) => {
            if (r.resourceType() === 'fetch' && new URL(r.url()).pathname.startsWith('/build/assets/')) probeRequests.push(r);
        });
        await page.goto('/login');
        await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();

        const first = await snapshot(urls, 1);
        const second = await snapshot(urls, 2);
        expect(second.mounted).toBe(true);
        // What the probes do follows from snapshot 1's state: mounted on an iPhone is force-cache only, in snapshot 2.
        expect(first.probes).toBeNull();
        if (first.mounted) {
            expect(second.probes?.expected).toBeGreaterThan(0);
            expect(second.probes?.done.length).toBe(second.probes?.expected);
            for (const p of second.probes?.done ?? []) {
                expect(p.status, `${p.mode} ${p.url}`).toBe(200);
                expect(p.error).toBeUndefined();
            }
            expect(new Set(second.probes?.done.map((p) => p.mode))).toEqual(new Set(['force-cache']));
            // `expected` is fixed at 3 s: the plan's own URLs, never snapshot 2's asset set (a modulepreload can come later).
            const probed = new Set(second.probes?.done.map((p) => p.url));
            const links = new Set(first.assets.filter((a) => !a.url.includes('cloudflareinsights')).map((a) => a.url));
            expect(probed.size).toBe(second.probes?.expected);
            for (const url of probed) expect(links.has(url), `${url} was a link of snapshot 1`).toBe(true);
            expect(probeRequests.length, 'probe requests').toBeGreaterThanOrEqual(probed.size);
            for (const r of probeRequests) expect((await r.allHeaders())['referer'] ?? '', `referer of ${r.url()}`).toBe('');
        } else {
            // Not mounted at 3 s and mounted at 8 s: no probe ran at all.
            expect(second.probes).toBeNull();
        }
        await page.waitForTimeout(10_000);
        expect(sent(urls, 3), 'a snapshot 3 of a page mounted at 8 s').toBe(false);
    });

    test('a request the page makes after the probes started stays in the resources', async ({ page }) => {
        const urls = watchDiag(page);
        await page.goto('/login');
        await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();
        // The probes of a mounted iPhone page start at 3 s: this request starts after them.
        await page.waitForFunction(() => performance.now() > 4000);
        await page.evaluate(() => fetch('/up').then((r) => r.status));

        const second = await snapshot(urls, 2);
        expect(second.probes, 'the probes ran').not.toBeNull();
        const origin = new URL(page.url()).origin;
        const late = second.resources.find((r) => r.url === `${origin}/up`);
        expect(late, 'the late request is listed').toBeDefined();
        expect(late?.initiatorType).toBe('fetch');
        expect(late?.startTime).toBeGreaterThan(3000);
    });

    test('a probe that throws on the spot does not lose the snapshots, and no probes are reported', async ({ page }) => {
        // fetch() throws before returning a promise when the probe asks for force-cache; the page and the reporter's own sends do not.
        await page.addInitScript(() => {
            const original = window.fetch;
            window.fetch = function (this: unknown, ...args: Parameters<typeof fetch>) {
                if (args[1] && args[1].cache === 'force-cache') throw new TypeError('probe refused');
                return original.apply(this, args);
            } as typeof fetch;
        });
        const urls = watchDiag(page);
        await page.goto('/login');
        await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();

        const first = await snapshot(urls, 1);
        const second = await snapshot(urls, 2);
        expect(first.probes).toBeNull();
        expect(second.probes, 'no probe started, none reported').toBeNull();
        expect(second.assets.length).toBeGreaterThan(2);
    });

    test('a probe of a hung entry module never overwrites the page\'s own record of it: snapshot 3 still has it pending', async ({ page }) => {
        // The page's own requests (the first seconds) never answer; the probes' requests (from 8 s) go through.
        const t0 = Date.now();
        await page.route(/\/build\/assets\/app-[\w-]+\.js$/, (route) => {
            if (Date.now() - t0 > 6000) return route.continue();
        });
        const urls = watchDiag(page);
        await page.goto('/', { waitUntil: 'commit' });

        const second = await snapshot(urls, 2);
        expect(second.mounted).toBe(false);
        expect(second.probes).toBeNull();
        const third = await snapshot(urls, 3);
        expect(app(third).pending, 'the module is still pending').toBe(true);
        expect(app(third).responseEnd).toBeNull();
        expect(app(third).loadedAt).toBeNull();
        const probesOfApp = third.probes?.done.filter((p) => /\/app-[\w-]+\.js$/.test(p.url)) ?? [];
        expect(probesOfApp.map((p) => p.mode).sort()).toEqual(['force-cache', 'no-store', 'no-store-q']);
        for (const p of probesOfApp) expect(p.status, `probe ${p.mode}`).toBe(200);
    });

    test('a page mounted at 3 s and not at 8 s gets the three-way probes in snapshot 3, and snapshot 2 keeps the force-cache ones', async ({ page }) => {
        // The app takes its mount mark away at 5 s: mounted in snapshot 1, not in snapshot 2.
        await page.addInitScript(() => {
            setTimeout(() => document.querySelector('#app')?.removeAttribute('data-v-app'), 5000);
        });
        const urls = watchDiag(page);
        await page.goto('/login');
        await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();

        const first = await snapshot(urls, 1);
        const second = await snapshot(urls, 2);
        const third = await snapshot(urls, 3);
        expect(first.mounted).toBe(true);
        expect(second.mounted).toBe(false);
        expect(second.probes?.done.length).toBeGreaterThan(0);
        expect(new Set(second.probes?.done.map((p) => p.mode))).toEqual(new Set(['force-cache']));
        expect(new Set(third.probes?.done.map((p) => p.mode))).toEqual(new Set(['force-cache', 'no-store', 'no-store-q']));
        expect(third.probes?.expected).toBe((second.probes?.expected ?? 0) * 3);
        // A stylesheet the page loaded: the force-cache probe is answered from the HTTP cache (no bytes transferred), the no-store
        // one comes over the network. Each probe's hop and size are those of its own request, not of the page's request for the
        // same file or of a sibling probe's.
        const css = third.probes?.done.filter((p) => p.url.endsWith('.css')) ?? [];
        const cached = css.find((p) => p.mode === 'force-cache');
        const network = css.find((p) => p.mode === 'no-store');
        expect(cached?.xfer, 'force-cache probe transfer size').toBe(0);
        // Chromium reports an empty nextHopProtocol for an answer from its HTTP cache (the reporter writes null).
        expect(cached?.hop, 'force-cache probe hop').toBeNull();
        expect(network?.xfer, 'no-store probe transfer size').toBeGreaterThan(0);
        expect(network?.hop, 'no-store probe hop').toBe('http/1.1');
    });
});

test('no /__diag request carries a Referer, so the page\'s query string stays out of the nginx log', async ({ page }) => {
    test.setTimeout(60_000);
    const requests = watchDiagRequests(page);
    const urls = watchDiag(page);
    await page.goto('/login?referer_probe=QUERY_SECRET');
    await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();
    expect(page.url(), 'the page still has its query string').toContain('referer_probe=QUERY_SECRET');
    await snapshot(urls, 1);

    expect(requests.length).toBeGreaterThan(1);
    expect(new Set(requests.map((r) => r.resourceType()))).toEqual(new Set(['image', 'fetch']));
    for (const r of requests) {
        const headers = await r.allHeaders();
        expect(headers['referer'], `${r.resourceType()} request`).toBeUndefined();
    }
});

test('a report holds the names of cookies and storage keys, never a value, the csrf token or a query string', async ({ page, baseURL }) => {
    test.setTimeout(60_000);
    await page.context().addCookies([{ name: 'diag_cookie_name', value: 'COOKIE_SECRET_VALUE', url: baseURL as string }]);
    await page.addInitScript(() => localStorage.setItem('diag-storage-key', 'STORAGE_SECRET_VALUE'));
    const urls = watchDiag(page);
    await page.goto('/login?token=QUERY_SECRET#HASH_SECRET');
    await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();
    const csrf = await page.locator('meta[name=csrf-token]').getAttribute('content');
    expect(csrf).toBeTruthy();

    const first = await snapshot(urls, 1);
    const second = await snapshot(urls, 2);
    expect(first.cookies).toContain('diag_cookie_name');
    expect(first.storage).toContain('diag-storage-key');
    expect(first.path).toBe('/login');

    const text = JSON.stringify([first, second]);
    for (const secret of ['COOKIE_SECRET_VALUE', 'STORAGE_SECRET_VALUE', 'QUERY_SECRET', 'HASH_SECRET', csrf as string]) {
        expect(text, `the reports contain ${secret}`).not.toContain(secret);
    }
    // Every URL is cut to origin plus path.
    expect(text).not.toMatch(/https?:\/\/[^"\s]*\?/);
    // The raw request lines carry only the report's own parameters.
    for (const url of urls) expect([...url.searchParams.keys()].sort()).toEqual(['d', 'i', 'n', 'r', 's', 'v']);
});

test('resources keep the site\'s own requests and its analytics beacon, no other origin', async ({ page }) => {
    test.setTimeout(60_000);
    await page.route('https://example.test/x.png', (route) =>
        route.fulfill({ contentType: 'image/png', body: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64') }),
    );
    const urls = watchDiag(page);
    await page.goto('/login');
    await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();
    // Both requests are made before snapshot 1 at 3 s.
    await page.evaluate(async () => {
        await new Promise<void>((resolve) => {
            const img = new Image();
            img.onload = () => resolve();
            img.onerror = () => resolve();
            img.src = 'https://example.test/x.png';
        });
        await fetch('/up');
    });
    const seen = await page.evaluate(() => performance.getEntriesByType('resource').map((e) => e.name));
    expect(seen, 'the page itself saw the cross-origin request').toContain('https://example.test/x.png');

    const first = await snapshot(urls, 1);
    const second = await snapshot(urls, 2);
    const origin = new URL(page.url()).origin;
    for (const p of [first, second]) {
        for (const r of p.resources) {
            const u = new URL(r.url);
            expect([origin, 'https://static.cloudflareinsights.com'], `snapshot ${p.snap} resource ${r.url}`).toContain(u.origin);
        }
    }
    expect(JSON.stringify([first, second])).not.toContain('example.test');
    expect(second.resources.map((r) => r.url), 'a same-origin request is listed').toContain(`${origin}/up`);
});

test('an error message loses its query strings and fragments: absolute URLs of any scheme and relative paths', async ({ page }) => {
    test.setTimeout(60_000);
    const urls = watchDiag(page);
    await page.goto('/login');
    await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();
    // Synthetic events: the reporter listens to them, and the page raises no real error.
    await page.evaluate(() => {
        window.dispatchEvent(new ErrorEvent('error', { message: 'Uncaught Error: socket wss://host/app/key?protocol=7&client=js closed', filename: 'https://x.test/a.js?v=SECRET', lineno: 3 }));
        window.dispatchEvent(new PromiseRejectionEvent('unhandledrejection', { promise: Promise.resolve(), reason: 'redirect to /login?token=abc#frag failed' }));
        window.dispatchEvent(new PromiseRejectionEvent('unhandledrejection', { promise: Promise.resolve(), reason: new Error('load ftp://h/p?x=1 then (/a/b?c=d)') }));
    });

    const second = await snapshot(urls, 2);
    const text = second.errors.join('\n');
    expect(second.errors.length).toBe(3);
    expect(text).toContain('wss://host/app/key');
    expect(text).toContain('/login failed');
    expect(text).toContain('ftp://h/p');
    expect(text).toContain('/a/b');
    for (const secret of ['?protocol', 'client=js', '?token', 'token=abc', 'frag', '?x=1', '?c=d', 'SECRET', '?v=']) {
        expect(text, `errors contain ${secret}`).not.toContain(secret);
    }
});

test('an error without a file reads as no source, never as the page', async ({ page, baseURL }) => {
    test.setTimeout(60_000);
    const urls = watchDiag(page);
    await page.goto('/login');
    await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();
    // What a cross-origin script error looks like to the page: no file, no line.
    await page.evaluate(() => window.dispatchEvent(new ErrorEvent('error', { message: 'Script error.' })));

    const second = await snapshot(urls, 2);
    expect(second.errors).toEqual(['Script error. :0']);
    expect(second.errors[0]).not.toContain('/login');
    expect(second.errors[0]).not.toContain(new URL(baseURL as string).origin);
});

test('an error message cut inside an emoji does not leave half of it', async ({ page }) => {
    test.setTimeout(60_000);
    const urls = watchDiag(page);
    await page.goto('/login');
    await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();
    // "rejection: " is 11 characters: 188 more put the emoji's two code units at 199 and 200, so the cut at 200 falls inside it.
    await page.evaluate(() => {
        const reason = `${'x'.repeat(188)}\u{1F600}${'y'.repeat(50)}`;
        window.dispatchEvent(new PromiseRejectionEvent('unhandledrejection', { promise: Promise.resolve(), reason }));
    });

    const second = await snapshot(urls, 2);
    expect(second.errors.length).toBe(1);
    const message = second.errors[0];
    expect(message.length).toBeLessThanOrEqual(200);
    expect(message.startsWith('rejection: xxx')).toBe(true);
    expect(message, 'no lone high surrogate at the end').not.toMatch(/[\ud800-\udbff]$/);
});

test('a large previous report is trimmed from the inside, not dropped: snapshot 1 still carries previous', async ({ page }) => {
    test.setTimeout(60_000);
    const long = (n: number) => `/${'p'.repeat(300)}-${n}`;
    const previous = {
        v: 1,
        id: 'previousid1',
        snap: 2,
        at: '2026-12-02T10:00:00.000Z',
        t: 8000,
        path: '/login',
        assets: [{ url: 'https://x.test/build/assets/app-abc.js', tag: 'script', pending: true }],
        errors: ['earlier error'],
        resources: Array.from({ length: 60 }, (_, n) => ({ url: `https://x.test${long(n)}`, initiatorType: 'script', startTime: n, responseEnd: n + 1 })),
        caches: [{ name: 'footy-app-x', urls: Array.from({ length: 50 }, (_, n) => long(n)) }],
        sheets: Array.from({ length: 20 }, (_, n) => ({ href: `https://x.test${long(n)}`, rules: n })),
        probes: { expected: 3, done: Array.from({ length: 30 }, (_, n) => ({ url: `https://x.test${long(n)}`, mode: 'force-cache', status: 200 })) },
        previous: { v: 1, id: 'olderid0001', snap: 2, path: '/login', errors: [], previous: null },
    };
    expect(JSON.stringify(previous).length, 'the stored report alone is over the limit').toBeGreaterThan(48000);
    await page.addInitScript((stored) => localStorage.setItem('footy-diag-last', stored), JSON.stringify(previous));
    const urls = watchDiag(page);
    await page.goto('/login');

    const first = await snapshot(urls, 1);
    expect(first.previous, 'previous').not.toBeNull();
    expect(first.previous?.id).toBe('previousid1');
    expect(first.previous?.snap).toBe(2);
    expect(first.previous?.assets).toHaveLength(1);
    expect(first.previous?.errors).toEqual(['earlier error']);
    // The bulky parts went first, the current snapshot's before the previous one's.
    expect(first.resources as unknown).toBeNull();
    expect(first.previous?.resources as unknown).toBeNull();
    // The older report nested in it goes before the previous report's own parts.
    expect(first.previous?.previous as unknown).toBeNull();
});

test('a report that still needs more than 10 parts after the shrink is sent as a minimal one: snapshot 1 in at most 10 parts, truncated', async ({ page }) => {
    test.setTimeout(60_000);
    const long = (n: number) => `/${'p'.repeat(300)}-${n}`;
    const previous = {
        v: 1,
        id: 'previousid2',
        snap: 2,
        path: '/login',
        assets: [],
        errors: ['earlier error'],
        resources: Array.from({ length: 60 }, (_, n) => ({ url: `https://x.test${long(n)}`, initiatorType: 'script' })),
        caches: [{ name: 'footy-app-x', urls: Array.from({ length: 50 }, (_, n) => long(n)) }],
        previous: null,
    };
    // 20 errors of non-Latin text (3 bytes a character in UTF-8) at the clip of 200, and 45 localStorage keys of 1500 such
    // characters: the shrink drops the large previous report and the bulky parts and the rest is still over 10 parts.
    await page.addInitScript((stored) => {
        localStorage.setItem('footy-diag-last', stored);
        for (let n = 0; n < 45; n++) localStorage.setItem(`${n}${'\u4e2d'.repeat(1500)}`, '');
        for (let n = 0; n < 20; n++) {
            setTimeout(() => window.dispatchEvent(new ErrorEvent('error', { message: `${n}${'\u9519'.repeat(300)}`, filename: 'https://x.test/a.js', lineno: n })), 100);
        }
    }, JSON.stringify(previous));
    const urls = watchDiag(page);
    await page.goto('/login');

    const first = await snapshot(urls, 1);
    const counts = new Set(urls.filter((u) => u.searchParams.get('s') === '1').map((u) => Number(u.searchParams.get('n'))));
    expect([...counts].every((n) => n <= 10), `parts of snapshot 1: ${[...counts]}`).toBe(true);
    const minimal = first as unknown as Record<string, unknown>;
    expect(minimal.truncated).toBe(true);
    expect(minimal.id).toMatch(/^[0-9a-z]{10}$/);
    expect(minimal.snap).toBe(1);
    expect(minimal).toHaveProperty('mounted');
    expect(minimal).toHaveProperty('marks');
    expect(minimal.rtFull).toBe(false);
    expect(typeof minimal.ua).toBe('string');
    expect(minimal.assetCount).toBeGreaterThan(0);
    expect(first.errors).toHaveLength(5);
    expect(first.errors[0].length).toBeLessThanOrEqual(200);
    expect(minimal.previous).toBeUndefined();
});

test('offline, the reporter fails quietly: no page error, no console error, no unhandled rejection', async ({ page }) => {
    test.setTimeout(60_000);
    const failed: string[] = [];
    page.on('requestfailed', (r) => {
        if (new URL(r.url()).pathname === '/__diag') failed.push(r.url());
    });
    await page.goto('/login');
    await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();
    await page.context().setOffline(true);

    // Snapshot 1 fires at 3 s with the network gone: its requests fail, the page and the problems fixture see nothing.
    await expect.poll(() => failed.length, { timeout: 15_000 }).toBeGreaterThan(0);
    await page.waitForTimeout(500);
    await page.context().setOffline(false);
});

test('a load whose snapshots were all acked with 204 is not sent again: the next load\'s snapshot 1 has no previous', async ({ context }) => {
    test.setTimeout(60_000);
    const read = (p: Page) => p.evaluate(() => JSON.parse(localStorage.getItem('footy-diag-last') ?? 'null') as Payload | null);
    const first = await context.newPage();
    const firstUrls = watchDiag(first);
    await first.goto('/login');
    const left = await snapshot(firstUrls, 1);
    // The stored copy of the snapshot is marked delivered once all its requests got their 204.
    await expect.poll(async () => (await read(first))?.sent, { timeout: 15_000 }).toBe(true);
    const stored = (await read(first)) as Payload;
    expect(stored.id).toBe(left.id);
    expect(stored.snap).toBe(1);
    // Closed before snapshot 2 at 8 s.
    await first.close();

    const second = await context.newPage();
    const secondUrls = watchDiag(second);
    await second.goto('/login');
    const next = await snapshot(secondUrls, 1);
    expect(next.id).not.toBe(left.id);
    expect(next.previous, 'previous').toBeNull();
    await second.close();
});

test('a load whose send failed is sent as previous on the next load', async ({ context }) => {
    test.setTimeout(60_000);
    const read = (p: Page) => p.evaluate(() => JSON.parse(localStorage.getItem('footy-diag-last') ?? 'null') as Payload | null);
    const first = await context.newPage();
    await first.route('**/__diag**', (route) => route.fulfill({ status: 500, body: 'no' }));
    await first.goto('/login');
    await expect.poll(async () => (await read(first))?.snap, { timeout: 15_000 }).toBe(1);
    // Every answer was a 500: the stored copy is not marked delivered.
    await first.waitForTimeout(1000);
    const left = (await read(first)) as Payload;
    expect(left.sent).toBeUndefined();
    await first.unroute('**/__diag**');
    await first.close();

    const second = await context.newPage();
    const secondUrls = watchDiag(second);
    await second.goto('/login');
    const next = await snapshot(secondUrls, 1);
    expect(next.previous?.id).toBe(left.id);
    expect(next.previous?.snap).toBe(1);
    expect(next.previous?.previous).toBeNull();
    await second.close();
});

test('a stylesheet of another origin never reaches a report: not its address, only a count', async ({ page }) => {
    test.setTimeout(60_000);
    await page.route('https://example.invalid/**', (route) => route.fulfill({ contentType: 'text/css', body: 'a{}' }));
    // What a browser extension or a third party adds to the page before the reporter looks: a stylesheet and a style preload.
    await page.addInitScript(() => {
        const add = () => {
            const sheet = document.createElement('link');
            sheet.rel = 'stylesheet';
            sheet.href = 'https://example.invalid/x.css';
            const preload = document.createElement('link');
            preload.rel = 'preload';
            preload.as = 'style';
            preload.href = 'https://example.invalid/y.css';
            (document.head ?? document.documentElement).append(sheet, preload);
        };
        // The init script can run before the document has an element.
        if (document.documentElement) add();
        else {
            const observer = new MutationObserver(() => {
                if (!document.documentElement) return;
                observer.disconnect();
                add();
            });
            observer.observe(document, { childList: true });
        }
    });
    const urls = watchDiag(page);
    await page.goto('/login');
    await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();
    const foreign = await page.evaluate(() => Array.from(document.styleSheets).filter((s) => (s.href ?? '').includes('example.invalid')).length);
    expect(foreign, 'the page itself holds the foreign sheet').toBeGreaterThanOrEqual(1);

    const first = await snapshot(urls, 1);
    const second = await snapshot(urls, 2);
    for (const p of [first, second]) {
        expect(JSON.stringify(p), `snapshot ${p.snap} names the foreign host`).not.toContain('example.invalid');
        expect(p.sheetsForeign, `snapshot ${p.snap} counts the foreign sheet`).toBeGreaterThanOrEqual(1);
        expect(p.assets.some((a) => a.url.includes('example'))).toBe(false);
    }
    // The site's own stylesheet stays listed.
    expect(second.assets.some((a) => a.tag === 'link' && a.url.endsWith('.css'))).toBe(true);
});

test('a lone surrogate in an error message becomes U+FFFD and the snapshot still arrives', async ({ page }) => {
    test.setTimeout(60_000);
    const urls = watchDiag(page);
    await page.goto('/login');
    await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();
    await page.evaluate(() => {
        window.dispatchEvent(new PromiseRejectionEvent('unhandledrejection', { promise: Promise.resolve(), reason: 'bad \uD800 x \uDC00 y' }));
        window.dispatchEvent(new PromiseRejectionEvent('unhandledrejection', { promise: Promise.resolve(), reason: 'pair \u{1F600} kept' }));
    });

    const second = await snapshot(urls, 2);
    expect(second.errors).toEqual(['rejection: bad \uFFFD x \uFFFD y', 'rejection: pair \u{1F600} kept']);
});

test('an unsent previous report survives a load whose sends all fail and goes out nested in the next load that gets through', async ({ context }) => {
    test.setTimeout(90_000);
    const seeded = { v: 1, id: 'seededid01', snap: 2, path: '/login', errors: ['seeded error'], previous: null };
    const read = (p: Page) => p.evaluate(() => JSON.parse(localStorage.getItem('footy-diag-last') ?? 'null') as Payload | null);

    // First load: every /__diag request is aborted, so nothing of it, and nothing of the seeded report, is sent.
    const first = await context.newPage();
    await first.route('**/__diag**', (route) => route.abort());
    await first.addInitScript((stored) => {
        if (!localStorage.getItem('footy-diag-last')) localStorage.setItem('footy-diag-last', stored);
    }, JSON.stringify(seeded));
    await first.goto('/login');
    await expect
        .poll(async () => {
            const stored = await read(first);
            return stored && stored.id !== seeded.id ? stored.snap : null;
        }, { timeout: 30_000, message: 'the first load stored its snapshot 2' })
        .toBe(2);
    const left = (await read(first)) as Payload;
    expect(left.id).not.toBe(seeded.id);
    // The unsent report rides in the stored one, one level only.
    expect(left.previous?.id).toBe(seeded.id);
    expect(left.previous?.previous).toBeNull();
    await first.unroute('**/__diag**');
    await first.close();

    // Second load: snapshot 1 carries the first load's report and, inside it, the seeded one.
    const second = await context.newPage();
    const urls = watchDiag(second);
    await second.goto('/login');
    const next = await snapshot(urls, 1);
    expect(next.previous?.id).toBe(left.id);
    expect(next.previous?.previous?.id).toBe(seeded.id);
    expect(next.previous?.previous?.previous).toBeNull();
    // It got through: the stored report no longer carries any previous, nor does snapshot 2's.
    await expect
        .poll(async () => {
            const stored = await read(second);
            return stored && stored.id === next.id ? stored.previous : 'other';
        }, { timeout: 15_000 })
        .toBeNull();
    const later = await snapshot(urls, 2);
    expect(later.previous).toBeNull();
    await second.close();
});

test('a browser without img.referrerPolicy sends the fetch transport only, never an image request that would carry the page URL as Referer', async ({ page }) => {
    test.setTimeout(60_000);
    await page.addInitScript(() => {
        delete (HTMLImageElement.prototype as { referrerPolicy?: string }).referrerPolicy;
    });
    const requests = watchDiagRequests(page);
    const urls = watchDiag(page);
    await page.goto('/login?referer_probe=QUERY_SECRET');
    await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();
    await expect.poll(() => sent(urls, 1), { timeout: 30_000 }).toBe(true);

    expect(new Set(urls.map((u) => u.searchParams.get('v')))).toEqual(new Set(['fetch']));
    expect(requests.some((r) => r.resourceType() === 'image')).toBe(false);
    const all = reports(urls);
    expect([...all.keys()].filter((k) => k.startsWith('1/'))).toEqual(['1/fetch']);
});

test('an unsent previous report survives a 502 from /__diag: only a 204 counts as delivered', async ({ context }) => {
    test.setTimeout(90_000);
    const seeded = { v: 1, id: 'seededid02', snap: 2, path: '/login', errors: ['seeded error'], previous: null };
    const read = (p: Page) => p.evaluate(() => JSON.parse(localStorage.getItem('footy-diag-last') ?? 'null') as Payload | null);

    // First load: every /__diag request is answered 502 (a proxy during a deploy), so the seeded report was not delivered.
    const first = await context.newPage();
    await first.route('**/__diag**', (route) => route.fulfill({ status: 502, body: 'Bad Gateway' }));
    await first.addInitScript((stored) => {
        if (!localStorage.getItem('footy-diag-last')) localStorage.setItem('footy-diag-last', stored);
    }, JSON.stringify(seeded));
    await first.goto('/login');
    // After snapshot 1's answers (the 502) were in, snapshot 2 is stored at 8 s: both still carry the seeded report.
    await expect
        .poll(async () => {
            const stored = await read(first);
            return stored && stored.id !== seeded.id ? stored.snap : null;
        }, { timeout: 30_000, message: 'the first load stored its snapshot 2' })
        .toBe(2);
    const left = (await read(first)) as Payload;
    expect(left.previous?.id, 'the seeded report is still unsent').toBe(seeded.id);
    expect(left.previous?.previous).toBeNull();
    await first.unroute('**/__diag**');
    await first.close();

    // Second load: snapshot 1 carries the first load's report and, inside it, the seeded one.
    const second = await context.newPage();
    const urls = watchDiag(second);
    await second.goto('/login');
    const next = await snapshot(urls, 1);
    expect(next.previous?.id).toBe(left.id);
    expect(next.previous?.previous?.id).toBe(seeded.id);
    await second.close();
});

test('nginx answers /__diag with 204, no-store and no cookie, never the app', async ({ request }) => {
    const path = `/__diag?r=abcdefghij&s=1&v=fetch&i=1&n=1&d=${'A'.repeat(6000)}`;
    const response = await request.get(path);
    expect(response.status()).toBe(204);
    expect(response.headers()['cache-control']).toBe('no-store');
    expect(response.headers()['set-cookie']).toBeUndefined();
    expect(response.headers()['content-type']).toBeUndefined();
    expect(await response.text()).toBe('');

    // The exact location only: a sub-path still reaches the app (a 404 page with the shell).
    const other = await request.get('/__diag/x');
    expect(other.headers()['content-type']).toContain('text/html');
});

test('in the real HTML the reporter comes before the first stylesheet and the first module script', async ({ request }) => {
    for (const path of ['/', '/login']) {
        const html = await (await request.get(path)).text();
        const reporter = html.indexOf('/__diag');
        const charset = html.indexOf('<meta charset="utf-8">');
        const firstScript = html.indexOf('<script');
        expect(charset, path).toBeGreaterThanOrEqual(0);
        expect(firstScript, path).toBeGreaterThan(charset);
        expect(reporter, path).toBeGreaterThan(firstScript);
        expect(reporter, path).toBeLessThan(html.indexOf('<link'));
        expect(reporter, path).toBeLessThan(html.indexOf('<script type="module"'));
        expect(html.slice(charset, firstScript).trim(), path).toBe('<meta charset="utf-8">');
        expect(html.indexOf('rel="stylesheet"'), path).toBeGreaterThan(reporter);
        expect(html.indexOf('rel="modulepreload"'), path).toBeGreaterThan(reporter);
    }
});
