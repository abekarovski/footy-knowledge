import { expect, test as base, type BrowserContext, type Locator, type Page, type Request, type Response, type WebSocket, type WebSocketRoute } from '@playwright/test';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

/** A pack file item as written in database/content (format in its README.md); sources are not needed here. */
interface PackEntity {
    qid: string;
    name: string;
}
interface PackQuickfire {
    key: string;
    question: string;
    options: string[];
    answer: string;
    difficulty: number;
    tags: string[];
}
interface PackConnections {
    key: string;
    title: string;
    pairs: { left: string; right: string }[];
}
interface PackSteps {
    key: string;
    answer: string;
    extra_aliases: string[];
    tags: string[];
    steps: { text: string }[];
}
/** An item of step-by-step-generated.json (`artisan content:generate-step-by-step`). */
interface GeneratedSteps extends PackSteps {
    kind: StepKind;
    name: string;
}
interface PackAssociations {
    key: string;
    columns: { clues: string[]; answer: string }[];
    final: { text: string };
}
/** An item of associations-generated.json: its answers may be outside entities.json, so a column carries its name. */
interface PackGeneratedAssociations {
    key: string;
    columns: { clues: string[]; name: string; extra_aliases: string[] }[];
    final: { text: string };
}

/** The kinds of answer a generated Step by Step puzzle has. */
export type StepKind = 'player' | 'club' | 'nation' | 'stadium' | 'competition';

/** A Step by Step puzzle db:seed publishes: hand-written in the pack, or generated from the catalogue. */
export interface StepPuzzle {
    key: string;
    /** The answer's QID. */
    entity: string;
    /** The answer as the board shows it once the round is over. */
    answer: string;
    /** The puzzle's extra aliases: spellings accepted besides the entity's own. */
    aliases: string[];
    /** The QIDs of the entities the puzzle involves. */
    tags: string[];
    steps: string[];
    generated: boolean;
    /** Null on a hand-written puzzle. */
    kind: StepKind | null;
}

/**
 * A column of an Associations puzzle: `answer` is the text the board shows once it is solved, `typed` what a test
 * types to solve it, and `family` the family name of a player answer of a generated puzzle (an accepted short form).
 */
export interface AssociationsColumn {
    clues: string[];
    answer: string;
    typed: string;
    family?: string;
}

/** The generated link kinds (key prefixes) whose column answers are people. */
const PEOPLE_KINDS = ['club-', 'nation-players-', 'born-', 'two-clubs-', 'squad-', 'shirt-'];

/**
 * The content db:seed syncs (the pack in database/content, the generated Quickfire questions, Associations puzzles
 * and Step by Step puzzles included), with QIDs resolved to names.
 */
export interface Content {
    words: string[];
    quickfire: { key: string; question: string; options: string[]; answer: number; difficulty: number; tags: string[] }[];
    connections: { key: string; title: string; pairs: [string, string][] }[];
    steps: StepPuzzle[];
    associations: { key: string; columns: AssociationsColumn[]; final: string }[];
}

function readJson<T>(path: string): T {
    return JSON.parse(readFileSync(fileURLToPath(new URL(path, import.meta.url)), 'utf8')) as T;
}

function readPack<T>(file: string): T[] {
    return readJson<T[]>(`../database/content/${file}.json`);
}

/** The Quickfire items of the pack: the hand-written ones, then the generated ones when the pack has that file. */
function readQuickfire(): PackQuickfire[] {
    const generated = existsSync(fileURLToPath(new URL('../database/content/quickfire-generated.json', import.meta.url)));
    return [...readPack<PackQuickfire>('quickfire'), ...(generated ? readPack<PackQuickfire>('quickfire-generated') : [])];
}

/**
 * The server's TextNormalizer::norm() for Latin text: lowercase, a few letters spelled out, accents and quotes
 * dropped, every other run of characters outside a-z0-9 one space.
 */
