import { expect, test as base, type Page, type Response } from '@playwright/test';
import { readFileSync } from 'node:fs';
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
}
interface PackConnections {
    key: string;
    title: string;
    pairs: { left: string; right: string }[];
}
interface PackSteps {
    key: string;
    answer: string;
    steps: { text: string }[];
}
interface PackAssociations {
    key: string;
    columns: { clues: string[]; answer: string }[];
    final: { text: string };
}

/** The content db:seed syncs (the pack in database/content), with QIDs resolved to entity names. */
export interface Content {
    words: string[];
    quickfire: { key: string; question: string; options: string[]; answer: number }[];
    connections: { key: string; title: string; pairs: [string, string][] }[];
    steps: { key: string; answer: string; steps: string[] }[];
    associations: { key: string; columns: { clues: string[]; answer: string }[]; final: string }[];
}

function readJson<T>(path: string): T {
    return JSON.parse(readFileSync(fileURLToPath(new URL(path, import.meta.url)), 'utf8')) as T;
}

function readPack<T>(file: string): T[] {
    return readJson<T[]>(`../database/content/${file}.json`);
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

function loadContent(): Content {
    const names = new Map(readPack<PackEntity>('entities').map((e) => [e.qid, e.name]));
    const name = (qid: string): string => {
        const found = names.get(qid);
        if (found === undefined) throw new Error(`entities.json has no ${qid}`);
        return found;
    };
    return {
        words: readPack<string>('words'),
        quickfire: readPack<PackQuickfire>('quickfire').map((q) => {
            const answer = q.options.findIndex((o) => norm(o) === norm(q.answer));
            if (answer < 0) throw new Error(`quickfire.json "${q.key}": the answer matches no option`);
            return { key: q.key, question: q.question, options: q.options, answer };
        }),
        connections: readPack<PackConnections>('connections').map((c) => ({
            key: c.key,
            title: c.title,
            pairs: c.pairs.map((p): [string, string] => [name(p.left), name(p.right)]),
        })),
        steps: readPack<PackSteps>('step_by_step').map((s) => ({ key: s.key, answer: name(s.answer), steps: s.steps.map((x) => x.text) })),
        associations: readPack<PackAssociations>('associations').map((a) => ({
            key: a.key,
            columns: a.columns.map((c) => ({ clues: c.clues, answer: name(c.answer) })),
            final: a.final.text,
        })),
    };
}

export const DATA: Content = loadContent();

/** Every text the pack can put on a round page: questions, options, titles, names, steps, clues, finals, words. */
export const PACK_TEXTS: ReadonlySet<string> = new Set([
    ...DATA.words,
    ...DATA.quickfire.flatMap((q) => [q.question, ...q.options]),
    ...DATA.connections.flatMap((c) => [c.title, ...c.pairs.flat()]),
    ...DATA.steps.flatMap((s) => [s.answer, ...s.steps]),
    ...DATA.associations.flatMap((a) => [a.final, ...a.columns.flatMap((c) => [c.answer, ...c.clues])]),
]);

/** The prototype content (database/seeders/data/prototype.json): Pest's fixture, no longer published by db:seed. */
interface Prototype {
    words: string[];
    spojnice: { title: string; pairs: [string, string][] }[];
    kzz: { q: string; o: string[] }[];
    korak: { a: string; steps: string[] }[];
    asoc: { cols: [string, string, string, string, string, string[]][]; conn: string }[];
}

/** Prototype texts the pack dropped (rewritten or replaced): none of them may reach a round page. */
export const RETIRED_TEXTS: readonly string[] = (() => {
    const p = readJson<Prototype>('../database/seeders/data/prototype.json');
    const texts = [
        ...p.words,
        ...p.kzz.flatMap((q) => [q.q, ...q.o]),
        ...p.spojnice.flatMap((s) => [s.title, ...s.pairs.flat()]),
        ...p.korak.flatMap((k) => [k.a, ...k.steps]),
        ...p.asoc.flatMap((a) => [a.conn, ...a.cols.flatMap((c) => c.slice(0, 5) as string[])]),
    ];
    return [...new Set(texts)].filter((t) => !PACK_TEXTS.has(t));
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

/**
 * API answers the app expects in normal use: the guest check, "no game yet" (the app then starts one), a wrong
 * login, and the rules refusing a move (409) or an input (422). Anything else 4xx or 5xx fails the test.
 */
async function expectedApiError(r: Response): Promise<boolean> {
    const method = r.request().method();
    const path = new URL(r.url()).pathname;
    const code = r.status();
    if (code === 401 && method === 'GET' && path === '/api/auth/me') return true;
    if (code === 404 && method === 'GET' && path === '/api/games/current') {
        return ((await r.json().catch(() => ({}))) as { message?: string }).message === 'No game in progress.';
    }
    if (code === 422 && method === 'POST' && ['/api/auth/login', '/api/auth/register'].includes(path)) return true;
    return (code === 409 || code === 422) && path.startsWith('/api/games/');
}

/**
 * Fails the test on any uncaught page error, console error (other than the browser's own line for a failed
 * request, which the API check covers), unexpected API error, and on the Play page's "Something went wrong" box.
 */
export const test = base.extend<{ problems: string[] }>({
    problems: [
        async ({ page }, use) => {
            const problems: string[] = [];
            const pending: Promise<void>[] = [];
            page.on('console', (m) => {
                if (m.type() === 'error' && !m.text().startsWith('Failed to load resource')) problems.push(`console: ${m.text()}`);
            });
            page.on('pageerror', (e) => problems.push(`page error: ${e.message}`));
            page.on('response', (r) => {
                if (!new URL(r.url()).pathname.startsWith('/api/') || r.status() < 400) return;
                pending.push(
                    expectedApiError(r).then((ok) => {
                        if (!ok) problems.push(`HTTP ${r.status()} ${r.request().method()} ${new URL(r.url()).pathname}`);
                    }),
                );
            });
            await use(problems);
            await Promise.all(pending);
            if (!page.isClosed()) {
                if (await page.getByText('Something went wrong').count()) problems.push('Play page: Something went wrong');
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
    await expectGameLoaded(page);
    return player;
}

export async function login(page: Page, player: Player): Promise<void> {
    await page.goto('/login');
    await page.getByLabel('Email').fill(player.email);
    await page.getByLabel('Password').fill(player.password);
    await page.getByRole('button', { name: 'Log in' }).click();
}

export async function logout(page: Page): Promise<void> {
    await page.getByLabel('Menu').click();
    await page.getByRole('button', { name: 'Log out' }).click();
    await expect(page).toHaveURL(/\/login/);
}

/** The Play page shows a game (and no error box). */
export async function expectGameLoaded(page: Page): Promise<void> {
    await expect(page.getByRole('tab', { name: 'Longest Word' })).toBeVisible();
    await expect(page.locator('.ghead h2, .final h2').first()).toBeVisible();
    await expect(page.getByText('Something went wrong')).toHaveCount(0);
    await expect(page.getByText('Loading your game…')).toHaveCount(0);
}

export function status(page: Page) {
    return page.locator('.status .who').first();
}

export async function tab(page: Page, name: string): Promise<void> {
    await page.getByRole('tab', { name }).click();
    await expect(page.locator('.ghead h2')).toHaveText(name);
}

/** The longest pack word the letters make (what the server's computer word is). */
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

export function exact(text: string): RegExp {
    return new RegExp(`^\\s*${text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}\\s*$`);
}
