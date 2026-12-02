import type { Page, Request } from '@playwright/test';
import {
    apiCall,
    expect,
    finishPlay,
    playSteps,
    registerOnline,
    routerPush,
    signedInStubs,
    startBattle,
    stubApi,
    tab,
    test,
    versusResult,
    type Contender,
    type Stub,
} from './support';
import type { VersusRow } from '../resources/js/types';

// The stats and the history of battles (issue #39), and what an opponent's deleted account does to them. Real API,
// real Reverb and queue, two players in browser contexts of their own. The history filtered to one opponent
// (/versus/history?opponent=<id>, issue #62) runs on a stubbed API.

async function firstPlayer(page: Page): Promise<Contender> {
    return { page, ...(await registerOnline(page)) };
}

async function scoreSteps(page: Page): Promise<number> {
    await tab(page, 'Step by Step');
    return playSteps(page);
}

/** The Versus page's five battle numbers, in the order played, won, drawn, lost, points. */
async function stats(page: Page): Promise<string[]> {
    await routerPush(page, '/versus');
    await expect(page.getByTestId('versus-stats')).toBeVisible();
    // The numbers load after the page: "-" until they have.
    await expect(page.getByTestId('versus-stat-played').locator('dd')).not.toHaveText('-');
    const numbers: string[] = [];
    for (const key of ['played', 'won', 'drawn', 'lost', 'points']) {
        numbers.push(((await page.getByTestId(`versus-stat-${key}`).locator('dd').textContent()) ?? '').trim());
    }
    return numbers;
}

/** Opens the history through the app's router and returns its rows. */
async function openHistory(page: Page) {
    await routerPush(page, '/versus/history');
    await expect(page.getByTestId('versus-history')).toBeVisible();
    await expect(page.getByTestId('loading')).toHaveCount(0);
    return page.getByTestId('versus-row');
}

test('stats and history after a win by forfeit and a draw: both players, both totals, the outcome, and each round of a battle', async ({ page, newPlayerPage }) => {
    test.setTimeout(180_000);
    const a = await firstPlayer(page);
    const b = await newPlayerPage();

    // No battle yet: no numbers, no rows.
    expect(await stats(a.page)).toEqual(['0', '0', '0', '0', '0']);
    await expect(await openHistory(a.page)).toHaveCount(0);
    await expect(a.page.getByText('No battles yet.')).toBeVisible();

    // Battle 1: A scores 20 and B forfeits.
    const first = await startBattle(a, b);
    const points = await scoreSteps(a.page);
    await b.page.getByTestId('hud-forfeit').click();
    await b.page.getByRole('dialog').getByRole('button', { name: 'Forfeit' }).click();
    await expect(versusResult(a.page).getByTestId('versus-headline')).toHaveText(`${a.player.name} wins.`);
    await expect(versusResult(a.page).getByTestId('versus-reason')).toHaveText(`${b.player.name} forfeited.`);

    // Battle 2: nobody scores, both finish: a draw.
    await startBattle(a, b);
    await finishPlay(a.page);
    await finishPlay(b.page);
    await expect(versusResult(a.page).getByTestId('versus-headline')).toHaveText('Draw.');
    await expect(versusResult(b.page).getByTestId('versus-headline')).toHaveText('Draw.');

    // A: played 2, won 1, drawn 1, lost 0, 20 points. B: played 2, won 0, drawn 1, lost 1 (the forfeit), 0 points.
    expect(await stats(a.page)).toEqual(['2', '1', '1', '0', String(points)]);
    expect(await stats(b.page)).toEqual(['2', '0', '1', '1', '0']);

    // The history, newest first.
    const rowsA = await openHistory(a.page);
    await expect(rowsA).toHaveCount(2);
    await expect(rowsA.nth(0).getByTestId('versus-outcome')).toHaveText('Draw');
    await expect(rowsA.nth(0).getByTestId('versus-score')).toHaveText('0 - 0');
    await expect(rowsA.nth(0)).toContainText(b.player.name);
    await expect(rowsA.nth(1).getByTestId('versus-outcome')).toHaveText('Win');
    await expect(rowsA.nth(1).getByTestId('versus-score')).toHaveText(`${points} - 0`);

    const rowsB = await openHistory(b.page);
    await expect(rowsB).toHaveCount(2);
    await expect(rowsB.nth(0).getByTestId('versus-outcome')).toHaveText('Draw');
    await expect(rowsB.nth(1).getByTestId('versus-outcome')).toHaveText('Forfeit');
    await expect(rowsB.nth(1).getByTestId('versus-score')).toHaveText(`0 - ${points}`);
    await expect(rowsB.nth(1)).toContainText(a.player.name);

    // Opening the first battle shows both players' score in every round, and no Rematch.
    await rowsA.nth(1).getByRole('link').click();
    await expect(a.page).toHaveURL(new RegExp(`/versus/${first}$`));
    const detail = versusResult(a.page);
    await expect(detail.getByTestId('versus-headline')).toHaveText(`${a.player.name} wins.`);
    await expect(detail.getByTestId('versus-reason')).toHaveText(`${b.player.name} forfeited.`);
    await expect(detail.getByTestId('versus-total-me')).toContainText(String(points));
    await expect(detail.getByTestId('versus-total-opponent')).toContainText('0');
    for (const round of ['longest_word', 'connections', 'quickfire', 'steps', 'associations']) {
        await expect(detail.getByTestId(`versus-round-${round}`)).toBeVisible();
    }
    await expect(detail.getByTestId('versus-round-steps').locator('[data-side="me"]')).toHaveText(String(points));
    await expect(detail.getByTestId('versus-round-steps').locator('[data-side="opponent"]')).toHaveText('0');
    await expect(detail.getByTestId('versus-rematch')).toHaveCount(0);

    // Battles are not matches: the solo endpoints know nothing of them.
    const games = await apiCall<{ data: unknown[]; total?: number }>(a.page, 'GET', '/me/games');
    expect(games.status).toBe(200);
    expect(games.json.data).toHaveLength(0);
    const solo = await apiCall<{ played?: number }>(a.page, 'GET', '/me/stats');
    expect(solo.status === 404 || solo.json.played === 0, `GET /api/me/stats ${solo.status}`).toBe(true);
    const board = await apiCall<{ data: { is_me?: boolean }[] }>(a.page, 'GET', '/leaderboard');
    expect(board.json.data.some((row) => row.is_me === true)).toBe(false);
});

