import type { Page } from '@playwright/test';
import { expect, finishPlay, GAME_KEYS, kickOff, outOf, playQuickfire, register, startSingle, status, tab, test } from './support';

// "Your stats" on My games (issue #52) on the real API: a match counts in every number, a single play only in its own
// game's row. The section on a stubbed API (formats, empty and failed answers, sizes) is my-stats.spec.ts.

/** The score buckets of the histogram: one below zero, tens up to 189, and the match maximum on its own. */
const BUCKETS: [number, number][] = [[-50, -1], ...Array.from({ length: 19 }, (_, i): [number, number] => [i * 10, i * 10 + 9]), [190, 190]];

/** The histogram's accessible name for a player whose finished matches are `counts`, keyed by a bucket's lower end. */
function histogramLabel(counts: Record<number, number>): string {
    const parts = BUCKETS.map(([from, to]) => `${from === to ? from : `${from} to ${to}`}: ${counts[from] ?? 0}`);
    return `Match scores. ${parts.join(', ')}`;
}

/** Opens My games from the address bar, so the stats are read afresh. */
async function openMyStats(page: Page): Promise<void> {
    await page.goto('/history');
    const stats = page.getByTestId('my-stats');
    await expect(stats).toBeVisible();
    await expect(stats.getByRole('heading', { name: 'Your stats', level: 2 })).toBeVisible();
}

/** The five rows: Quickfire's numbers as given, every other game in one finished match with nothing answered. */
async function expectRows(page: Page, quickfire: { played: string; accuracy: string }): Promise<void> {
    for (const [title, key] of Object.entries(GAME_KEYS)) {
        const row = page.getByTestId(`game-stat-${key}`);
        const want = key === 'quickfire' ? quickfire : { played: '1 played', accuracy: 'No guesses yet' };
        await expect(row.getByTestId('game-stat-played'), `${title} played`).toHaveText(want.played);
        await expect(row.getByTestId('game-stat-accuracy'), `${title} accuracy`).toHaveText(want.accuracy);
    }
}

/** The histogram of a player with one finished match, in the bucket that starts at `from`. */
async function expectOneMatchIn(page: Page, from: number): Promise<void> {
    const histogram = page.getByTestId('my-histogram');
    await expect(histogram).toHaveAttribute('role', 'img');
    await expect(histogram).toHaveAttribute('aria-label', histogramLabel({ [from]: 1 }));
    await expect(histogram.getByTestId('hist-bucket')).toHaveCount(BUCKETS.length);
}

test('a finished match counts in every stat, a single play only in its game’s row', async ({ page }) => {
    // Two Quickfire rounds, each with ten answer pauses.
    test.setTimeout(180_000);
    await register(page);

    // A match with nine Quickfire answers right and the tenth wrong, the other games unplayed: 9 × 10 − 5 = 85.
    await kickOff(page);
    await tab(page, 'Quickfire');
    let asked = 0;
    await playQuickfire(page, (q) => (asked++ < 9 ? q.answer : (q.answer + 1) % 4));
    await expect(status(page)).toHaveText('85 points', { timeout: 15_000 });
    await finishPlay(page);
    await expect(page.getByTestId('final-score')).toHaveText(outOf(85, 190));

    await openMyStats(page);
    await expectRows(page, { played: '1 played', accuracy: '90.0 %' });
    await expectOneMatchIn(page, 80);
    // The share depends on who else plays on this database; the line itself is there once the player has a match.
    await expect(page.getByTestId('my-percentile')).toHaveText(/^\s*Better than (100|[1-9]?\d) % of players\s*$/);
    await expect(page.getByTestId('game-card')).toHaveCount(1);

    // Quickfire on its own, all ten right: 19 of 20 answers. The match numbers and the list stay as they were.
    const single = await startSingle(page, 'Quickfire');
    await playQuickfire(page, (q) => q.answer);
    await expect(status(page)).toHaveText('100 points', { timeout: 15_000 });
    await page.getByRole('button', { name: 'See your result' }).click();
    await expect(page.getByTestId('final-score')).toHaveText(outOf(100, single.max));

    await openMyStats(page);
    await expectRows(page, { played: '2 played', accuracy: '95.0 %' });
    await expectOneMatchIn(page, 80);
    await expect(page.getByTestId('my-percentile')).toHaveText(/^\s*Better than (100|[1-9]?\d) % of players\s*$/);
    await expect(page.getByTestId('game-card')).toHaveCount(1);
});
