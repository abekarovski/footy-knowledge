import type { Page } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { gzipSync } from 'node:zlib';
import { currentRound, expect, expectHomeWithoutGame, kickOff, register, signedInNoGameStubs, stubApi, test } from './support';

// Build budgets for issue #13, chromium project only (the config keeps this file out of mobile). The build checks
// read public/build/manifest.json from the mounted src after the Vite build; the browser checks watch the requests.
// Sizes are gzip level 9, in bytes; kB is 1000 bytes.

/** One chunk in Vite's build manifest (public/build/manifest.json). */
interface Chunk {
    file: string;
    isEntry?: boolean;
    imports?: string[];
    dynamicImports?: string[];
    css?: string[];
    assets?: string[];
}

type Manifest = Record<string, Chunk>;

const ENTRY = 'resources/js/app.ts';
const ENTRY_BUDGET = 70_000;
// Owner decision 2026-11-30: all CSS at most 20 000 B gzip -9. #39 (versus mode: the invite banner, the opponent bug,
// the VS intro, the notice, the Versus pages and the result) measured 14 865 B gzip -9 (one file, `style-*.css`).
const CSS_BUDGET = 20_000;

/** The font files base.css declares: Barlow Condensed 800 and 900 italic, Barlow 400 and 600, latin and latin-ext. */
const FONTS = [
    'barlow-condensed-latin-800-italic.woff2',
    'barlow-condensed-latin-900-italic.woff2',
    'barlow-condensed-latin-ext-800-italic.woff2',
    'barlow-condensed-latin-ext-900-italic.woff2',
    'barlow-latin-400-normal.woff2',
    'barlow-latin-600-normal.woff2',
    'barlow-latin-ext-400-normal.woff2',
    'barlow-latin-ext-600-normal.woff2',
];

const FONT_FILE = /\.(woff2?|ttf|otf|eot)$/;

function buildPath(file: string): string {
    return fileURLToPath(new URL(`../public/build/${file}`, import.meta.url));
}

function manifest(): Manifest {
    return JSON.parse(readFileSync(buildPath('manifest.json'), 'utf8'));
}

function gzipSize(file: string): number {
    return gzipSync(readFileSync(buildPath(file)), { level: 9 }).length;
}

/** Every CSS file of the build: CSS entries and the CSS of every chunk. */
function cssFiles(m: Manifest): string[] {
    const files = new Set<string>();
    for (const chunk of Object.values(m)) {
        if (chunk.file.endsWith('.css')) files.add(chunk.file);
        (chunk.css ?? []).forEach((file) => files.add(file));
    }
    return [...files].sort();
}

/** Every font file of the build: font entries and the font assets of every chunk. */
function fontFiles(m: Manifest): string[] {
    const files = new Set<string>();
    for (const chunk of Object.values(m)) {
        [chunk.file, ...(chunk.assets ?? [])].filter((file) => FONT_FILE.test(file)).forEach((file) => files.add(file));
    }
    return [...files].sort();
}

/** The paths of the .js files the page requests from now on (imports and modulepreload links alike). */
function watchScripts(page: Page): string[] {
    const paths: string[] = [];
    page.on('request', (r) => {
        const path = new URL(r.url()).pathname;
        if (path.endsWith('.js')) paths.push(path);
    });
    return paths;
}

/** The files the browser loads before the app runs: the entry chunk and every chunk it imports statically. */
function entryClosure(m: Manifest): string[] {
    const seen = new Set<string>();
    const walk = (key: string): void => {
        if (seen.has(key)) return;
        const chunk = m[key];
        if (chunk === undefined) throw new Error(`manifest has no chunk ${key}`);
        seen.add(key);
        (chunk.imports ?? []).forEach(walk);
    };
    walk(ENTRY);
    return [...seen].map((key) => m[key].file);
}

test.describe('stage 1', () => {
    test('no assets/motion- file is in the entry closure', async () => {
        const m = manifest();
        expect(m[ENTRY]?.isEntry).toBe(true);
        const closure = entryClosure(m);
        expect(closure).toContain(m[ENTRY].file);
        expect(closure.filter((file) => file.startsWith('assets/motion-'))).toEqual([]);
    });
});