test('an opponent who deletes the account during the battle forfeits: "Deleted player forfeited.", and the name stays in the history, stats and detail', async ({
    page,
    newPlayerPage,
}) => {
    test.setTimeout(150_000);
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    const duelId = await startBattle(a, b);
    const points = await scoreSteps(a.page);

    // B deletes the account from the Account page, in the middle of the battle.
    await routerPush(b.page, '/account');
    const del = b.page.getByRole('region', { name: 'Delete account', exact: true });
    await del.getByLabel('Current password').fill(b.player.password);
    await del.getByRole('button', { name: 'Delete account' }).click();
    await expect(b.page.getByRole('dialog')).toContainText("Battles stay in your opponents' history as Deleted player.");
    await b.page.getByRole('dialog').getByRole('button', { name: 'Delete account' }).click();
    await expect(b.page).toHaveURL(/\/login/);

    // A sees the end at once, with no reload.
    const result = versusResult(a.page);
    await expect(result.getByTestId('versus-headline')).toHaveText(`${a.player.name} wins.`);
    await expect(result.getByTestId('versus-reason')).toHaveText('Deleted player forfeited.');
    await expect(result.getByTestId('versus-total-opponent')).toContainText('Deleted player');
    await expect(result.getByTestId('versus-total-me')).toContainText(String(points));

    // The battle stays: one played, one won, the points kept; the opponent is "Deleted player" in the list and the detail.
    expect(await stats(a.page)).toEqual(['1', '1', '0', '0', String(points)]);
    const rows = await openHistory(a.page);
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText('Deleted player');
    await expect(rows.first().getByTestId('versus-outcome')).toHaveText('Win');
    await rows.first().getByRole('link').click();
    await expect(a.page).toHaveURL(new RegExp(`/versus/${duelId}$`));
    await expect(versusResult(a.page).getByTestId('versus-reason')).toHaveText('Deleted player forfeited.');
    await expect(versusResult(a.page).getByTestId('versus-total-opponent')).toContainText('Deleted player');
    await expect(versusResult(a.page).getByTestId('versus-rounds').locator('th').filter({ hasText: 'Deleted player' })).toBeVisible();
    expect(b.player.name).not.toBe('Deleted player');
    await expect(a.page.getByText(b.player.name)).toHaveCount(0);
});

