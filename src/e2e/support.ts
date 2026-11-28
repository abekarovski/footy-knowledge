import { expect, test as base, type Page, type Request, type Response } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

/** The seeded content (database/seeders/data/prototype.json), so tests can play with the right answers. */
export interface Prototype {
    words: string[];
    spojnice: { title: string; pairs: [string, string][] }[];
    kzz: { q: string; o: string[]; a: number }[];
    korak: { a: string; al: string[]; steps: string[] }[];
    asoc: { cols: [string, string, string, string, string, string[]][]; conn: string; keys: string[][] }[];
}

export const DATA: Prototype = JSON.parse(
    readFileSync(fileURLToPath(new URL('../database/seeders/data/prototype.json', import.meta.url)), 'utf8'),
);

/** Every e2e account uses this domain; ../e2e.sh deletes them afterwards (artisan e2e:prune). */
export const E2E_DOMAIN = 'e2e.test';

export interface Player {
    name: string;
    email: string;
    password: string;
}

export function newPlayer(): Player {
    const id = `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;
    return { name: `E2E ${id.slice(-6)}`, email: `e2e-${id}@${E2E_DOMAIN}`, password: `pw-${id}-secret` };
}

/** An API answer a test accepts on purpose (a stubbed failure): `method` any when left out. */
export interface AllowedProblem {
    method?: string;
    path: string;
    status: number;
}

/** What Home, Leaderboard and My games fetch; a request can end 401 when the player logs out while it is in flight. */
const PAGE_READS = ['/api/games/current', '/api/me/games', '/api/me/stats', '/api/leaderboard'];

/**
 * API answers the app expects in normal use: the guest check, "no game yet" (the app then starts one), a wrong
 * login, the rules refusing a move (409) or an input (422), the stats of a player's first visit and a page read cut
 * off by logging out. Anything else 4xx or 5xx fails the test.
 */
async function expectedApiError(r: Response): Promise<boolean> {
    const method = r.request().method();
    const path = new URL(r.url()).pathname;
    const code = r.status();
    if (code === 401 && method === 'GET' && path === '/api/auth/me') return true;
    if (code === 401 && method === 'GET' && PAGE_READS.includes(path)) return true;
    if (code === 404 && method === 'GET' && path === '/api/me/stats') return true;
    if (code === 404 && method === 'GET' && path === '/api/games/current') {
        return ((await r.json().catch(() => ({}))) as { message?: string }).message === 'No game in progress.';
    }
    if (code === 422 && method === 'POST' && ['/api/auth/login', '/api/auth/register'].includes(path)) return true;
    return (code === 409 || code === 422) && path.startsWith('/api/games/');
}

/**
 * Fails the test on any uncaught page error, console error (other than the browser's own line for a failed
 * request, which the API check covers), unexpected API error, and on a "Something went wrong" box left on the page.
 * `allowProblems` (`test.use({ allowProblems: [{ path: '/api/leaderboard', status: 500 }] })`) lists API errors a
 * test stubs on purpose; a test that lists any also expects the "Something went wrong" retry screen.
 */
export const test = base.extend<{ problems: string[]; allowProblems: AllowedProblem[] }>({
    allowProblems: [[], { option: true }],
    problems: [
        async ({ page, allowProblems }, use) => {
            const problems: string[] = [];
            const pending: Promise<void>[] = [];
            page.on('console', (m) => {
                if (m.type() === 'error' && !m.text().startsWith('Failed to load resource')) problems.push(`console: ${m.text()}`);
            });
            page.on('pageerror', (e) => problems.push(`page error: ${e.message}`));
            page.on('response', (r) => {
                if (!new URL(r.url()).pathname.startsWith('/api/') || r.status() < 400) return;
                const allowed = allowProblems.some(
                    (a) => a.path === new URL(r.url()).pathname && a.status === r.status() && (!a.method || a.method === r.request().method()),
                );
                pending.push(
                    (allowed ? Promise.resolve(true) : expectedApiError(r)).then((ok) => {
                        if (!ok) problems.push(`HTTP ${r.status()} ${r.request().method()} ${new URL(r.url()).pathname}`);
                    }),
                );
            });
            await use(problems);
            await Promise.all(pending);
            if (!page.isClosed() && allowProblems.length === 0) {
                if (await page.getByText('Something went wrong').count()) problems.push('Something went wrong on the page');
            }
            expect(problems, 'browser problems').toEqual([]);
        },
        { auto: true },
    ],
});

export { expect };

export async function register(page: Page, player: Player = newPlayer()): Promise<Player> {
    await page.goto('/register');
    await page.getByLabel('Your name').fill(player.name);
    await page.getByLabel('Email').fill(player.email);
    await page.getByLabel('Password', { exact: true }).fill(player.password);
    await page.getByLabel('Password again').fill(player.password);
    await page.getByRole('button', { name: 'Create account' }).click();
    await expectHomeWithoutGame(page);
    return player;
}

/** Home of a player with no game in progress: "Kick off" is offered. */
export async function expectHomeWithoutGame(page: Page): Promise<void> {
    await expect(page).toHaveURL(/\/$/);
    await expect(page.getByRole('link', { name: 'Kick off' })).toBeVisible();
}

/** Starts the first game from Home ("Kick off") and waits for the match at /play. */
export async function kickOff(page: Page): Promise<void> {
    await page.getByRole('link', { name: 'Kick off' }).click();
    await expect(page).toHaveURL(/\/play$/);
    await expectGameLoaded(page);
}

export async function login(page: Page, player: Player): Promise<void> {
    await page.goto('/login');
    await page.getByLabel('Email').fill(player.email);
    await page.getByLabel('Password', { exact: true }).fill(player.password);
    await page.getByRole('button', { name: 'Log in' }).click();
}

/** Home has the app nav (the match page has none on a phone): Account, then "Log out". */
export async function logout(page: Page): Promise<void> {
    await page.goto('/');
    await page.getByRole('button', { name: 'Account' }).click();
    await page.getByRole('button', { name: 'Log out' }).click();
    await expect(page).toHaveURL(/\/login/);
}

/** The match page (/play) shows a game (a round's status or the final score, and no error box). */
export async function expectGameLoaded(page: Page): Promise<void> {
    await expect(page.getByRole('tab', { name: 'Longest Word' })).toBeVisible();
    await expect(page.getByRole('tab', { selected: true })).toBeVisible();
    await expect(page.getByTestId('status-head').or(page.getByTestId('final-score')).first()).toBeVisible();
    await expect(page.getByText('Something went wrong')).toHaveCount(0);
    await expect(page.getByTestId('loading')).toHaveCount(0);
}

export function status(page: Page) {
    return page.getByTestId('status-head');
}

/** The round the Play page shows: its tab is the selected one. */
export function currentRound(page: Page, name: string) {
    return page.getByRole('tab', { name, exact: true, selected: true });
}

export async function tab(page: Page, name: string): Promise<void> {
    await page.getByRole('tab', { name, exact: true }).click();
    await expect(currentRound(page, name)).toBeVisible();
}

/** The longest seeded word the letters make (what the server's computer word is). */
export function bestWord(letters: string[]): string {
    let best = '';
    for (const word of DATA.words) {
        if (word.length > best.length && canMake(word, letters)) best = word;
    }
    return best;
}

function canMake(word: string, letters: string[]): boolean {
    const left = [...letters];
    for (const ch of word) {
        const i = left.indexOf(ch);
        if (i < 0) return false;
        left.splice(i, 1);
    }
    return true;
}

function escapeRegExp(text: string): string {
    return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

export function exact(text: string): RegExp {
    return new RegExp(`^\\s*${escapeRegExp(text)}\\s*$`);
}

/** A score "total / max", whatever the whitespace around the slash ("0/ 194", "0 / 194"). */
export function outOf(total: number, max: number): RegExp {
    return new RegExp(`^\\s*${escapeRegExp(String(total))}\\s*/\\s*${max}\\s*$`);
}

/** A stubbed API response, recorded from the real API (src/e2e/fixtures). Fixtures carry no unrevealed answer. */
export function fixture<T = unknown>(name: string): T {
    return JSON.parse(readFileSync(fileURLToPath(new URL(`./fixtures/${name}`, import.meta.url)), 'utf8')) as T;
}

/** One stubbed answer: `json` with `status` (200 when left out), after `delay` ms. */
export interface Stub {
    status?: number;
    json?: unknown;
    delay?: number;
}

/** Keyed "METHOD /api/path" (no query); a function answers per request (a page number, say). */
export type Stubs = Record<string, Stub | ((request: Request) => Stub | Promise<Stub>)>;

export const GUEST: Stub = { status: 401, json: { message: 'Unauthenticated.' } };

/**
 * Stubs every /api/** call with `stubs`, read at request time (a test may change an entry later). `/api/auth/me`
 * answers the signed-in fixture unless `stubs` has it. Any other call answers 500 and is listed in the returned
 * array, so a page that fetches without the test knowing fails.
 */
export async function stubApi(page: Page, stubs: Stubs = {}): Promise<string[]> {
    const unexpected: string[] = [];
    await page.route('**/api/**', async (route) => {
        const request = route.request();
        const path = new URL(request.url()).pathname;
        const key = `${request.method()} ${path}`;
        let stub = stubs[key];
        if (stub === undefined && key === 'GET /api/auth/me') stub = { json: fixture('me.json') };
        if (stub === undefined) {
            unexpected.push(key);
            await route.fulfill({ status: 500, json: { message: 'Not stubbed in this test.' } });
            return;
        }
        const answer = typeof stub === 'function' ? await stub(request) : stub;
        if (answer.delay) await new Promise((done) => setTimeout(done, answer.delay));
        await route.fulfill({ status: answer.status ?? 200, json: answer.json ?? {} });
    });
    return unexpected;
}

/** A my-games page for the stub: `?page=` picks my-games-page-1.json or my-games-page-2.json (12 games). */
export function myGamesPages(request: Request): Stub {
    const n = new URL(request.url()).searchParams.get('page') === '2' ? 2 : 1;
    return { json: fixture(`my-games-page-${n}.json`) };
}

/** The game the fixture holds, with these rounds finished at these scores (a game part-way through). */
export function gameWithRoundsDone(done: Partial<Record<'longest_word' | 'connections' | 'quickfire' | 'steps' | 'associations', number>>) {
    const game = fixture<{ total: number; rounds: Record<string, { score: number; completed: boolean }> }>('current-game.json');
    for (const [key, score] of Object.entries(done)) {
        game.rounds[key].completed = true;
        game.rounds[key].score = score;
    }
    game.total = Object.values(done).reduce((sum, n) => sum + n, 0);
    return game;
}

/**
 * The API of a signed-in player (Sam Keeper, fixtures) with a game in progress, as Home, Leaderboard and My games
 * read it. `extra` adds or replaces entries.
 */
export function signedInStubs(extra: Stubs = {}): Stubs {
    return {
        'GET /api/games/current': { json: fixture('current-game.json') },
        'GET /api/me/games': myGamesPages,
        'GET /api/me/stats': { json: fixture('me-stats.json') },
        'GET /api/leaderboard': { json: fixture('leaderboard.json') },
        ...extra,
    };
}

/** The same without a game in progress: /api/games/current answers 404 as the real API does. */
export function signedInNoGameStubs(extra: Stubs = {}): Stubs {
    return signedInStubs({ 'GET /api/games/current': { status: 404, json: fixture('no-game.json') }, ...extra });
}

/** Longest Word: stops the letters and returns the 12 on the board. */
export async function boardLetters(page: Page): Promise<string[]> {
    await page.getByRole('button', { name: 'Stop' }).click();
    await expect(status(page)).toHaveText('Make your word');
    return page.getByRole('button', { name: /^Letter [A-Z]$/ }).evaluateAll((els) => els.map((e) => (e.textContent ?? '').trim()));
}

/** Longest Word: stops the letters, locks in the longest seeded word and returns its points (2 a letter). */
export async function playLongestWord(page: Page): Promise<number> {
    const word = bestWord(await boardLetters(page));
    expect(word.length).toBeGreaterThanOrEqual(7);
    await page.getByLabel('Your word').fill(word);
    await page.getByRole('button', { name: 'Lock in' }).click();
    await expect(status(page)).toHaveText(`+${word.length * 2} points`);
    return word.length * 2;
}

/** Quickfire: the seeded question on screen (matched by its text). */
export async function quickfireQuestion(page: Page): Promise<Prototype['kzz'][number]> {
    const text = ((await page.getByTestId('question').getByTestId('question-text').textContent()) ?? '').trim();
    const q = DATA.kzz.find((x) => x.q === text);
    expect(q, `Quickfire question "${text}"`).toBeTruthy();
    return q!;
}

/** Quickfire: the answer button with this text. */
export function quickfireOption(page: Page, text: string) {
    return page.getByTestId('options').getByRole('button', { name: text, exact: true });
}

/** Step by Step: the seeded puzzle on screen (matched by its first clue). */
export async function stepPuzzle(page: Page): Promise<Prototype['korak'][number]> {
    const first = (await page.getByTestId('clue').first().textContent())?.trim();
    const puzzle = DATA.korak.find((p) => p.steps[0] === first);
    expect(puzzle, `Step by Step puzzle starting "${first}"`).toBeTruthy();
    return puzzle!;
}
