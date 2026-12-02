import type { APIRequestContext, Page } from '@playwright/test';
import { expect } from './support';

// Helpers for the service worker (public/build/sw.js, issue #63). The config blocks service workers; a spec that uses
// these runs with `serviceWorkers: 'allow'` (test.use or browser.newContext).

/** Waits until a service worker controls the page and is activated (sw.js claims the open pages on activation). */
export async function activeWorker(page: Page): Promise<void> {
    await expect
        .poll(() => page.evaluate(() => navigator.serviceWorker?.controller?.state ?? null), { message: 'an activated service worker controls the page', timeout: 20_000 })
        .toBe('activated');
}

/** The origin's Cache Storage: cache name to the URL paths it holds, sorted. The page must be on the app's origin. */
export function cacheEntries(page: Page): Promise<Record<string, string[]>> {
    return page.evaluate(async () => {
        const entries: Record<string, string[]> = {};
        for (const name of await caches.keys()) {
            const cache = await caches.open(name);
            entries[name] = (await cache.keys()).map((r) => new URL(r.url).pathname).sort();
        }
        return entries;
    });
}

/** The text of the built worker as the server sends it. */
export async function workerScript(request: APIRequestContext): Promise<string> {
    const response = await request.get('/build/sw.js');
    expect(response.status(), 'GET /build/sw.js').toBe(200);
    return response.text();
}

/** The build version the worker carries (`const VERSION = '<16 hex>'`), part of its cache name. */
export function workerVersion(script: string): string {
    const version = /const VERSION = '([0-9a-f]{16})';/.exec(script)?.[1];
    if (version === undefined) throw new Error('sw.js carries no 16-hex VERSION');
    return version;
}

/** The paths the worker stores on install (`const PRECACHE = [...]`). */
export function workerPrecache(script: string): string[] {
    const list = /const PRECACHE = (\[[^\]]*\]);/.exec(script)?.[1];
    if (list === undefined) throw new Error('sw.js carries no PRECACHE list');
    return JSON.parse(list) as string[];
}