test.describe('the history filtered to one opponent (stubbed)', () => {
    // Jo Striker (id 15) in fixtures/friends.json: 12 battles against the player, newest first, one hour apart.
    const OPPONENT = { id: 15, name: 'Jo Striker' };
    const rows: VersusRow[] = Array.from({ length: 12 }, (_, i) => ({
        id: 900 - i,
        opponent: OPPONENT,
        my_total: 40 + i,
        opponent_total: 30,
        outcome: 'win',
        reason: 'completed',
        finished_at: new Date(Date.UTC(2026, 10, 20, 23 - i, 0, 0)).toISOString(),
    }));

    /** The paginator answer of GET /api/me/versus for page `n` of these rows, 10 a page. */
    function versusPage(data: VersusRow[], n: number): object {
        const last = Math.max(1, Math.ceil(data.length / 10));
        const slice = data.slice((n - 1) * 10, n * 10);
        return {
            data: slice,
            current_page: n,
            last_page: last,
            per_page: 10,
            total: data.length,
            from: slice.length ? (n - 1) * 10 + 1 : null,
            to: slice.length ? (n - 1) * 10 + slice.length : null,
        };
    }

    /** A stub that answers from `data` by the `page` parameter and records every request's query. */
    function recording(data: VersusRow[]): { queries: URLSearchParams[]; stub: (request: Request) => Stub } {
        const queries: URLSearchParams[] = [];
        return {
            queries,
            stub: (request) => {
                const query = new URL(request.url()).searchParams;
                queries.push(query);
                return { json: versusPage(data, Number(query.get('page') ?? '1')) };
            },
        };
    }

    /** The battle ids of the rows on screen, read from their links (/versus/<id>). */
    async function shownIds(page: Page): Promise<number[]> {
        const hrefs = await page.getByTestId('versus-row').getByRole('link').evaluateAll((els) => els.map((e) => e.getAttribute('href') ?? ''));
        return hrefs.map((href) => Number(href.replace('/versus/', '')));
    }

    const finishedAt = (id: number): number => Date.parse(rows.find((r) => r.id === id)?.finished_at ?? '');

    test('a friend with no battle shows "No battles yet.", and the request names the opponent', async ({ page }) => {
        const history = recording([]);
        await stubApi(page, signedInStubs({ 'GET /api/me/versus': history.stub }));
        await page.goto(`/versus/history?opponent=${OPPONENT.id}`);

        await expect(page.getByTestId('versus-history')).toBeVisible();
        await expect(page.getByText('No battles yet.')).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Battles' })).toBeVisible();
        await expect(page.getByTestId('versus-row')).toHaveCount(0);
        expect(history.queries).toHaveLength(1);
        expect(history.queries[0].get('opponent')).toBe(String(OPPONENT.id));
        expect(history.queries[0].get('page')).toBe('1');
    });

    // The API refuses anything but a positive integer (422), so such a value is no filter: the unfiltered list, no error.
    for (const query of ['opponent=abc', 'opponent=0', 'opponent=-3', 'opponent=1.5', 'opponent=1&opponent=2', 'opponent[]=1']) {
        test(`${query} is no filter: the unfiltered list, and the request carries no opponent`, async ({ page }) => {
            const history = recording(rows);
            await stubApi(page, signedInStubs({ 'GET /api/me/versus': history.stub }));
            await page.goto(`/versus/history?${query}`);

            await expect(page.getByTestId('versus-row')).toHaveCount(10);
            await expect(page.getByText('Something went wrong')).toHaveCount(0);
            await expect(page.getByRole('button', { name: 'Try again' })).toHaveCount(0);
            expect(history.queries).toHaveLength(1);
            expect(history.queries[0].has('opponent')).toBe(false);
            expect(history.queries[0].get('page')).toBe('1');
        });
    }

    test('12 battles page like the unfiltered history: Older asks for page 2 with the opponent, and page 2 is older', async ({ page }) => {
        const history = recording(rows);
        await stubApi(page, signedInStubs({ 'GET /api/me/versus': history.stub }));
        await page.goto(`/versus/history?opponent=${OPPONENT.id}`);

        const shown = page.getByTestId('versus-row');
        await expect(shown).toHaveCount(10);
        await expect(shown.first()).toContainText(OPPONENT.name);
        await expect(shown.first().getByTestId('versus-score')).toHaveText('40 - 30');
        await expect(shown.first().getByTestId('versus-outcome')).toHaveText('Win');
        await expect(page.getByRole('button', { name: 'Newer' })).toBeDisabled();
        expect(history.queries.map((q) => [q.get('opponent'), q.get('page')])).toEqual([[String(OPPONENT.id), '1']]);
        const first = await shownIds(page);
        expect(first).toEqual(rows.slice(0, 10).map((r) => r.id));

        await page.getByRole('button', { name: 'Older' }).click();
        await expect(shown).toHaveCount(2);
        await expect(page.getByRole('button', { name: 'Older' })).toBeDisabled();
        expect(history.queries.map((q) => [q.get('opponent'), q.get('page')])).toEqual([
            [String(OPPONENT.id), '1'],
            [String(OPPONENT.id), '2'],
        ]);
        const second = await shownIds(page);
        expect(second).toEqual(rows.slice(10).map((r) => r.id));
        expect(finishedAt(second[0])).toBeLessThan(finishedAt(first[first.length - 1]));

        // The date on screen is the row's finished_at, so the order on screen is the order of the dates.
        const expected = await page.evaluate(
            (iso) => new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }),
            rows[10].finished_at ?? '',
        );
        await expect(shown.first()).toContainText(expected);

        // Leaving the filter in the app reloads page 1 of every battle: no opponent in the request.
        await routerPush(page, '/versus/history');
        await expect(shown).toHaveCount(10);
        expect(history.queries).toHaveLength(3);
        expect(history.queries[2].has('opponent')).toBe(false);
        expect(history.queries[2].get('page')).toBe('1');
    });
});
