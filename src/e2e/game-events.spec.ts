import { currentRound, expect, expectGameLoaded, kickOff, quickfireQuestion, register, status, tab, test } from './support';
import { emitChanges, on } from '../resources/js/stores/gameEvents';
import type { Game, Rounds } from '../resources/js/types';

const FIRST_ROUND = 'Longest Word';

test('the selected round is kept as a key, and survives a reload', async ({ page }) => {
    await register(page);
    await kickOff(page);
    await tab(page, 'Quickfire');
    expect(await page.evaluate(() => localStorage.getItem('footy-tab'))).toBe('quickfire');

    await page.reload();
    await expectGameLoaded(page);
    await expect(currentRound(page, 'Quickfire')).toBeVisible();

    await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
    await page.getByRole('button', { name: 'Finish game' }).click();
    await expect(page.getByTestId('final-score')).toBeVisible();
    expect(await page.evaluate(() => localStorage.getItem('footy-tab'))).toBe('end');
});

test('an old numeric or unknown stored round falls back to the first round', async ({ page }) => {
    await register(page);
    await kickOff(page);
    for (const stale of ['3', '0', 'nonsense', '']) {
        await page.evaluate((v) => localStorage.setItem('footy-tab', v), stale);
        await page.reload();
        await expectGameLoaded(page);
        await expect(currentRound(page, FIRST_ROUND), `stored "${stale}"`).toBeVisible();
    }
});

test('a new game goes back to the first round', async ({ page }) => {
    await register(page);
    await kickOff(page);
    await tab(page, 'Step by Step');
    await page.getByRole('button', { name: 'New game' }).click();
    await page.getByRole('button', { name: 'Start over' }).click();
    await expect(currentRound(page, FIRST_ROUND)).toBeVisible();
    expect(await page.evaluate(() => localStorage.getItem('footy-tab'))).toBe('longest_word');
});

