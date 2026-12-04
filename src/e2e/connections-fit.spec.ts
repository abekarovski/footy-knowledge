import type { Page } from '@playwright/test';
import { expect, expectGameLoaded, fixture, signedInStubs, stubApi, tab, test } from './support';

// The Connections board of eight pairs (#86) on a stubbed game: two columns of eight rows, each item at least 48 px,
// on the viewports of layout.spec.ts and on the landscape phone, with no horizontal overflow and no page scroll. A
// round of ten from before the change keeps rows of 44 px. My games takes each round's maximum from the server, so a
// game from before the change reads "of 20" and a new one "of 16". Chromium only: it sets its own viewports.

const VIEWPORTS = [
    { width: 360, height: 640 },
    { width: 390, height: 844 },
    { width: 768, height: 1024 },
    { width: 1280, height: 800 },
    { width: 844, height: 390 },
];

const SIDES = ['connections-left', 'connections-right'];

interface Game {
    max: number;
    rounds: {
        connections: {
            max: number;
            view: {
                left: { id: number; text: string; result: string | null }[];
                right: { id: string; text: string; linked: number | null }[];
                remaining: number;
            };
        };
    };
}

/** The game of current-game.json with a Connections round of `pairs` pairs, none of them linked. */
function gameWithPairs(pairs: number): Game {
    const game = fixture<Game>('current-game.json');
    const round = game.rounds.connections;
    const left = round.view.left.slice(0, pairs);
    const right = round.view.right.slice(0, pairs);
    while (left.length < pairs) left.push({ id: left.length, text: `Left item ${left.length + 1}`, result: null });
    while (right.length < pairs) right.push({ id: `extra-${right.length}`, text: `Right item ${right.length + 1}`, linked: null });
    round.view.left = left;
    round.view.right = right;
    round.view.remaining = pairs;
    round.max = pairs * 2;
    // The other four rounds add 174.
    game.max = 174 + round.max;
    return game;
}

async function openConnections(page: Page, pairs: number): Promise<void> {
    await stubApi(page, signedInStubs({ 'GET /api/games/current': { json: gameWithPairs(pairs) } }));
    await page.goto('/play');
    await expectGameLoaded(page);
    await tab(page, 'Connections');
}

/** The boxes of one column's tiles, after checking how many there are. */
async function tileBoxes(page: Page, side: string, count: number): Promise<{ width: number; height: number }[]> {
    const buttons = page.getByTestId(side).getByRole('button');
    await expect(buttons).toHaveCount(count);
    const boxes = [];
    for (const button of await buttons.all()) boxes.push((await button.boundingBox())!);
    return boxes;
}

for (const v of VIEWPORTS) {
    test.describe(`${v.width}x${v.height}`, () => {
        test.use({ viewport: v, hasTouch: v.width < 768 });

        test('eight items a side, each at least 48 x 48, with no horizontal overflow and no page scroll', async ({ page }) => {
            await openConnections(page, 8);

            for (const side of SIDES) {
                for (const [i, box] of (await tileBoxes(page, side, 8)).entries()) {
                    expect(box.width, `${side} item ${i + 1}: width`).toBeGreaterThanOrEqual(48);
                    expect(box.height, `${side} item ${i + 1}: height`).toBeGreaterThanOrEqual(48);
                }
            }

            const doc = await page.evaluate(() => ({
                width: document.documentElement.scrollWidth,
                innerWidth: window.innerWidth,
                height: document.documentElement.scrollHeight,
                innerHeight: window.innerHeight,
                y: window.scrollY,
            }));
            expect(doc.width, 'document scrollWidth').toBeLessThanOrEqual(doc.innerWidth);
            expect(doc.height, 'document scrollHeight').toBeLessThanOrEqual(doc.innerHeight);
            expect(doc.y, 'document scroll position').toBe(0);
        });
    });
}

test.describe('a round of ten from before the change', () => {
    // The landscape phone is shorter than the board, so the rows sit at their minimum.
    test.use({ viewport: { width: 844, height: 390 }, hasTouch: false });

    test('keeps rows of 44 px', async ({ page }) => {
        await openConnections(page, 10);

        for (const side of SIDES) {
            for (const [i, box] of (await tileBoxes(page, side, 10)).entries()) {
                expect(box.height, `${side} item ${i + 1}: height`).toBeGreaterThanOrEqual(44);
                expect(box.height, `${side} item ${i + 1}: height`).toBeLessThan(48);
            }
        }
    });
});

test('My games shows each round against the maximum the server gives for that game', async ({ page }) => {
    const rounds = { longest_word: 12, connections: 12, quickfire: 50, steps: 10, associations: 15 };
    const roundsMax = { longest_word: 24, connections: 16, quickfire: 100, steps: 20, associations: 30 };
    const row = { score: 99, finished_at: '2026-12-03T14:24:20+00:00', rounds };
    const games = {
        current_page: 1,
        last_page: 1,
        total: 2,
        data: [
            { ...row, id: 52, max: 190, rounds_max: roundsMax },
            // A game from before the change: its Connections round had ten pairs.
            { ...row, id: 41, max: 194, rounds_max: { ...roundsMax, connections: 20 } },
        ],
    };
    await stubApi(page, signedInStubs({ 'GET /api/me/games': { json: games } }));
    await page.goto('/history');

    const cards = page.getByTestId('game-card');
    await expect(cards).toHaveCount(2);
    for (const [i, max] of [16, 20].entries()) {
        await expect(cards.nth(i)).toContainText(`Connections: 12 of ${max}`);
        // The second bar is Connections (play order): full width, scaled by the score over the maximum.
        const bar = cards.nth(i).getByTestId('round-bar').nth(1).locator('.hist-fill');
        const scale = await bar.evaluate((el) => new DOMMatrix(getComputedStyle(el).transform).a);
        expect(scale, `card ${i + 1}: Connections bar scaleX`).toBeCloseTo(12 / max, 2);
    }
});
