import type { Page } from '@playwright/test';
import {
    apiCall,
    expect,
    finishPlay,
    playSteps,
    registerOnline,
    routerPush,
    startBattle,
    tab,
    test,
    versusResult,
    type Contender,
} from './support';

// The stats and the history of battles (issue #39), and what an opponent's deleted account does to them. Real API,
// real Reverb and queue, two players in browser contexts of their own.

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