test.describe('stage 5', () => {
    test.describe('build', () => {
        test('the entry and its static imports are at most 70 kB gzip (level 9)', async () => {
            const sizes = entryClosure(manifest()).map((file) => ({ file, gzip: gzipSize(file) }));
            const total = sizes.reduce((sum, s) => sum + s.gzip, 0);
            expect(total, `entry closure gzip: ${JSON.stringify(sizes)}`).toBeLessThanOrEqual(ENTRY_BUDGET);
        });

        test(`all CSS is at most ${CSS_BUDGET} bytes gzip (level 9)`, async () => {
            const files = cssFiles(manifest());
            expect(files.length, 'CSS files in the build').toBeGreaterThan(0);
            // Each file is served and compressed on its own, so the budget is the sum of the files' gzip sizes.
            const sizes = files.map((file) => ({ file, gzip: gzipSize(file) }));
            const total = sizes.reduce((sum, s) => sum + s.gzip, 0);
            expect(total, `CSS gzip: ${JSON.stringify(sizes)}`).toBeLessThanOrEqual(CSS_BUDGET);
        });

        test('font assets are woff2 only', async () => {
            const fonts = fontFiles(manifest());
            expect(fonts.length, 'font files in the build').toBeGreaterThan(0);
            expect(fonts.filter((file) => !file.endsWith('.woff2'))).toEqual([]);
        });

        test('exactly the 8 expected font files ship', async () => {
            const fonts = fontFiles(manifest());
            // Vite names an asset <name>-<8 character hash>.<ext>.
            expect(fonts.map((file) => file.replace(/^assets\//, '').replace(/-[\w-]{8}(\.\w+)$/, '$1')).sort()).toEqual(FONTS);
            // And the CSS uses every one of them.
            const css = cssFiles(manifest())
                .map((file) => readFileSync(buildPath(file), 'utf8'))
                .join('\n');
            expect(fonts.filter((file) => !css.includes(`/build/${file}`)), 'font files no CSS refers to').toEqual([]);
        });

        test('confetti- is reachable only through dynamic imports', async () => {
            const m = manifest();
            const confetti = Object.entries(m).filter(([, chunk]) => chunk.file.startsWith('assets/confetti-'));
            expect(confetti.length, 'confetti chunks in the build').toBeGreaterThan(0);
            const keys = new Set(confetti.map(([key]) => key));
            const staticImporters = Object.entries(m)
                .filter(([, chunk]) => (chunk.imports ?? []).some((key) => keys.has(key)))
                .map(([key]) => key);
            expect(staticImporters, 'chunks importing a confetti chunk statically').toEqual([]);
            const dynamicImporters = Object.values(m).filter((chunk) => (chunk.dynamicImports ?? []).some((key) => keys.has(key)));
            expect(dynamicImporters.length, 'chunks importing a confetti chunk dynamically').toBeGreaterThan(0);
            expect(entryClosure(m).filter((file) => file.startsWith('assets/confetti-'))).toEqual([]);
        });

        test('echo- (laravel-echo and pusher-js) is reachable only through the dynamic import of realtime/client.ts', async () => {
            const m = manifest();
            const client = 'resources/js/realtime/client.ts';
            const echo = Object.entries(m).filter(([, chunk]) => chunk.file.startsWith('assets/echo-'));
            expect(echo.length, 'echo chunks in the build').toBeGreaterThan(0);
            const keys = new Set(echo.map(([key]) => key));
            const staticImporters = Object.entries(m)
                .filter(([, chunk]) => (chunk.imports ?? []).some((key) => keys.has(key)))
                .map(([key]) => key);
            expect(staticImporters, 'chunks importing an echo chunk statically').toEqual([client]);
            const dynamicImporters = Object.values(m).filter((chunk) => (chunk.dynamicImports ?? []).includes(client));
            expect(dynamicImporters.length, 'chunks importing the client dynamically').toBeGreaterThan(0);
            expect(Object.values(m).filter((chunk) => (chunk.imports ?? []).includes(client)), 'chunks importing the client statically').toEqual([]);
            const closure = entryClosure(m);
            expect(closure.filter((file) => file.startsWith('assets/echo-') || file === m[client].file)).toEqual([]);
            // The two libraries are in the echo group and nowhere else: no other chunk holds their protocol strings.
            const strays = Object.values(m)
                .filter((chunk) => chunk.file.endsWith('.js') && !chunk.file.startsWith('assets/echo-'))
                .filter((chunk) => /pusher_internal:|X-Socket-Id/.test(readFileSync(buildPath(chunk.file), 'utf8')));
            expect(strays.map((chunk) => chunk.file), 'chunks outside the echo group that hold echo or pusher code').toEqual([]);
        });

        test('the bell, its store and the realtime module stay out of the entry closure', async () => {
            // The code of the store, the bell and the realtime module holds these strings; the entry's code does not.
            const held = entryClosure(manifest()).filter((file) => /notifications\/read|reverb-key|users\.\$\{|friends\.changed|notification\.deleted/.test(readFileSync(buildPath(file), 'utf8')));
            expect(held, 'entry chunks that hold the notifications store or the realtime module').toEqual([]);
        });

        test('the friends store stays out of the entry closure', async () => {
            // The store holds the badge count's API path; AppShell and pages/Friends, both lazy, are its only importers.
            const held = entryClosure(manifest()).filter((file) => /friends\/requests\/count/.test(readFileSync(buildPath(file), 'utf8')));
            expect(held, 'entry chunks that hold the friends store').toEqual([]);
        });

        test('the versus store, the invite banner, the VS intro and the battle notice stay out of the entry closure', async () => {
            // The store holds the versus API paths and the 'versus.invite' event name; the kit parts hold their test ids.
            const held = entryClosure(manifest()).filter((file) =>
                /versus\/heartbeat|versus\/current|versus\.invite|footy-vs-|invite-banner|versus-intro|versus-notice|opponent-bug/.test(readFileSync(buildPath(file), 'utf8')),
            );
            expect(held, 'entry chunks that hold the versus store or its kit parts').toEqual([]);
        });
        test('the service worker registration is a lazy chunk, never in the entry closure', async () => {
            const m = manifest();
            const register = 'resources/js/pwa/register.ts';
            const held = entryClosure(m).filter((file) => /serviceWorker\.register|build\/sw\.js|offline\.html/.test(readFileSync(buildPath(file), 'utf8')));
            expect(held, 'entry chunks that hold service worker registration code').toEqual([]);
            expect(m[ENTRY].dynamicImports ?? [], 'the entry imports the registration dynamically').toContain(register);
            expect(m[register], `manifest has ${register}`).toBeDefined();
            expect(readFileSync(buildPath(m[register].file), 'utf8')).toContain('serviceWorker.register');
        });

        test('sw.js carries a 16-hex VERSION and precaches the offline screen and two built fonts', async () => {
            const sw = readFileSync(buildPath('sw.js'), 'utf8');
            expect(sw).toMatch(/const VERSION = '[0-9a-f]{16}';/);
            expect(sw).toContain('`footy-app-${VERSION}`');
            expect(sw, 'placeholders left in sw.js').not.toMatch(/__[A-Z0-9_]+__/);
            const precache = JSON.parse(/const PRECACHE = (\[[^\]]*\]);/.exec(sw)?.[1] ?? 'null') as string[] | null;
            expect(precache).not.toBeNull();
            const fonts = fontFiles(manifest());
            const font = (name: string): string | undefined => fonts.find((file) => file.startsWith(`assets/${name}-`) && /^-[\w-]{8}\.woff2$/.test(file.slice(`assets/${name}`.length)));
            const f400 = font('barlow-latin-400-normal');
            const f800 = font('barlow-condensed-latin-800-italic');
            expect(f400, 'the built Barlow 400 latin font').toBeDefined();
            expect(f800, 'the built Barlow Condensed 800 italic latin font').toBeDefined();
            expect(precache).toEqual(['/build/offline.html', `/build/${f400}`, `/build/${f800}`]);
        });

        test('offline.html uses the tokens and the built fonts, with no colour value of its own', async () => {
            const html = readFileSync(buildPath('offline.html'), 'utf8');
            const tokens = readFileSync(fileURLToPath(new URL('../resources/css/tokens.css', import.meta.url)), 'utf8');
            expect(html, 'offline.html inlines tokens.css').toContain(tokens);
            expect(html, 'placeholders left in offline.html').not.toMatch(/__[A-Z0-9_]+__/);
            expect(html).toContain('You are offline');
            expect(html).toContain('Try again');
            const own = html.replace(tokens, '');
            expect(own.match(/#[0-9a-fA-F]{3,8}\b/g) ?? [], 'hex colours outside tokens.css').toEqual([]);
            for (const name of ['barlow-latin-400-normal', 'barlow-condensed-latin-800-italic']) {
                const file = fontFiles(manifest()).find((f) => f.startsWith(`assets/${name}-`));
                expect(own, name).toContain(`url('/build/${file}')`);
            }
        });
    });

    test.describe('browser', () => {
        // Motion on: a chunk that loads only for animation must not hide behind reduced motion.
        test.use({ reducedMotion: 'no-preference' });

        test('/login requests no motion-*.js', async ({ page }) => {
            const scripts = watchScripts(page);
            await page.goto('/login');
            await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();
            await page.waitForLoadState('networkidle');
            expect(scripts.length, 'scripts requested').toBeGreaterThan(0);
            expect(scripts.filter((path) => path.includes('/assets/motion-'))).toEqual([]);
        });

        test('/login requests no echo-*.js or client-*.js and opens no websocket', async ({ page }) => {
            const scripts = watchScripts(page);
            const sockets: string[] = [];
            page.on('websocket', (ws) => sockets.push(ws.url()));
            await page.goto('/login');
            await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();
            await page.waitForLoadState('networkidle');
            expect(scripts.length, 'scripts requested').toBeGreaterThan(0);
            expect(scripts.filter((path) => path.includes('/assets/echo-') || path.includes('/assets/client-'))).toEqual([]);
            expect(sockets).toEqual([]);
        });

        test('/ requests no motion-*.js', async ({ page }) => {
            const scripts = watchScripts(page);
            const unexpected = await stubApi(page, signedInNoGameStubs());
            await page.goto('/');
            await expectHomeWithoutGame(page);
            await page.waitForLoadState('networkidle');
            expect(scripts.length, 'scripts requested').toBeGreaterThan(0);
            expect(scripts.filter((path) => path.includes('/assets/motion-'))).toEqual([]);
            expect(unexpected, 'API calls the test did not stub').toEqual([]);
        });

        test('/play without a personal best requests no confetti-*.js', async ({ page }) => {
            const scripts = watchScripts(page);
            await register(page);
            await kickOff(page);
            // The round intro (motion on) ends by itself after 900 ms.
            await expect(page.getByTestId('round-intro')).toHaveCount(0);
            // A total of 0 is never a personal best.
            await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
            await page.getByRole('dialog').getByRole('button', { name: 'Finish game' }).click();
            await expect(page.getByTestId('final-score')).toHaveText(/^\s*0\s*\//);
            // The burst, had it played, loads its chunk at once.
            await page.waitForTimeout(1500);
            await page.waitForLoadState('networkidle');
            expect(scripts.some((path) => path.includes('/assets/Play-')), 'the Play chunk loaded').toBe(true);
            expect(scripts.filter((path) => path.includes('/assets/confetti-'))).toEqual([]);
        });

        test('on Longest Word the Connections board chunk is requested before its tab is tapped', async ({ page }) => {
            const board = `/build/${manifest()['resources/js/components/games/connections/ConnectionsBoard.vue'].file}`;
            const scripts = watchScripts(page);
            await register(page);
            await kickOff(page);
            await expect(currentRound(page, 'Longest Word')).toBeVisible();
            await expect.poll(() => scripts.includes(board), `${board} requested`).toBe(true);
            await expect(currentRound(page, 'Longest Word')).toBeVisible();
            await expect(page.getByRole('tab', { name: 'Connections', exact: true, selected: true })).toHaveCount(0);
        });
    });
});
