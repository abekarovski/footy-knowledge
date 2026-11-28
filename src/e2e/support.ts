import { expect, test as base, type Page, type Response } from '@playwright/test';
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
    await page.getByLabel('Password', { exact: true }).fill(player.password);
    await page.getByRole('button', { name: 'Log in' }).click();
}

export async function logout(page: Page): Promise<void> {
    await page.getByLabel('Menu').click();
    await page.getByRole('button', { name: 'Log out' }).click();
    await expect(page).toHaveURL(/\/login/);
}

/** The Play page shows a game (a round's status or the final score, and no error box). */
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