function norm(value: string): string {
    const letters: Record<string, string> = { đ: 'dj', ß: 'ss', æ: 'ae', ø: 'o', œ: 'o', ł: 'l' };
    return value
        .toLowerCase()
        .replace(/[đßæøœł]/g, (c) => letters[c])
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .replace(/['’‘`´]/g, '')
        .replace(/[^a-z0-9]+/g, ' ')
        .trim();
}

function stepItem(s: PackSteps, answer: string, kind: StepKind | null): StepPuzzle {
    return { key: s.key, entity: s.answer, answer, aliases: s.extra_aliases, tags: s.tags, steps: s.steps.map((x) => x.text), generated: kind !== null, kind };
}

/**
 * What a test types for a column: the shown name, or, when that has more than the 4 words a column guess may have
 * (AnswerMatcher::isName), the longest extra alias within them.
 */
function typedForm(name: string, extras: string[]): string {
    const fits = (text: string) => norm(text).split(' ').length <= 4;
    if (fits(name)) return name;
    return extras.filter(fits).sort((a, b) => b.length - a.length)[0] ?? name;
}

/** The generated Associations items when the pack has that file. */
function generatedAssociations(): Content['associations'] {
    const file = 'associations-generated';
    if (!existsSync(fileURLToPath(new URL(`../database/content/${file}.json`, import.meta.url)))) return [];
    return readPack<PackGeneratedAssociations>(file).map((a) => {
        const people = PEOPLE_KINDS.some((kind) => a.key.startsWith(kind));
        return {
            key: a.key,
            columns: a.columns.map((c) => ({
                clues: c.clues,
                answer: c.name,
                typed: typedForm(c.name, c.extra_aliases),
                family: people ? c.extra_aliases.find((alias) => c.name.endsWith(` ${alias}`)) : undefined,
            })),
            final: a.final.text,
        };
    });
}

function loadContent(): Content {
    const names = new Map(readPack<PackEntity>('entities').map((e) => [e.qid, e.name]));
    const name = (qid: string): string => {
        const found = names.get(qid);
        if (found === undefined) throw new Error(`entities.json has no ${qid}`);
        return found;
    };
    return {
        words: readPack<string>('words'),
        quickfire: readQuickfire().map((q) => {
            const answer = q.options.findIndex((o) => norm(o) === norm(q.answer));
            if (answer < 0) throw new Error(`Quickfire "${q.key}": the answer matches no option`);
            return { key: q.key, question: q.question, options: q.options, answer, difficulty: q.difficulty, tags: q.tags };
        }),
        connections: readPack<PackConnections>('connections').map((c) => ({
            key: c.key,
            title: c.title,
            pairs: c.pairs.map((p): [string, string] => [name(p.left), name(p.right)]),
        })),
        steps: [
            ...readPack<PackSteps>('step_by_step').map((s) => stepItem(s, name(s.answer), null)),
            ...readPack<GeneratedSteps>('step-by-step-generated').map((s) => stepItem(s, s.name, s.kind)),
        ],
        associations: [
            ...readPack<PackAssociations>('associations').map((a) => ({
                key: a.key,
                columns: a.columns.map((c) => ({ clues: c.clues, answer: name(c.answer), typed: name(c.answer) })),
                final: a.final.text,
            })),
            ...generatedAssociations(),
        ],
    };
}

export const DATA: Content = loadContent();

function stepTexts(generated: boolean): string[] {
    return DATA.steps.filter((s) => s.generated === generated).flatMap((s) => [s.answer, ...s.steps]);
}

/**
 * Every text the pack can put on a round page apart from the generated Step by Step puzzles: questions (the generated
 * Quickfire ones too), options, titles, names, steps, clues and finals (of the generated Associations puzzles too),
 * words.
 */
export const CORE_TEXTS: ReadonlySet<string> = new Set([
    ...DATA.words,
    ...DATA.quickfire.flatMap((q) => [q.question, ...q.options]),
    ...DATA.connections.flatMap((c) => [c.title, ...c.pairs.flat()]),
    ...stepTexts(false),
    ...DATA.associations.flatMap((a) => [a.final, ...a.columns.flatMap((c) => [c.answer, ...c.clues])]),
]);

/** CORE_TEXTS and the steps and answers of the generated Step by Step puzzles: everything db:seed can put on a round page. */
export const PACK_TEXTS: ReadonlySet<string> = new Set([...CORE_TEXTS, ...stepTexts(true)]);

/** The prototype content (database/seeders/data/prototype.json): Pest's fixture, no longer published by db:seed. */
interface Prototype {
    words: string[];
    spojnice: { title: string; pairs: [string, string][] }[];
    kzz: { q: string; o: string[] }[];
    korak: { a: string; steps: string[] }[];
    asoc: { cols: [string, string, string, string, string, string[]][]; conn: string }[];
}

/** True when `phrase` stands in `text` as a whole word or phrase: no letter or digit right before or after it. */
export function containsPhrase(text: string, phrase: string): boolean {
    // The plain search first: most phrases are nowhere in the text, and it is much faster than the pattern.
    if (!text.includes(phrase)) return false;
    const escaped = phrase.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    return new RegExp(`(^|[^\\p{L}\\p{N}])${escaped}($|[^\\p{L}\\p{N}])`, 'u').test(text);
}

/**
 * Prototype texts the pack dropped (rewritten or replaced): none of them may reach a round page, other than as a part
 * of a text of the Step by Step puzzle on it (a generated puzzle may name the same player or club). A text that stands
 * in one of CORE_TEXTS as a word or phrase (a name in a longer question or clue) can't be told apart on a page and is
 * left out. The generated Step by Step puzzles take nothing off the list.
 */
export const RETIRED_TEXTS: readonly string[] = (() => {
    const p = readJson<Prototype>('../database/seeders/data/prototype.json');
    const texts = [
        ...p.words,
        ...p.kzz.flatMap((q) => [q.q, ...q.o]),
        ...p.spojnice.flatMap((s) => [s.title, ...s.pairs.flat()]),
        ...p.korak.flatMap((k) => [k.a, ...k.steps]),
        ...p.asoc.flatMap((a) => [a.conn, ...a.cols.flatMap((c) => c.slice(0, 5) as string[])]),
    ];
    const pack = [...CORE_TEXTS].join('\n');
    return [...new Set(texts)].filter((t) => !containsPhrase(pack, t));
})();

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

/** A unique player name of exactly `length` characters (30, the longest name a player may have, by default). */
export function longName(length = 30): string {
    const id = `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`.slice(-6);
    return `E2E ${id} `.padEnd(length, 'x').slice(0, length);
}

/** An API answer a test accepts on purpose (a stubbed failure): `method` any when left out. */
export interface AllowedProblem {
    method?: string;
    path: string;
    status: number;
}

/**
 * What Home, Leaderboard, My games, the Games pages, Account (its Google link) and Friends fetch, and the shell's
 * friend-request count; a request can end 401 when the player logs out while it is in flight. The single-game reads are
 * per game: `/api/single-games/<key>`, `…/current` and `…/leaderboard`.
 */
const PAGE_READS = [
    '/api/games/current',
    '/api/me/games',
    '/api/me/stats',
    '/api/leaderboard',
    '/api/notifications',
    '/api/friends',
    '/api/friends/requests',
    '/api/friends/requests/count',
    '/api/account/google',
    '/api/versus/current',
];
const SINGLE_GAME_READ = /^\/api\/single-games\/[a-z_]+(\/current|\/leaderboard)?$/;
const SINGLE_GAME_CURRENT = /^\/api\/single-games\/[a-z_]+\/current$/;
const FRIEND_REQUEST = /^\/api\/friends\/requests\/\d+$/;
const FRIEND_REQUEST_ANSWER = /^\/api\/friends\/requests\/\d+\/(accept|decline)$/;
const NOTIFICATION = /^\/api\/notifications\/[^/]+$/;

/**
 * API answers the app expects in normal use: the guest check, "no game yet" (the app then starts one; a match or a
 * single play of one game), a wrong login or an account change with wrong input (422, Link Google's password too), a
 * friend request the API refuses (422: no such player, yourself, already friends, already pending), the rules refusing
 * a move (409) or an input (422), the stats of a player's first visit, a page read cut off by logging out, a friend
 * request answered or cancelled that is no longer pending (404 "Request not found.": the other player or another tab
 * got there first) and a delete of a notification that is already gone (404 "Notification not found."). Anything else
 * 4xx or 5xx fails the test.
 */
async function expectedApiError(r: Response): Promise<boolean> {
    const method = r.request().method();
    const path = new URL(r.url()).pathname;
    const code = r.status();
    if (code === 401 && method === 'GET' && path === '/api/auth/me') return true;
    if (code === 401 && method === 'GET' && (PAGE_READS.includes(path) || SINGLE_GAME_READ.test(path))) return true;
    if (code === 404 && method === 'GET' && path === '/api/me/stats') return true;
    if (code === 404 && method === 'GET' && (path === '/api/games/current' || SINGLE_GAME_CURRENT.test(path))) {
        return ((await r.json().catch(() => ({}))) as { message?: string }).message === 'No game in progress.';
    }
    if (code === 422 && method === 'POST' && ['/api/auth/login', '/api/auth/register', '/api/friends/requests'].includes(path)) return true;
    if (code === 404 && ((method === 'POST' && FRIEND_REQUEST_ANSWER.test(path)) || (method === 'DELETE' && FRIEND_REQUEST.test(path)))) {
        return ((await r.json().catch(() => ({}))) as { message?: string }).message === 'Request not found.';
    }
    if (code === 404 && method === 'DELETE' && NOTIFICATION.test(path)) {
        return ((await r.json().catch(() => ({}))) as { message?: string }).message === 'Notification not found.';
    }
    if (code === 422 && ['PUT', 'DELETE'].includes(method) && ['/api/account', '/api/account/name', '/api/account/email', '/api/account/password'].includes(path)) {
        return true;
    }
    if (code === 422 && method === 'POST' && path === '/api/account/google-link') return true;
    if (path.startsWith('/api/versus/')) return expectedVersusError(r, method, path, code);
    return (code === 409 || code === 422) && path.startsWith('/api/games/');
}

const VERSUS_INVITE_ANSWER = /^\/api\/versus\/invites\/\d+\/(accept|decline|cancel)$/;
const VERSUS_REMATCH = /^\/api\/versus\/duels\/\d+\/rematch$/;

/**
 * The refusals of the versus API the specs provoke: a challenge the rules refuse (404 "No player found.", 422 "You
 * cannot challenge yourself.", 409 for every other refusal), an answer to an invite that is no longer open or a Forfeit
 * on a battle that is over (409), and the battle reads a player makes when there is no battle (404 "No battle in
 * progress.": a reload on /versus/play after the result).
 */
async function expectedVersusError(r: Response, method: string, path: string, code: number): Promise<boolean> {
    if (method === 'POST' && (path === '/api/versus/invites' || VERSUS_REMATCH.test(path))) return [404, 409, 422].includes(code);
    if (method === 'POST' && (VERSUS_INVITE_ANSWER.test(path) || path === '/api/versus/current/forfeit')) return code === 409;
    // A beat in flight when the player logs out or deletes the account.
    if (code === 401 && method === 'POST' && path === '/api/versus/heartbeat') return true;
    if (code === 404 && method === 'GET' && ['/api/versus/current/game', '/api/versus/current/duel'].includes(path)) {
        return ((await r.json().catch(() => ({}))) as { message?: string }).message === 'No battle in progress.';
    }
    return false;
}

interface ProblemWatch {
    problems: string[];
    /** Waits for the answers still being checked, then looks for a "Something went wrong" box (not with `allow`). */
    finish: () => Promise<void>;
}

/** The checks of the `problems` fixture on one page: console errors, page errors and API errors nobody expects. */
function watchProblems(page: Page, allow: AllowedProblem[]): ProblemWatch {
    const problems: string[] = [];
    const pending: Promise<void>[] = [];
    page.on('console', (m) => {
        if (m.type() === 'error' && !m.text().startsWith('Failed to load resource')) problems.push(`console: ${m.text()}`);
    });
    page.on('pageerror', (e) => problems.push(`page error: ${e.message}`));
    page.on('response', (r) => {
        if (!new URL(r.url()).pathname.startsWith('/api/') || r.status() < 400) return;
        const allowed = allow.some((a) => a.path === new URL(r.url()).pathname && a.status === r.status() && (!a.method || a.method === r.request().method()));
        pending.push(
            (allowed ? Promise.resolve(true) : expectedApiError(r)).then((ok) => {
                if (!ok) problems.push(`HTTP ${r.status()} ${r.request().method()} ${new URL(r.url()).pathname}`);
            }),
        );
    });
    return {
        problems,
        finish: async () => {
            await Promise.all(pending);
            if (!page.isClosed() && allow.length === 0) {
                if (await page.getByText('Something went wrong').count()) problems.push('Something went wrong on the page');
            }
        },
    };
}

/**
 * Fails the test on any uncaught page error, console error (other than the browser's own line for a failed
 * request, which the API check covers), unexpected API error, and on a "Something went wrong" box left on the page.
 * `allowProblems` (`test.use({ allowProblems: [{ path: '/api/leaderboard', status: 500 }] })`) lists API errors a
 * test stubs on purpose; a test that lists any also expects the "Something went wrong" retry screen.
 *
 * `otherPlayer()` registers another player in a browser context of their own (Home shown; not watched by the problems
 * check); every context it opened is closed when the test ends, failed or not.
 *
 * `newPlayerPage()` is the player of a battle: a browser context of its own with a registered player, watched like
 * `page` (problems fail the test), connected to the realtime channel (`registerOnline`), closed when the test ends.
 */
export const test = base.extend<{
    problems: string[];
    allowProblems: AllowedProblem[];
    otherPlayer: () => Promise<{ page: Page; player: Player }>;
    newPlayerPage: () => Promise<Contender>;
}>({
    allowProblems: [[], { option: true }],
    otherPlayer: async ({ browser }, use) => {
        const contexts: BrowserContext[] = [];
        await use(async () => {
            const context = await browser.newContext();
            contexts.push(context);
            const page = await context.newPage();
            return { page, player: await register(page) };
        });
        await Promise.all(contexts.map((c) => c.close()));
    },
    newPlayerPage: async ({ browser, allowProblems }, use) => {
        const contexts: BrowserContext[] = [];
        const watched: ProblemWatch[] = [];
        await use(async () => {
            const context = await browser.newContext();
            contexts.push(context);
            const page = await context.newPage();
            watched.push(watchProblems(page, allowProblems));
            const joined = await registerOnline(page);
            return { page, ...joined };
        });
        for (const w of watched) await w.finish();
        await Promise.all(contexts.map((c) => c.close()));
        expect(
            watched.flatMap((w) => w.problems),
            'browser problems of the other players',
        ).toEqual([]);
    },
    problems: [
        async ({ page, allowProblems }, use) => {
            const watch = watchProblems(page, allowProblems);
            await use(watch.problems);
            await watch.finish();
            expect(watch.problems, 'browser problems').toEqual([]);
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

/** A server throttle per IP and minute: `limit` requests, counted in `file`. */
interface Throttle {
    limit: number;
    file: string;
}

const THROTTLE_WINDOW_MS = 60_000;

/**
 * The requests of this run, in a file per throttle: every project (chromium, mobile) gets its own worker process, and
 * the server counts the requests of all of them. Workers run one at a time (workers: 1), so the file needs no lock.
 * POST /api/auth/login allows 5 an IP a minute (throttle:5,1).
 */
const LOGIN_THROTTLE: Throttle = { limit: 5, file: join(tmpdir(), 'footy-e2e-login-times.json') };

/**
 * GET /auth/google/redirect allows 10 an IP a minute (throttle:10,1,google-redirect), and so does the callback
 * (google-callback), which follows each redirect: counting the redirects keeps both under their limit.
 */
const GOOGLE_THROTTLE: Throttle = { limit: 10, file: join(tmpdir(), 'footy-e2e-google-times.json') };

function readTimes(throttle: Throttle, now: number): number[] {
    let times: unknown;
    try {
        times = JSON.parse(readFileSync(throttle.file, 'utf8'));
    } catch {
        return [];
    }
    return Array.isArray(times) ? times.filter((t): t is number => typeof t === 'number' && now - t <= THROTTLE_WINDOW_MS) : [];
}

/** Waits until this run has made fewer than the throttle's limit of requests in the last minute, then counts one. */
async function takeSlot(throttle: Throttle): Promise<void> {
    for (;;) {
        const now = Date.now();
        const times = readTimes(throttle, now);
        if (times.length < throttle.limit) {
            writeFileSync(throttle.file, JSON.stringify([...times, now]));
            return;
        }
        await new Promise((done) => setTimeout(done, Math.min(...times) + THROTTLE_WINDOW_MS - now + 1_000));
    }
}

/** Waits for a free slot of the login throttle, then counts one attempt. */
function takeLoginSlot(): Promise<void> {
    return takeSlot(LOGIN_THROTTLE);
}

/** Fills the login form that is on screen (and waits for a free slot of the login throttle first). */
export async function submitLogin(page: Page, player: Player): Promise<void> {
    await takeLoginSlot();
    await page.getByLabel('Email').fill(player.email);
    await page.getByLabel('Password', { exact: true }).fill(player.password);
    await page.getByRole('button', { name: 'Log in' }).click();
}

/** Opens /login and fills the form. */
export async function login(page: Page, player: Player): Promise<void> {
    await page.goto('/login');
    await submitLogin(page, player);
}

/** The Account page (/account) has the Log out button. */
export async function logout(page: Page): Promise<void> {
    await page.goto('/account');
    await page.getByRole('button', { name: 'Log out', exact: true }).click();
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

/** The longest pack word the letters make: the server's computer word is this one or a longer one of the catalogue. */
export function bestWord(letters: string[]): string {
    let best = '';
    for (const word of DATA.words) {
        if (word.length > best.length && canMake(word, letters)) best = word;
    }
    return best;
}

/**
 * The computer's word of a finished Longest Word round on these letters. It is the longest word of the lexicon: the
 * pack's best word, which wins a tie, or a longer name derived from the catalogue that the board makes.
 */
export async function expectComputerWord(page: Page, letters: string[]): Promise<void> {
    const pack = bestWord(letters);
    const shown = page.getByTestId('computer-word');
    await expect(shown).toHaveText(/^[A-Z]{7,12}$/);
    const word = ((await shown.textContent()) ?? '').trim();
    if (word.length <= pack.length) {
        expect(word, `the computer's word on ${letters.join('')}`).toBe(pack);
    } else {
        expect(canMake(word, letters), `the board ${letters.join('')} makes the computer's word ${word}`).toBe(true);
    }
}

/** The word uses only letters on the board, each at most as often as it is there. */
export function canMake(word: string, letters: string[]): boolean {
    const left = [...letters];
    for (const ch of word) {
        const i = left.indexOf(ch);
        if (i < 0) return false;
        left.splice(i, 1);
    }
    return true;
}

/**
 * All the board's letters in alphabetical order: board letters that form no word, of the pack or derived from the
 * catalogue (Longest Word's "Not in the football list"). Shorter picks can be a name: dozens of two-letter ones are.
 */
export function nonWord(letters: string[]): string {
    return [...letters].sort().join('');
}

function escapeRegExp(text: string): string {
    return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

export function exact(text: string): RegExp {
    return new RegExp(`^\\s*${escapeRegExp(text)}\\s*$`);
}

/** A score "total / max", whatever the whitespace around the slash ("0/ 190", "0 / 190"). */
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

/** The stand-in for the Reverb server of a stubbed page (see `fakeRealtime`). */
export interface FakeRealtime {
    /** Waits until the page has subscribed to its private channel, then sends the event over the fake socket. */
    push(event: string, data: object): Promise<void>;
    /** Closes the open fake socket from the server side (Pusher code 4200: reconnect at once); the client reconnects. */
    drop(): void;
    /** How many fake sockets the page has opened so far (the first connection and each reconnect). */
    opened(): number;
    /** From now on the fake server leaves a subscription unanswered (no `subscription_succeeded`) until `release()`. Call before the page loads. */
    hold(): void;
    /** Answers the subscriptions held back, and every later one at once. */
    release(): void;
    /** Sends `subscription_succeeded` again for the subscribed channel (what a re-subscription after a drop does). */
    resubscribe(): void;
}

const fakes = new WeakMap<Page, Promise<FakeRealtime>>();

/**
 * Replaces the websocket of a page with a fake Pusher server, so a stubbed page reaches no Reverb: the page gets a
 * `reverb-key` meta (when the server wrote none), `/broadcasting/auth` signs anything, and the socket to `/app/`
 * answers the Pusher protocol (connection established, subscriptions, pings). Once per page; later calls return the
 * same handle.
 */
export function fakeRealtime(page: Page): Promise<FakeRealtime> {
    const known = fakes.get(page);
    if (known) return known;
    const made = (async (): Promise<FakeRealtime> => {
        const sockets: WebSocketRoute[] = [];
        const subscribed = new Map<WebSocketRoute, string>();
        const held: { ws: WebSocketRoute; channel: string }[] = [];
        let holding = false;
        let opened = 0;
        const succeed = (ws: WebSocketRoute, channel: string): void => {
            subscribed.set(ws, channel);
            ws.send(JSON.stringify({ event: 'pusher_internal:subscription_succeeded', channel, data: '{}' }));
        };
        await page.addInitScript(() => {
            const add = (): boolean => {
                if (!document.head) return false;
                if (!document.querySelector('meta[name="reverb-key"]')) {
                    const meta = document.createElement('meta');
                    meta.name = 'reverb-key';
                    meta.content = 'stub-key';
                    document.head.append(meta);
                }
                return true;
            };
            if (add()) return;
            const watcher = new MutationObserver(() => add() && watcher.disconnect());
            watcher.observe(document, { childList: true, subtree: true });
        });
        await page.route('**/broadcasting/auth', (route) => route.fulfill({ json: { auth: 'stub:stub' } }));
        await page.routeWebSocket(/\/app\//, (ws) => {
            opened++;
            sockets.push(ws);
            ws.onClose(() => {
                sockets.splice(sockets.indexOf(ws), 1);
                subscribed.delete(ws);
                for (let i = held.length - 1; i >= 0; i--) if (held[i].ws === ws) held.splice(i, 1);
            });
            ws.send(
                JSON.stringify({
                    event: 'pusher:connection_established',
                    data: JSON.stringify({ socket_id: `1234.${opened}`, activity_timeout: 120 }),
                }),
            );
            ws.onMessage((raw) => {
                const message = JSON.parse(String(raw)) as { event: string; data?: { channel?: string } };
                if (message.event === 'pusher:subscribe' && message.data?.channel) {
                    const channel = message.data.channel;
                    if (holding) held.push({ ws, channel });
                    else succeed(ws, channel);
                } else if (message.event === 'pusher:ping') {
                    ws.send(JSON.stringify({ event: 'pusher:pong', data: '{}' }));
                }
            });
        });
        return {
            push: async (event, data) => {
                await expect.poll(() => subscribed.size, { message: 'the page subscribed to its private channel' }).toBeGreaterThan(0);
                for (const [ws, channel] of subscribed) ws.send(JSON.stringify({ event, channel, data: JSON.stringify(data) }));
            },
            drop: () => {
                for (const ws of [...sockets]) void ws.close({ code: 4200, reason: 'reconnect' });
            },
            opened: () => opened,
            hold: () => {
                holding = true;
            },
            release: () => {
                holding = false;
                for (const { ws, channel } of held.splice(0)) succeed(ws, channel);
            },
            resubscribe: () => {
                for (const [ws, channel] of subscribed) succeed(ws, channel);
            },
        };
    })();
    fakes.set(page, made);
    return made;
}

/**
 * POST /api/realtime/ping as the page's player: the call the Account page's "Test" button makes, sent from the page
 * (its cookies, its Origin, the XSRF header from its cookie). Resolves with the status.
 */
export function ping(page: Page): Promise<number> {
    return page.evaluate(async () => {
        const token = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
        const response = await fetch('/api/realtime/ping', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': token },
        });
        return response.status;
    });
}

/**
 * Stubs every /api/** call with `stubs`, read at request time (a test may change an entry later). `/api/auth/me`
 * answers the signed-in fixture unless `stubs` has it, and the two notification calls answer the empty list
 * (fixtures/notifications-empty.json), so a stubbed page shows no badge, and `GET /api/versus/current` answers no
 * invite and no battle (fixtures/versus-idle.json, `now` the browser's clock). The page's websocket is the fake one of
 * `fakeRealtime`. Any other call answers 500 and is listed in the returned array, so a page that fetches without the
 * test knowing fails.
 */
export async function stubApi(page: Page, stubs: Stubs = {}): Promise<string[]> {
    const unexpected: string[] = [];
    await fakeRealtime(page);
    await page.route('**/api/**', async (route) => {
        const request = route.request();
        const path = new URL(request.url()).pathname;
        const key = `${request.method()} ${path}`;
        let stub = stubs[key];
        if (stub === undefined && key === 'GET /api/auth/me') stub = { json: fixture('me.json') };
        if (stub === undefined && ['GET /api/notifications', 'POST /api/notifications/read'].includes(key)) {
            stub = { json: fixture('notifications-empty.json') };
        }
        // The shell reads the open invite and the battle in progress on every signed-in page: none, by default.
        if (stub === undefined && key === 'GET /api/versus/current') {
            stub = { json: { ...fixture<object>('versus-idle.json'), now: Date.now() } };
        }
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
 * read it, the Quickfire pages of the Games tab (finished single plays, none in progress), and Friends (two friends,
 * one incoming and one outgoing request, a badge count of 0). `extra` adds or replaces entries.
 */
export function signedInStubs(extra: Stubs = {}): Stubs {
    return {
        'GET /api/games/current': { json: fixture('current-game.json') },
        'GET /api/me/games': myGamesPages,
        'GET /api/me/stats': { json: fixture('me-stats.json') },
        'GET /api/leaderboard': { json: fixture('leaderboard.json') },
        'GET /api/single-games/quickfire': { json: fixture('single-game-stats.json') },
        'GET /api/single-games/quickfire/leaderboard': { json: fixture('single-leaderboard.json') },
        'GET /api/single-games/quickfire/current': { status: 404, json: fixture('no-game.json') },
        'GET /api/account/google': { json: { linked: false } },
        // The shell reads the incoming friend-request count on every signed-in page (the nav's Friends badge).
        'GET /api/friends/requests/count': { json: { incoming: 0 } },
        'GET /api/friends': { json: fixture('friends.json') },
        'GET /api/friends/requests': { json: fixture('friend-requests.json') },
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

/** Longest Word: stops the letters, locks in the longest pack word and returns its points (2 a letter). */
export async function playLongestWord(page: Page): Promise<number> {
    const word = bestWord(await boardLetters(page));
    expect(word.length).toBeGreaterThanOrEqual(7);
    await page.getByLabel('Your word').fill(word);
    await page.getByRole('button', { name: 'Lock in' }).click();
    await expect(status(page)).toHaveText(`+${word.length * 2} points`);
    return word.length * 2;
}

/** Quickfire: the seeded question on screen (matched by its text). */
export async function quickfireQuestion(page: Page): Promise<Content['quickfire'][number]> {
    const text = ((await page.getByTestId('question').getByTestId('question-text').textContent()) ?? '').trim();
    const q = DATA.quickfire.find((x) => x.question === text);
    expect(q, `Quickfire question "${text}"`).toBeTruthy();
    return q!;
}

/** Quickfire: the answer button with this text. */
export function quickfireOption(page: Page, text: string) {
    return page.getByTestId('options').getByRole('button', { name: text, exact: true });
}

/** Step by Step: the seeded puzzle on screen, matched by its first clue (no two puzzles share one). */
export async function stepPuzzle(page: Page): Promise<StepPuzzle> {
    const first = (await page.getByTestId('clue').first().textContent())?.trim();
    const puzzle = DATA.steps.find((p) => p.steps[0] === first);
    expect(puzzle, `Step by Step puzzle starting "${first}"`).toBeTruthy();
    return puzzle!;
}

/**
 * A spelling of the answer the server takes as a guess: the answer itself, or, when it has more words than a guess may
 * have (AnswerMatcher::isName takes at most 4, as some stadiums' full names), the first extra alias that has not.
 */
export function stepGuess(puzzle: StepPuzzle): string {
    const found = [puzzle.answer, ...puzzle.aliases].find((s) => norm(s).split(' ').length <= 4);
    if (found === undefined) throw new Error(`Step by Step "${puzzle.key}": no spelling of "${puzzle.answer}" has 4 words or fewer`);
    return found;
}

let entityNames: Map<string, string> | undefined;

/** Names by QID as the server stores them: the pack's for a pack entity, else the catalogue snapshot's (no people). */
function storedNames(): Map<string, string> {
    if (entityNames === undefined) {
        const snapshot = ['nations', 'national_teams', 'competitions', 'clubs', 'stadiums'].flatMap((file) =>
            readFileSync(fileURLToPath(new URL(`../database/catalogue/${file}.jsonl`, import.meta.url)), 'utf8')
                .split('\n')
                .filter((line) => line !== '')
                .map((line) => JSON.parse(line) as PackEntity),
        );
        entityNames = new Map([...snapshot, ...readPack<PackEntity>('entities')].map((e) => [e.qid, e.name]));
    }
    return entityNames;
}

/** Step by Step: the names of the entities a puzzle is tagged with, its answer among them. */
export function stepTagNames(puzzle: StepPuzzle): string[] {
    return puzzle.tags.map((qid) => {
        if (qid === puzzle.entity) return puzzle.answer;
        const found = storedNames().get(qid);
        if (found === undefined) throw new Error(`Step by Step "${puzzle.key}": no name for the tag ${qid}`);
        return found;
    });
}

/** The titles a Connections board can carry (App\Enums\PuzzleCategory): one per category, a winners one per competition. */
export const CONNECTIONS_TITLES: readonly RegExp[] = [
    ...[
        'Match the stadium to its club',
        'Match the club to its city',
        'Match the club to the year it was founded',
        'Match the player to his country',
        'Match the player to his current club',
    ].map(exact),
    /^Match the .+ winner to the (season|year)$/,
];

/** GET /api/dev/connections (local only): the Connections pairs of the caller's newest plays, newest first. */
interface DevConnections {
    data: { game_id: number; title: string; pairs: [string, string][] }[];
}

/**
 * Connections: the puzzle on screen. A round gets any puzzle of the pool (the pack's and the ones generated from the
 * catalogue), so its pairs come from the local-only dev read: the player's newest play with the title and the left
 * items on the board.
 */
export async function connectionsSet(page: Page): Promise<Content['connections'][number]> {
    const lefts = page.getByTestId('connections-left').locator('.cn-text');
    await expect(lefts.first()).toBeVisible();
    const title = ((await page.getByTestId('connections-title').textContent()) ?? '').trim();
    const shown = JSON.stringify((await lefts.allTextContents()).map((t) => t.trim()).sort());
    const answer = await apiCall<DevConnections>(page, 'GET', '/dev/connections');
    expect(answer.status, 'GET /api/dev/connections').toBe(200);
    const set = answer.json.data.find((s) => s.title === title && JSON.stringify(s.pairs.map(([left]) => left).sort()) === shown);
    expect(set, `Connections set "${title}" with the left items ${shown}`).toBeTruthy();
    return { key: `game-${set!.game_id}`, title: set!.title, pairs: set!.pairs };
}

/** Connections: links one pair, the item on the left, then its match on the right. */
export async function link(page: Page, left: string, right: string): Promise<void> {
    const item = (side: 'left' | 'right', text: string) =>
        page.getByTestId(`connections-${side}`).getByRole('button').filter({ has: page.getByText(text, { exact: true }) });
    await item('left', left).click();
    await item('right', right).click();
}

/** Connections: links every pair of the puzzle on screen and returns the points (2 a link). */
export async function playConnections(page: Page): Promise<number> {
    const set = await connectionsSet(page);
    for (const [k, [left, right]] of set.pairs.entries()) {
        await link(page, left, right);
        await expect(page.getByTestId('connections-left').getByTestId('connections-linked')).toHaveCount(k + 1);
    }
    const points = set.pairs.length * 2;
    await expect(status(page)).toHaveText(`+${points} points`);
    return points;
}

/**
 * Quickfire: answers all 10 questions; `pick` gives the option index to press, or null to skip. Returns the texts of the
 * questions in the order they were asked.
 */
export async function playQuickfire(page: Page, pick: (q: Content['quickfire'][number]) => number | null): Promise<string[]> {
    const asked: string[] = [];
    for (let i = 0; i < 10; i++) {
        const box = page.getByTestId('question');
        await expect(box.getByTestId('question-number')).toHaveText(`Question ${i + 1} of 10`, { timeout: 15_000 });
        const q = await quickfireQuestion(page);
        asked.push(q.question);
        const option = pick(q);
        if (option === null) {
            await page.getByRole('button', { name: 'Skip' }).click();
        } else {
            await quickfireOption(page, q.options[option]).click();
        }
        await expect(page.getByText(`The answer is ${q.options[q.answer]}.`)).toBeVisible();
    }
    return asked;
}

/** Step by Step: guesses the answer on the first step (20 points). */
export async function playSteps(page: Page): Promise<number> {
    const steps = await stepPuzzle(page);
    await page.getByLabel('Your guess').fill(stepGuess(steps));
    await page.getByRole('button', { name: 'Guess' }).click();
    await expect(status(page)).toHaveText('+20 points');
    await expect(page.getByTestId('steps-answer')).toHaveText(steps.answer);
    return 20;
}

/** Associations: opens field A1 and returns the seeded puzzle on screen (matched by that clue). */
export async function associationsPuzzle(page: Page): Promise<Content['associations'][number]> {
    const closed = page.getByRole('button', { name: 'Open field A1' });
    await closed.click();
    // field-A1 is the closed button until the server answers, then the open field.
    await expect(closed).toHaveCount(0);
    const text = (await page.getByTestId('field-A1').textContent())?.trim();
    const puzzle = DATA.associations.find((p) => p.columns[0].clues[0] === text);
    expect(puzzle, `Associations puzzle with A1 "${text}"`).toBeTruthy();
    return puzzle!;
}

/** Associations: guesses a column (A to D) or the final answer (F). */
export async function guessAssociation(page: Page, target: 'A' | 'B' | 'C' | 'D' | 'F', guess: string): Promise<void> {
    await page.getByRole('button', target === 'F' ? { name: 'Final answer' } : { name: `Guess column ${target}` }).click();
    await page.getByLabel(target === 'F' ? 'Final answer: what links all four?' : `Column ${target}`, { exact: true }).fill(guess);
    await page.getByRole('button', { name: 'Guess', exact: true }).click();
}

/** Associations: one field, column A, then the final (5 + 10 + 3 x 5 = 30 points). */
export async function playAssociations(page: Page): Promise<number> {
    const assoc = await associationsPuzzle(page);
    await guessAssociation(page, 'A', assoc.columns[0].typed);
    await expect(page.getByText(`Right, it’s ${assoc.columns[0].answer}! +5.`)).toBeVisible();
    await guessAssociation(page, 'F', assoc.final);
    await expect(status(page)).toHaveText('Solved, 30 points');
    return 30;
}

/**
 * Plays a whole game from the match page (after `kickOff`) with every answer right, opens Full Time and returns the
 * total (as game.spec.ts's perfect game: Longest Word's best word, 16, 100, 20 and 30).
 */
export async function playPerfectGame(page: Page): Promise<number> {
    const longest = await playLongestWord(page);

    await page.getByRole('button', { name: 'Next: Connections' }).click();
    const connections = await playConnections(page);

    await page.getByRole('button', { name: 'Next: Quickfire' }).click();
    await playQuickfire(page, (q) => q.answer);
    await expect(status(page)).toHaveText('100 points', { timeout: 15_000 });
    await expect(page.getByText('10 of 10 right.')).toBeVisible();

    await page.getByRole('button', { name: 'Next: Step by Step' }).click();
    await playSteps(page);

    await page.getByRole('button', { name: 'Next: Associations' }).click();
    const assoc = await associationsPuzzle(page);
    await guessAssociation(page, 'A', assoc.columns[0].typed);
    await expect(page.getByText(`Right, it’s ${assoc.columns[0].answer}! +5.`)).toBeVisible();
    await guessAssociation(page, 'F', assoc.final);
    await expect(status(page)).toHaveText('Solved, 30 points');

    const total = longest + connections + 100 + 20 + 30;
    await page.getByRole('button', { name: 'See your result' }).click();
    await expect(page.getByTestId('final-score')).toHaveText(outOf(total, 190));
    return total;
}

/** The five games by their title (stores/game.ts GAMES) and their API round key. */
export const GAME_KEYS = {
    'Longest Word': 'longest_word',
    Connections: 'connections',
    Quickfire: 'quickfire',
    'Step by Step': 'steps',
    Associations: 'associations',
} as const;

export type GameTitle = keyof typeof GAME_KEYS;

/** The game a single play started with (GameResource): `mode` 'single', one key in `rounds`, that round's `max`. */
export interface SingleGame {
    id: number;
    status: 'in_progress' | 'finished';
    total: number;
    max: number;
    mode: 'match' | 'single';
    rounds: Record<string, { score: number; max: number; completed: boolean }>;
}

/** The app nav's Games entry (in the page, or in `scope`). Exact: a substring match would also find "My games". */
export function gamesLink(scope: Page | Locator) {
    return scope.getByRole('link', { name: 'Games', exact: true });
}

/** An in-app navigation through the app's own router (no link on the page leads there): `$router.push(path)`. */
export async function routerPush(page: Page, path: string): Promise<void> {
    await page.evaluate(async (to) => {
        const host = document.querySelector('#app') as unknown as {
            __vue_app__: { config: { globalProperties: { $router: { push: (to: string) => Promise<unknown> } } } };
        };
        await host.__vue_app__.config.globalProperties.$router.push(to);
    }, path);
}

/** The Games page's link that starts (or continues) a single play of the game with this key. */
export function singlePlayLink(page: Page, key: string) {
    return page.getByRole('link').and(page.locator(`[href="/games/${key}/play"]`));
}

/** A single play's page (/games/<key>/play) shows its one round (a round's status or the final score, no error box). */
export async function expectSingleLoaded(page: Page, title: GameTitle): Promise<void> {
    await expect(page).toHaveURL(new RegExp(`/games/${GAME_KEYS[title]}/play$`));
    await expect(currentRound(page, title)).toBeVisible();
    await expect(page.getByTestId('status-head').or(page.getByTestId('final-score')).first()).toBeVisible();
    await expect(page.getByText('Something went wrong')).toHaveCount(0);
    await expect(page.getByTestId('loading')).toHaveCount(0);
}

/**
 * Starts a single play of one game from a page with the app nav: the Games entry, then the game's Play link, and
 * waits for the board. Returns the game the API answered (POST /api/single-games, or GET …/current when one of that
 * game is in progress already).
 */
export async function startSingle(page: Page, title: GameTitle): Promise<SingleGame> {
    const key = GAME_KEYS[title];
    await gamesLink(page).click();
    await expect(page).toHaveURL(/\/games$/);
    const opened = page.waitForResponse((r) => {
        const path = new URL(r.url()).pathname;
        const method = r.request().method();
        if (method === 'POST' && path === '/api/single-games') return r.status() === 201;
        return method === 'GET' && path === `/api/single-games/${key}/current` && r.status() === 200;
    });
    await singlePlayLink(page, key).click();
    const game = (await (await opened).json()) as SingleGame;
    expect(game.mode, 'the play the API started').toBe('single');
    expect(Object.keys(game.rounds), 'the rounds of a single play').toEqual([key]);
    await expectSingleLoaded(page, title);
    return game;
}

/**
 * A Google account as the stubbed consent page hands it to the app. The server's E2eGoogleProvider (local only) reads
 * it from the callback's `code` (`e2e:<base64url JSON>`) instead of calling Google; it takes only emails on E2E_DOMAIN
 * and a `sub` that starts with GOOGLE_SUB_PREFIX, and hands any other code to Google.
 */
export interface GoogleProfile {
    /** Starts with GOOGLE_SUB_PREFIX ("e2e-"), else the server sends the code to Google and the sign-in fails. */
    sub: string;
    email: string;
    email_verified: boolean;
    name: string;
}

/** The prefix of every stubbed Google `sub` (E2eGoogleProvider::SUB_PREFIX). */
export const GOOGLE_SUB_PREFIX = 'e2e-';

/** A new Google account on E2E_DOMAIN with a verified email and a fresh `sub` (GOOGLE_SUB_PREFIX first). */
export function newGoogleProfile(overrides: Partial<GoogleProfile> = {}): GoogleProfile {
    const player = newPlayer();
    return {
        sub: `${GOOGLE_SUB_PREFIX}sub-${player.email.slice(4, -(E2E_DOMAIN.length + 1))}`,
        email: player.email,
        email_verified: true,
        name: player.name,
        ...overrides,
    };
}

/** What the stubbed Google saw: every redirect the app sent to Google (the 302 Location of /auth/google/redirect). */
export interface GoogleStub {
    redirects: URL[];
}

/** How the stubbed consent page answers: `state` null drops it from the callback, a string replaces it. */
export interface GoogleStubOptions {
    state?: string | null;
}

function escapeHtml(text: string): string {
    return text.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

/**
 * Stubs Google for this page, so no request reaches Google. Chromium calls a route only for the first URL of a
 * redirect chain, so the app's redirect to Google is taken apart:
 * 1. GET /auth/google/redirect goes to the app with `route.fetch({ maxRedirects: 0 })` (the session cookie with the
 *    OAuth `state` lands in the context's cookies), its 302 Location is recorded, and the page gets a meta refresh to
 *    that Location;
 * 2. https://accounts.google.com/** answers a consent page with a "Continue" link to the Location's `redirect_uri`
 *    with `code=e2e:<base64url JSON profile>` and the Location's `state`, and a "Cancel" link with
 *    `error=access_denied`. `options.state` drops or replaces the state.
 * 3. The app's callback runs for real: the state check, then E2eGoogleProvider decodes the profile.
 * A redirect that is not a 302 (404 with the Google keys unset) reaches the page as it is. Each redirect waits for a
 * free slot of the Google throttle first (GOOGLE_THROTTLE), so answerGoogle allows for that wait.
 */
export async function stubGoogle(page: Page, profile: GoogleProfile, options: GoogleStubOptions = {}): Promise<GoogleStub> {
    const stub: GoogleStub = { redirects: [] };
    await page.route(
        (url) => url.pathname === '/auth/google/redirect',
        async (route) => {
            await takeSlot(GOOGLE_THROTTLE);
            const response = await route.fetch({ maxRedirects: 0 });
            const location = response.headers()['location'];
            if (response.status() !== 302 || !location) {
                await route.fulfill({ response });
                return;
            }
            stub.redirects.push(new URL(location));
            await route.fulfill({
                status: 200,
                contentType: 'text/html',
                body: `<!doctype html><meta http-equiv="refresh" content="0;url=${escapeHtml(location)}"><title>Redirecting to Google</title>`,
            });
        },
    );
    await page.route('https://accounts.google.com/**', async (route) => {
        const asked = new URL(route.request().url());
        const callback = asked.searchParams.get('redirect_uri') ?? '';
        const state = options.state === undefined ? asked.searchParams.get('state') : options.state;
        const withState = (params: Record<string, string>): string => {
            const query = new URLSearchParams(params);
            if (state !== null) query.set('state', state);
            return `${callback}?${query.toString()}`;
        };
        const code = `e2e:${Buffer.from(JSON.stringify(profile)).toString('base64url')}`;
        await route.fulfill({
            status: 200,
            contentType: 'text/html',
            body: `<!doctype html><title>Sign in with Google</title><h1>Sign in with Google</h1><p>${escapeHtml(profile.email)}</p>
<p><a href="${escapeHtml(withState({ code }))}">Continue</a></p>
<p><a href="${escapeHtml(withState({ error: 'access_denied' }))}">Cancel</a></p>`,
        });
    });
    return stub;
}

/** On the stubbed consent page (stubGoogle): "Continue" or "Cancel". */
export async function answerGoogle(page: Page, answer: 'Continue' | 'Cancel' = 'Continue'): Promise<void> {
    // Up to a minute and a bit: the redirect may wait for a slot of the Google throttle.
    await expect(page).toHaveURL(/^https:\/\/accounts\.google\.com\//, { timeout: THROTTLE_WINDOW_MS + 15_000 });
    await expect(page.getByRole('heading', { name: 'Sign in with Google' })).toBeVisible();
    await page.getByRole('link', { name: answer, exact: true }).click();
}

/** Signs in with the stubbed Google from /login and waits for Home (a new account has no game). */
export async function googleSignIn(page: Page, profile: GoogleProfile): Promise<void> {
    await stubGoogle(page, profile);
    await page.goto('/login');
    await page.getByRole('link', { name: 'Continue with Google' }).click();
    await answerGoogle(page);
    await expectHomeWithoutGame(page);
}

/**
 * The app's pages as with the Google keys unset, for the browser only: on every page the `google-enabled` meta reads 0
 * before the app's module runs (readyState "interactive" comes after the parse and before deferred and module
 * scripts). The server keeps its keys; /auth/google/* still answers (stubGoogle's). The documents are not fulfilled
 * through page.route: Chrome treats a fulfilled document as outside the local network and blocks its websocket to
 * localhost (net::ERR_BLOCKED_BY_LOCAL_NETWORK_ACCESS_CHECKS).
 */
export async function withoutGoogle(page: Page): Promise<void> {
    await page.addInitScript(() => {
        document.addEventListener('readystatechange', () => {
            if (document.readyState !== 'interactive') return;
            document.querySelector('meta[name="google-enabled"]')?.setAttribute('content', '0');
        });
    });
}

/** The app nav's Friends link. Its accessible name starts with "Friends" ("Friends, 3 pending requests" with a badge). */
export function friendsLink(page: Page) {
    return page.getByTestId('app-nav').getByRole('link', { name: /^Friends\b/ });
}

/** The Friends link's badge with the incoming request count (none when there is no pending request). */
export function friendsBadge(page: Page) {
    return page.getByTestId('app-nav').getByTestId('friends-badge');
}

/** Opens a sub tab of the Friends page ("Friends" or "Requests") and waits until it is the selected one. */
export async function openFriendsTab(page: Page, name: 'Friends' | 'Requests'): Promise<void> {
    const tab = page.getByRole('tab', { name, exact: true });
    await tab.click();
    await expect(tab).toHaveAttribute('aria-selected', 'true');
}

/**
 * Sends a friend request from the Requests tab of the Friends page (opened through the nav when the page is elsewhere)
 * to `target` (an email or a player id) and returns the API's answer (201 a new request, 200 one accepted, 422 refused).
 */
export async function sendFriendRequest(page: Page, target: string | number): Promise<Response> {
    if (!/\/friends$/.test(new URL(page.url()).pathname)) {
        await friendsLink(page).click();
        await expect(page).toHaveURL(/\/friends$/);
    }
    await openFriendsTab(page, 'Requests');
    await page.getByLabel('Email or player id').fill(String(target));
    const answered = page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname === '/api/friends/requests');
    await page.getByRole('button', { name: 'Send request' }).click();
    return answered;
}

/** The player id of the signed-in player on `page` (GET /api/auth/me with the page's session; Sanctum wants a Referer). */
export async function playerId(page: Page): Promise<number> {
    const answer = await page.request.get('/api/auth/me', { headers: { Accept: 'application/json', Referer: page.url() } });
    expect(answer.status(), 'GET /api/auth/me').toBe(200);
    return ((await answer.json()) as { user: { id: number } }).user.id;
}

// --- versus (issue #39) ----------------------------------------------------------------------------------------

/** A player of a battle: the page, the account and the player id. */
export interface Contender {
    page: Page;
    player: Player;
    id: number;
}

/** The websockets of a page: when each was opened (ms, this machine's clock) and whether it has joined the player's private channel. */
const liveSockets = new WeakMap<Page, Map<WebSocket, { at: number; joined: boolean }>>();

/**
 * Follows the websockets of the page: a socket counts as online once the server has confirmed the subscription to
 * `private-users.<id>` (Reverb then lists the player's channel as occupied, which is what a challenge checks). Call it
 * before the page loads; once per page.
 */
export function watchLive(page: Page): void {
    if (liveSockets.has(page)) return;
    const sockets = new Map<WebSocket, { at: number; joined: boolean }>();
    liveSockets.set(page, sockets);
    page.on('websocket', (ws) => {
        const mine = { at: Date.now(), joined: false };
        sockets.set(ws, mine);
        ws.on('framereceived', (frame) => {
            const text = typeof frame.payload === 'string' ? frame.payload : frame.payload.toString();
            if (text.includes('subscription_succeeded') && text.includes('private-users.')) mine.joined = true;
        });
    });
}

/**
 * True while a websocket of the page's current document is open and has joined the player's private channel. A page
 * that loads another document drops its sockets without a close event, so a socket opened before the document's own
 * start (`performance.timeOrigin`) does not count.
 */
async function joined(page: Page): Promise<boolean> {
    const sockets = liveSockets.get(page);
    if (!sockets) throw new Error('watchLive(page) was not called before the page loaded');
    const origin = await page.evaluate(() => performance.timeOrigin).catch(() => Number.POSITIVE_INFINITY);
    return [...sockets].some(([ws, s]) => s.joined && !ws.isClosed() && s.at >= origin);
}

/** Waits until the page's player is on the realtime channel (a challenge to them is then not "offline"). */
export async function expectOnline(page: Page): Promise<void> {
    await expect.poll(() => joined(page), { message: 'the page joined its private channel' }).toBe(true);
}

/** Waits until no websocket of the page's document is on the player's channel (a logout, a page that left). */
export async function expectOffline(page: Page): Promise<void> {
    await expect.poll(() => joined(page), { message: 'the page left its private channel' }).toBe(false);
}

/** Registers a new player on `page` and waits for the realtime channel; the page must be new (nothing loaded yet). */
export async function registerOnline(page: Page): Promise<{ player: Player; id: number }> {
    watchLive(page);
    const player = await register(page);
    await expectOnline(page);
    return { player, id: await playerId(page) };
}

// --- the bell's ring (issue #50) -------------------------------------------------------------------------------

/**
 * Records every oscillator the page creates (`BaseAudioContext.prototype.createOscillator`) in `window.__oscillators`.
 * fx/sound.ts `play()` sets `frequency.value` right after creating a node, so the frequency is read later. A context
 * that is still suspended (no gesture yet) creates nodes too, so every played sound counts. No test hook in the
 * bundle: this spies on the Web Audio calls themselves. Call before the page loads.
 */
export async function recordOscillators(page: Page): Promise<void> {
    await page.addInitScript(() => {
        const w = window as unknown as { __oscillators: OscillatorNode[]; BaseAudioContext?: typeof BaseAudioContext };
        w.__oscillators = [];
        const Base = w.BaseAudioContext;
        if (!Base) return;
        const create = Base.prototype.createOscillator;
        Base.prototype.createOscillator = function (this: BaseAudioContext): OscillatorNode {
            const node = create.call(this);
            w.__oscillators.push(node);
            return node;
        };
    });
}

/** The first note of the chime, fx/sound.ts `SOUNDS.chime` (1319 Hz, then 1760 Hz); no other sound uses it. */
const CHIME_HZ = 1319;

/** How many chimes the page has played: its oscillators at the chime's first note (needs `recordOscillators`). */
export function chimes(page: Page): Promise<number> {
    return page.evaluate(
        (hz) => (window as unknown as { __oscillators: OscillatorNode[] }).__oscillators.filter((o) => Math.round(o.frequency.value) === hz).length,
        CHIME_HZ,
    );
}

/** Turns the Sound setting on (`footy-sound`, stores/settings.ts) before the page's scripts run, on every load. */
export async function soundOn(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('footy-sound', 'true'));
}

/**
 * Records, every frame from the first paint on, the computed `transform` of the bell's icon (`bell-ring`, the first
 * bell on the page) into `window.__bellTransforms` (the distinct values). Call before the page loads.
 */
export async function watchBellMotion(page: Page): Promise<void> {
    await page.addInitScript(() => {
        const seen = new Set<string>();
        (window as unknown as { __bellTransforms: Set<string> }).__bellTransforms = seen;
        const sample = (): void => {
            const icon = document.querySelector('[data-testid="bell-ring"]');
            if (icon) seen.add(getComputedStyle(icon).transform);
            requestAnimationFrame(sample);
        };
        requestAnimationFrame(sample);
    });
}

/** Whether the bell's icon has moved since the page loaded: a recorded transform other than none or the identity. */
export function bellMoved(page: Page): Promise<boolean> {
    return page.evaluate(() =>
        [...(window as unknown as { __bellTransforms: Set<string> }).__bellTransforms].some((t) => t !== 'none' && t !== 'matrix(1, 0, 0, 1, 0, 0)'),
    );
}

export interface ApiAnswer<T = Record<string, unknown>> {
    status: number;
    json: T;
}

const APP_URL = process.env.E2E_BASE_URL ?? 'https://local-footy-knowledge.com';

/**
 * A call to the API as the page's player (its cookies, the XSRF header from its cookie, a Referer for Sanctum), made
 * from the test, so it works while the page shows `about:blank` and the problems check never sees its answer.
 */
export async function apiCall<T = Record<string, unknown>>(page: Page, method: 'GET' | 'POST', path: string, data?: object): Promise<ApiAnswer<T>> {
    const token = decodeURIComponent((await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '');
    const answer = await page.request.fetch(`/api${path}`, {
        method,
        data,
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': token, Referer: `${APP_URL}/`, Origin: APP_URL },
    });
    const text = await answer.text();
    return { status: answer.status(), json: (text ? JSON.parse(text) : {}) as T };
}

/** One side of a battle as the API answers it. */
export interface DuelSideState {
    id: number;
    name: string;
    total: number;
    finished: boolean;
    away_until_ms: number | null;
    rounds: Record<string, { score: number; max: number; completed: boolean }>;
}

/** A battle as GET /api/versus/duels/{id} answers it, seen from the page's player. */
export interface DuelAnswer {
    id: number;
    game_id: number;
    status: 'active' | 'finished';
    finish_deadline_at_ms: number | null;
    me: DuelSideState;
    opponent: DuelSideState;
    result: { outcome: string; reason: string; winner_id: number | null; forfeited_by: number | null } | null;
    now: number;
}

/**
 * Makes `a` and `b` friends through the API, sent from the test (no page navigates): `a` sends a request to `b`'s
 * player id (201), `b` accepts it (200).
 */
export async function befriend(a: Contender, b: Contender): Promise<void> {
    const sent = await apiCall<{ request: { id: number } }>(a.page, 'POST', '/friends/requests', { user_id: b.id });
    expect(sent.status, `friend request from ${a.player.name} to ${b.player.name}`).toBe(201);
    const accepted = await apiCall(b.page, 'POST', `/friends/requests/${sent.json.request.id}/accept`);
    expect(accepted.status, `${b.player.name} accepts the request of ${a.player.name}`).toBe(200);
}

/** The battle with this id as the page's player may read it. */
export async function duelState(page: Page, duelId: number): Promise<DuelAnswer> {
    const answer = await apiCall<DuelAnswer>(page, 'GET', `/versus/duels/${duelId}`);
    expect(answer.status, `GET /api/versus/duels/${duelId}`).toBe(200);
    return answer.json;
}

/**
 * Fires a timer of a battle now (the local dev hook POST /api/dev/versus/duels/{id}/expire): `finish` the 2 minute
 * deadline, `away` a disconnected player's 30 seconds (`userId` picks the player). The hook answers 409 until the timer
 * is set (the server notices a drop a few seconds late), so it is asked again until it is not 409. Resolves with the
 * battle as the hook answers it.
 */
export async function devExpire(page: Page, duelId: number, timer: 'finish' | 'away', userId?: number): Promise<DuelAnswer> {
    let last: ApiAnswer<DuelAnswer> | null = null;
    await expect
        .poll(
            async () => {
                last = await apiCall<DuelAnswer>(page, 'POST', `/dev/versus/duels/${duelId}/expire`, userId === undefined ? { timer } : { timer, user_id: userId });
                return last.status;
            },
            { message: `the ${timer} timer of battle ${duelId} is set`, timeout: 40_000, intervals: [500, 1000] },
        )
        .not.toBe(409);
    expect((last as ApiAnswer<DuelAnswer> | null)?.status, `POST /api/dev/versus/duels/${duelId}/expire`).toBe(200);
    return (last as unknown as ApiAnswer<DuelAnswer>).json;
}

/** The Versus page (/versus), opened through the app's router (no reload, so the realtime channel stays joined). */
export async function openVersus(page: Page): Promise<void> {
    await routerPush(page, '/versus');
    await expect(page).toHaveURL(/\/versus$/);
    await expect(page.getByRole('heading', { name: 'Versus', level: 1 })).toBeVisible();
}

/** Types `target` (an email or a player id) into the Versus page's form and sends the challenge. */
export async function sendChallenge(page: Page, target: string | number): Promise<void> {
    if (!/\/versus$/.test(new URL(page.url()).pathname)) await openVersus(page);
    await page.getByLabel('Email or player ID').fill(String(target));
    await page.getByRole('button', { name: 'Challenge', exact: true }).click();
}

/** The invite banner on screen. */
export function inviteBanner(page: Page) {
    return page.getByTestId('invite-banner');
}

/** The round tabs of a battle's rail, in play order. */
export const BATTLE_ROUNDS = ['Longest Word', 'Connections', 'Quickfire', 'Step by Step', 'Associations'] as const;

/** A battle's play page (/versus/play) shows its game: the five rounds and Full Time in the rail, no intro in the way. */
export async function expectBattleLoaded(page: Page): Promise<void> {
    await expect(page).toHaveURL(/\/versus\/play$/);
    await expect(page.getByTestId('versus-intro')).toHaveCount(0);
    // The result of the battle before (a Rematch on the same page) has made room for the new game.
    await expect(page.getByTestId('versus-result')).toHaveCount(0);
    await expectGameLoaded(page);
    await expect(page.getByTestId('opponent-bug')).toBeVisible();
}

/**
 * A challenges B by B's email from the Versus page, B accepts on the banner, and both players are in the battle at
 * /versus/play. Returns the battle's id (from the Accept answer). B must be online (`registerOnline`).
 */
export async function startBattle(a: Contender, b: Contender): Promise<number> {
    await sendChallenge(a.page, b.player.email);
    await expect(inviteBanner(a.page)).toHaveAttribute('data-variant', 'outgoing');
    await expect(inviteBanner(b.page)).toHaveAttribute('data-variant', 'incoming');
    const accepted = b.page.waitForResponse((r) => r.request().method() === 'POST' && /\/api\/versus\/invites\/\d+\/accept$/.test(new URL(r.url()).pathname));
    await b.page.getByTestId('invite-accept').click();
    const answer = await accepted;
    expect(answer.status(), 'POST /api/versus/invites/{id}/accept').toBe(201);
    const duelId = ((await answer.json()) as { duel: { id: number } }).duel.id;
    await expectBattleLoaded(a.page);
    await expectBattleLoaded(b.page);
    return duelId;
}

/** The battle's result screen: the Full Time tab shows the headline of the result. */
export function versusResult(page: Page) {
    return page.getByTestId('versus-result');
}

/**
 * Opens Full Time on a battle's page and confirms finishing the rest of the game (what a player does to end their own
 * play), unless every round is done already.
 */
export async function finishPlay(page: Page): Promise<void> {
    await page.getByRole('tab', { name: 'Full Time' }).click();
    const finish = page.getByRole('dialog').getByRole('button', { name: 'Finish game' });
    await finish.click({ timeout: 3_000 }).catch(() => undefined);
}

// --- stubbed battles (layout, visual) ----------------------------------------------------------------------------

/** The battle of fixtures/versus-current.json, as the stubbed API holds it (Sam Keeper, player 7, against Jo Striker). */
export const BATTLE = { duelId: 31, gameId: 77, me: 7, opponent: 8 } as const;

/**
 * The API of a signed-in player (signedInStubs) with a battle in progress: GET /api/versus/current,
 * /api/versus/current/game (fixtures/versus-game.json), the battle's own read and the heartbeat. `extra` adds or
 * replaces entries; a battle whose `now` is the browser's, so every countdown is relative to the page's clock.
 */
export function battleStubs(extra: Stubs = {}): Stubs {
    const current = () => fixture<{ duel: object }>('versus-current.json');
    return signedInStubs({
        'GET /api/versus/current': () => ({ json: { ...current(), now: Date.now() } }),
        'GET /api/versus/current/game': () => ({ json: { ...fixture<object>('versus-game.json'), now: Date.now() } }),
        [`GET /api/versus/duels/${BATTLE.duelId}`]: () => ({ json: { ...current().duel, now: Date.now() } }),
        'POST /api/versus/heartbeat': { json: {} },
        ...extra,
    });
}

/** A stubbed `GET /api/versus/current` that holds one pending invite (`role` is the caller's side) and no battle. */
export function inviteStub(role: 'challenger' | 'opponent', secondsLeft = 60): Stub | ((request: Request) => Stub) {
    return () => {
        const now = Date.now();
        const jo = { id: BATTLE.opponent, name: 'Jo Striker' };
        const me = { id: BATTLE.me, name: 'Sam Keeper' };
        return {
            json: {
                invite: {
                    id: 5,
                    status: 'pending',
                    role,
                    challenger: role === 'challenger' ? me : jo,
                    opponent: role === 'challenger' ? jo : me,
                    expires_at_ms: now + secondsLeft * 1000,
                    duel_id: null,
                },
                duel: null,
                now,
                heartbeat_ms: 3000,
            },
        };
    };
}

/** The user agent of Safari on an iPhone: the Install app button's iOS path (no `beforeinstallprompt` there). */
export const IPHONE_UA =
    'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1';

/** The stand-in for Chromium's install event (see `stubInstallPrompt`). */
export interface InstallPromptStub {
    /** Dispatches a synthetic `beforeinstallprompt` on the page's window; resolves with whether the app called `preventDefault()`. */
    fire(): Promise<boolean>;
    /** How many times the page called `prompt()` on a fired event since it loaded. */
    prompts(): Promise<number>;
}

/**
 * Chromium's `beforeinstallprompt`, stubbed: `fire()` dispatches an event with a `prompt()` that counts its calls
 * and a `userChoice` that resolves with `outcome`. Call before the page loads (an init script holds the counter).
 */
export async function stubInstallPrompt(page: Page, outcome: 'accepted' | 'dismissed' = 'accepted'): Promise<InstallPromptStub> {
    await page.addInitScript(() => {
        (window as unknown as { __installPrompts: number }).__installPrompts = 0;
    });
    return {
        fire: () =>
            page.evaluate((outcome) => {
                const counter = window as unknown as { __installPrompts: number };
                const event = Object.assign(new Event('beforeinstallprompt', { cancelable: true }), {
                    prompt: () => {
                        counter.__installPrompts++;
                        return Promise.resolve();
                    },
                    userChoice: Promise.resolve({ outcome, platform: 'web' }),
                });
                window.dispatchEvent(event);
                return event.defaultPrevented;
            }, outcome),
        prompts: () => page.evaluate(() => (window as unknown as { __installPrompts: number }).__installPrompts),
    };
}

/**
 * Emulates the app opened from the home screen: `display-mode` makes `matchMedia('(display-mode: standalone)')`
 * match `on` (every other query still goes to the browser: the Sheet and fx read `prefers-reduced-motion`),
 * `navigator` sets iOS Safari's `navigator.standalone` to `on`. Call before the page loads.
 */
export async function emulateStandalone(page: Page, via: 'display-mode' | 'navigator', on = true): Promise<void> {
    await page.addInitScript(
        ({ via, on }) => {
            if (via === 'navigator') {
                Object.defineProperty(Navigator.prototype, 'standalone', { configurable: true, get: () => on });
                return;
            }
            const original = window.matchMedia.bind(window);
            window.matchMedia = (query: string): MediaQueryList => {
                const list = original(query);
                if (query.replace(/\s+/g, '') !== '(display-mode:standalone)') return list;
                return Object.defineProperty(list, 'matches', { configurable: true, get: () => on });
            };
        },
        { via, on },
    );
}