test('the "Next" buttons name the next round and open it', async ({ page }) => {
    test.setTimeout(150_000);
    await register(page);
    await kickOff(page);

    await page.getByRole('button', { name: 'Stop' }).click();
    await page.getByRole('button', { name: 'No word' }).click();
    await expect(status(page)).toHaveText('No points');
    await expect(page.getByRole('button', { name: /^(Next: |See your result)/ })).toHaveText('Next: Connections');
    await page.getByRole('button', { name: 'Next: Connections' }).click();
    await expect(currentRound(page, 'Connections')).toBeVisible();

    await page.getByRole('button', { name: 'Finish' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Finish' }).click();
    await expect(page.getByRole('button', { name: /^(Next: |See your result)/ })).toHaveText('Next: Quickfire');
    await page.getByRole('button', { name: 'Next: Quickfire' }).click();
    await expect(currentRound(page, 'Quickfire')).toBeVisible();

    for (let i = 0; i < 10; i++) {
        await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText(`Question ${i + 1} of 10`, { timeout: 15_000 });
        const q = await quickfireQuestion(page);
        await page.getByRole('button', { name: 'Skip' }).click();
        await expect(page.getByText(`The answer is ${q.options[q.answer]}.`)).toBeVisible();
    }
    await expect(page.getByRole('button', { name: /^(Next: |See your result)/ })).toHaveText('Next: Step by Step', { timeout: 15_000 });
    await page.getByRole('button', { name: 'Next: Step by Step' }).click();
    await expect(currentRound(page, 'Step by Step')).toBeVisible();

    for (let step = 2; step <= 7; step++) {
        await page.getByRole('button', { name: 'Next step' }).click();
        await expect(status(page)).toHaveText(new RegExp(`^Step ${step} · `));
    }
    await page.getByRole('button', { name: 'Give up' }).click();
    await expect(page.getByRole('button', { name: /^(Next: |See your result)/ })).toHaveText('Next: Associations');
    await page.getByRole('button', { name: 'Next: Associations' }).click();
    await expect(currentRound(page, 'Associations')).toBeVisible();

    await page.getByRole('button', { name: 'Give up and reveal the answers' }).click();
    await page.getByRole('button', { name: 'Reveal answers' }).click();
    await expect(page.getByRole('button', { name: /^(Next: |See your result)/ })).toHaveText('See your result');
    await page.getByRole('button', { name: 'See your result' }).click();
    await expect(currentRound(page, 'Full Time')).toBeVisible();
    await expect(page.getByTestId('final-score')).toBeVisible();
});

// gameEvents is a plain module with no browser dependency, so its diffing runs here in Node.
const KEYS = ['longest_word', 'connections', 'quickfire', 'steps', 'associations'] as const;

function game(id: number, over: Partial<Record<(typeof KEYS)[number], { score: number; completed: boolean }>> = {}, finished = false): Game {
    const rounds = {} as Record<string, unknown>;
    for (const k of KEYS) rounds[k] = { score: 0, max: 10, completed: false, view: {}, ...over[k] };
    const total = KEYS.reduce((sum, k) => sum + (over[k]?.score ?? 0), 0);
    return { id, status: finished ? 'finished' : 'in_progress', total, max: 50, mode: 'match', finished_at: null, now: 0, rounds: rounds as unknown as Rounds };
}

function record(): { seen: unknown[]; off: () => void } {
    const seen: unknown[] = [];
    const offs = [
        on('points', (e) => seen.push(['points', e])),
        on('roundCompleted', (e) => seen.push(['roundCompleted', e])),
        on('gameFinished', (e) => seen.push(['gameFinished', e])),
    ];
    return { seen, off: () => offs.forEach((off) => off()) };
}

test.describe('gameEvents', () => {
    test('a score change emits points, a completed round roundCompleted', () => {
        const { seen, off } = record();
        emitChanges(game(1), game(1, { connections: { score: 6, completed: false } }));
        expect(seen).toEqual([['points', { round: 'connections', delta: 6, total: 6 }]]);
        seen.length = 0;
        emitChanges(game(1, { connections: { score: 6, completed: false } }), game(1, { connections: { score: 4, completed: true } }));
        expect(seen).toEqual([
            ['points', { round: 'connections', delta: -2, total: 4 }],
            ['roundCompleted', { round: 'connections', score: 4 }],
        ]);
        off();
    });

    test('a round that completes with the same score emits roundCompleted only', () => {
        const { seen, off } = record();
        emitChanges(game(1, { steps: { score: 0, completed: false } }), game(1, { steps: { score: 0, completed: true } }));
        expect(seen).toEqual([['roundCompleted', { round: 'steps', score: 0 }]]);
        off();
    });

    test('finishing the game emits gameFinished with the total', () => {
        const { seen, off } = record();
        emitChanges(game(1, { quickfire: { score: 30, completed: true } }), game(1, { quickfire: { score: 30, completed: true } }, true));
        expect(seen).toEqual([['gameFinished', { total: 30 }]]);
        off();
    });

    test('a load, a reload or another game emits nothing', () => {
        const { seen, off } = record();
        emitChanges(null, game(1, { quickfire: { score: 30, completed: true } }, true));
        emitChanges(game(1), game(2, { quickfire: { score: 30, completed: true } }, true));
        emitChanges(game(1, { steps: { score: 5, completed: true } }), game(1, { steps: { score: 5, completed: true } }));
        expect(seen).toEqual([]);
        off();
    });

    test('off stops delivery, and a throwing listener does not stop the others', () => {
        const seen: unknown[] = [];
        const offA = on('points', () => {
            throw new Error('listener failed');
        });
        const offB = on('points', (e) => seen.push(e));
        const log = console.error;
        console.error = () => undefined;
        try {
            emitChanges(game(1), game(1, { steps: { score: 5, completed: false } }));
        } finally {
            console.error = log;
        }
        expect(seen).toHaveLength(1);
        offA();
        offB();
        emitChanges(game(1), game(1, { steps: { score: 5, completed: false } }));
        expect(seen).toHaveLength(1);
    });
});
