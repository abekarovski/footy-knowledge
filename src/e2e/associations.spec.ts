import type { Locator, Page, Response } from '@playwright/test';
import { apiCall, associationsPuzzle, DATA, expect, guessAssociation, kickOff, register, startSingle, status, tab, test, type Content } from './support';

// The Associations board of issue #13 (stage 4): A B over C D with the final in the middle, the guess input in the
// dock (never between the tiles), "Worth now" as a badge on each column button, a solved column cascading its four
// tiles, the checking state, tried guesses as chips and no overflow on a small phone. The old flows (open, guess,
// give up) are covered by game.spec.ts and stay unchanged. Issue #89 (the generated puzzles): a player column accepts
// the family name, and no difficulty or tag of a puzzle reaches the browser.

type Puzzle = Content['associations'][number];

const LETTERS = ['A', 'B', 'C', 'D'] as const;

/** A fresh player on the Associations round. */
async function openRound(page: Page): Promise<void> {
    await register(page);
    await kickOff(page);
    await tab(page, 'Associations');
    // The round intro (motion on) takes 900 ms and a tap skips it; wait until it is gone.
    await expect(page.getByTestId('round-intro')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Open field A1' })).toBeVisible();
}

/** Opens field A1 and returns the seeded puzzle it belongs to. */
async function openA1(page: Page): Promise<Puzzle> {
    await page.getByRole('button', { name: 'Open field A1' }).click();
    const a1 = page.getByTestId('field-A1');
    await expect(a1).toHaveAttribute('data-state', 'open');
    const text = (await a1.textContent())?.trim();
    const puzzle = DATA.associations.find((p) => p.columns[0].clues[0] === text);
    expect(puzzle, `Associations puzzle with A1 "${text}"`).toBeTruthy();
    return puzzle!;
}

async function box(page: Page, testId: string) {
    const b = await page.getByTestId(testId).boundingBox();
    expect(b, `${testId} has a box`).not.toBeNull();
    return b!;
}

async function guessBox(page: Page, name: string) {
    const b = await page.getByRole('button', { name, exact: true }).boundingBox();
    expect(b, `${name} has a box`).not.toBeNull();
    return b!;
}

/**
 * The element's size and its place in the content of the stage scroller, which holds the board and then the dock: a
 * scroll of the scroller is not a move.
 */
function placed(locator: Locator): Promise<{ x: number; y: number; width: number; height: number }> {
    return locator.evaluate((el) => {
        const r = el.getBoundingClientRect();
        const top = document.querySelector('[data-testid="stage-scroll"]')!.scrollTop;
        return { x: Math.round(r.x), y: Math.round(r.y + top), width: Math.round(r.width), height: Math.round(r.height) };
    });
}

test.describe('layout', () => {
    test('A B over C D with the final in the middle', async ({ page }) => {
        await openRound(page);

        const a1 = await box(page, 'field-A1');
        const b1 = await box(page, 'field-B1');
        const a4 = await box(page, 'field-A4');
        const colA = await guessBox(page, 'Guess column A');
        const colB = await guessBox(page, 'Guess column B');
        const final = await page.getByRole('button', { name: 'Final answer', exact: true }).boundingBox();
        const colC = await guessBox(page, 'Guess column C');
        const colD = await guessBox(page, 'Guess column D');
        const c4 = await box(page, 'field-C4');
        const d4 = await box(page, 'field-D4');
        const c1 = await box(page, 'field-C1');
        const d1 = await box(page, 'field-D1');
        expect(final, 'Final answer has a box').not.toBeNull();

        // A left of B, C left of D, on the same rows.
        expect(a1.x).toBeLessThan(b1.x);
        expect(a1.y).toBeCloseTo(b1.y, 0);
        expect(colA.x).toBeLessThan(colB.x);
        expect(colC.x).toBeLessThan(colD.x);
        expect(c4.x).toBeLessThan(d4.x);
        expect(c4.y).toBeCloseTo(d4.y, 0);

        // From the top: A1 to A4, the A and B buttons, the final, the C and D buttons, C4 to C1.
        expect(a4.y).toBeGreaterThan(a1.y);
        expect(colA.y).toBeGreaterThan(a4.y);
        expect(colA.y).toBeCloseTo(colB.y, 0);
        expect(final!.y).toBeGreaterThan(colA.y);
        expect(colC.y).toBeGreaterThan(final!.y);
        expect(colC.y).toBeCloseTo(colD.y, 0);
        expect(c4.y).toBeGreaterThan(colC.y);
        expect(c1.y).toBeGreaterThan(c4.y);
        expect(d1.y).toBeCloseTo(c1.y, 0);

        // The final sits in the middle: its centre is the centre of the two columns.
        const middle = (a1.x + b1.x + b1.width) / 2;
        expect(final!.x + final!.width / 2).toBeCloseTo(middle, 0);
    });

    test('opening the guess input does not move a single tile and the input sits in the dock', async ({ page }) => {
        await openRound(page);
        const dock = page.getByTestId('dock');
        const ids = ['A1', 'B1', 'A4', 'B4', 'C4', 'D4', 'C1', 'D1'].map((x) => `field-${x}`);
        await expect(page.getByTestId('stage-scroll')).toHaveCount(1);
        const tiles = () => Promise.all(ids.map((id) => placed(page.getByTestId(id))));
        const buttons = () => Promise.all(['A', 'B', 'C', 'D'].map((c) => placed(page.getByRole('button', { name: `Guess column ${c}`, exact: true }))));

        const before = {
            board: await placed(page.getByTestId('board')),
            dock: await placed(dock),
            stage: await placed(page.getByTestId('stage')),
            tiles: await tiles(),
            buttons: await buttons(),
        };
        const unmoved = async (when: string) => {
            expect(await placed(page.getByTestId('board')), `board ${when}`).toEqual(before.board);
            expect(await placed(page.getByTestId('stage')), `stage ${when}`).toEqual(before.stage);
            expect(await tiles(), `tiles ${when}`).toEqual(before.tiles);
            expect(await buttons(), `column buttons ${when}`).toEqual(before.buttons);
        };

        for (const target of ['A', 'D', 'F']) {
            await page.getByRole('button', { name: target === 'F' ? 'Final answer' : `Guess column ${target}`, exact: true }).click();
            const input = dock.getByLabel(target === 'F' ? 'Final answer: what links all four?' : `Column ${target}`, { exact: true });
            await expect(input).toBeVisible();
            await expect(input).toBeFocused();
            // Opened in the dock's flow and scrolled into view.
            await expect(input).toBeInViewport({ ratio: 1 });
            // Never in the stage: the board holds no text box and no form.
            await expect(page.getByTestId('stage').getByRole('textbox')).toHaveCount(0);
            await unmoved(`with the input of ${target} open`);

            // The dock keeps its place and width and grows by the input and one gap; the input is below the action row.
            const sheet = dock.locator('form.kit-answer--sheet');
            await expect(sheet).toHaveCount(1);
            const added = await sheet.evaluate((el) => (el as HTMLElement).offsetHeight + parseFloat(getComputedStyle(el.closest('[data-testid="dock"]')!).rowGap));
            const grown = await placed(dock);
            expect({ x: grown.x, y: grown.y, width: grown.width }).toEqual({ x: before.dock.x, y: before.dock.y, width: before.dock.width });
            expect(Math.abs(grown.height - before.dock.height - added), `dock height ${grown.height}, before ${before.dock.height}, input and gap ${added}`).toBeLessThanOrEqual(1);
            const form = await placed(sheet);
            const action = await placed(dock.locator('#dock-action'));
            expect(form.y, 'the input is below the action row').toBeGreaterThanOrEqual(action.y + action.height);
            expect(form.y, 'the input is not over the board').toBeGreaterThanOrEqual(before.board.y + before.board.height);
        }

        // Cancel closes it and nothing moves back either.
        await dock.getByRole('button', { name: 'Cancel' }).click();
        await expect(dock.getByRole('textbox')).toHaveCount(0);
        await unmoved('after Cancel');
        expect(await placed(dock), 'dock after Cancel').toEqual(before.dock);
    });
});

test.describe('worth badges', () => {
    test('each Guess column button holds a worth badge that follows the opened fields', async ({ page }) => {
        await openRound(page);
        const worth = (c: string) => page.getByRole('button', { name: `Guess column ${c}`, exact: true }).getByTestId('worth');

        for (const c of ['A', 'B', 'C', 'D']) await expect(worth(c)).toHaveText('5');

        await page.getByRole('button', { name: 'Open field A1' }).click();
        await expect(page.getByTestId('field-A1')).toHaveAttribute('data-state', 'open');
        await page.getByRole('button', { name: 'Open field A2' }).click();
        await expect(page.getByTestId('field-A2')).toHaveAttribute('data-state', 'open');
        await expect(worth('A')).toHaveText('4');
        await expect(worth('B')).toHaveText('5');
        // The text "Worth now" is no longer a line under the board.
        await expect(page.getByText('Worth now:')).toHaveCount(0);
    });
});

test.describe('tried guesses', () => {
    test.describe('side panel at 1280x800', () => {
        test.use({ viewport: { width: 1280, height: 800 } });

        test('a wrong guess is one chip in the side panel and none in the dock', async ({ page }, info) => {
            test.skip(info.project.name !== 'chromium', 'desktop layout');
            await openRound(page);
            await page.getByRole('button', { name: 'Guess column B', exact: true }).click();
            await page.getByTestId('dock').getByLabel('Column B', { exact: true }).fill('Nobody At All');
            await page.getByRole('button', { name: 'Guess', exact: true }).click();
            await expect(page.getByText('“Nobody At All” is wrong.')).toBeVisible();

            await expect(page.getByTestId('tried')).toHaveCount(1);
            await expect(page.getByTestId('tried')).toHaveText('B: Nobody At All');
            await expect(page.getByTestId('side-panel').getByTestId('tried')).toHaveCount(1);
            await expect(page.getByTestId('dock').getByTestId('tried')).toHaveCount(0);
        });
    });

    test.describe('dock row at 390x844', () => {
        test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

        test('a wrong guess is one chip in the dock', async ({ page }, info) => {
            test.skip(info.project.name !== 'chromium', 'one phone viewport is enough');
            await openRound(page);
            await page.getByRole('button', { name: 'Guess column B', exact: true }).click();
            await page.getByTestId('dock').getByLabel('Column B', { exact: true }).fill('Nobody At All');
            await page.getByRole('button', { name: 'Guess', exact: true }).click();
            await expect(page.getByText('“Nobody At All” is wrong.')).toBeVisible();

            await expect(page.getByTestId('tried')).toHaveCount(1);
            await expect(page.getByTestId('dock').getByTestId('tried')).toHaveText('B: Nobody At All');
            await expect(page.getByTestId('side-panel').getByTestId('tried')).toHaveCount(0);
        });
    });
});

test.describe('360x640', () => {
    test.use({ viewport: { width: 360, height: 640 }, hasTouch: true });

    test('no overflow with a field open and the guess input open', async ({ page }, info) => {
        test.skip(info.project.name !== 'chromium', 'one small viewport is enough');
        await openRound(page);
        await openA1(page);

        const overflow = () =>
            page.evaluate(() => ({
                x: document.documentElement.scrollWidth - window.innerWidth,
                y: document.documentElement.scrollHeight - window.innerHeight,
            }));
        expect((await overflow()).x).toBeLessThanOrEqual(0);
        expect((await overflow()).y).toBeLessThanOrEqual(0);

        await page.getByRole('button', { name: 'Final answer', exact: true }).click();
        const input = page.getByTestId('dock').getByLabel('Final answer: what links all four?', { exact: true });
        await expect(input).toBeVisible();
        expect((await overflow()).x).toBeLessThanOrEqual(0);
        expect((await overflow()).y).toBeLessThanOrEqual(0);

        // The input is scrolled into the viewport as it opens; the end of the dock is reached by scrolling the stage
        // scroller, which does not scroll sideways.
        const view = page.viewportSize()!;
        const insideView = async (locator: Locator) => {
            const b = await locator.boundingBox();
            expect(b).not.toBeNull();
            expect(b!.x).toBeGreaterThanOrEqual(0);
            expect(b!.x + b!.width).toBeLessThanOrEqual(view.width);
            expect(b!.y).toBeGreaterThanOrEqual(0);
            expect(b!.y + b!.height).toBeLessThanOrEqual(view.height);
        };
        await expect(input).toBeInViewport({ ratio: 1 });
        await insideView(input);
        const scroller = page.getByTestId('stage-scroll');
        expect(await scroller.evaluate((el) => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(0);
        await scroller.evaluate((el) => (el.scrollTop = el.scrollHeight));
        const dockBox = (await page.getByTestId('dock').boundingBox())!;
        expect(dockBox.x).toBeGreaterThanOrEqual(0);
        expect(dockBox.x + dockBox.width).toBeLessThanOrEqual(view.width);
        // The dock may be taller than the room with its input open: only its end has to be inside.
        expect(dockBox.y + dockBox.height).toBeLessThanOrEqual(view.height);

        // Targets: every visible control the board and the dock offer is at least 44 x 44.
        const small = await page.evaluate(() =>
            [...document.querySelectorAll<HTMLElement>('[data-testid="stage"] button, [data-testid="dock"] button, [data-testid="dock"] input')]
                .filter((el) => el.offsetParent !== null)
                .map((el) => ({ name: el.getAttribute('aria-label') ?? el.textContent?.trim() ?? '', r: el.getBoundingClientRect() }))
                .filter(({ r }) => r.width > 0 && (r.width < 44 || r.height < 44))
                .map(({ name, r }) => `${name} ${Math.round(r.width)}x${Math.round(r.height)}`),
        );
        expect(small).toEqual([]);
    });
});

test.describe('give up', () => {
    test('the confirm keeps its question and labels; Cancel changes nothing, Reveal answers ends the round', async ({ page }) => {
        await openRound(page);
        const giveUp = page.getByTestId('dock').getByRole('button', { name: 'Give up and reveal the answers' });

        await giveUp.click();
        await expect(page.getByRole('dialog')).toContainText('Reveal every answer in this round?');
        await page.getByRole('dialog').getByRole('button', { name: 'Cancel' }).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(status(page)).toHaveText('0 points so far');

        await giveUp.click();
        await page.getByRole('button', { name: 'Reveal answers' }).click();
        await expect(status(page)).toHaveText('Revealed, 0 points');
        await expect(page.getByTestId('association-final')).toHaveText(/\S/);
        await expect(page.getByRole('button', { name: 'See your result' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Give up and reveal the answers' })).toHaveCount(0);
    });
});

test.describe('with motion', () => {
    test.use({ reducedMotion: 'no-preference' });

    test('with associations/open delayed 1500 ms the field is aria-busy within 100 ms and opens when the answer arrives', async ({ page }) => {
        await openRound(page);
        await page.route('**/associations/open', async (route) => {
            await new Promise((done) => setTimeout(done, 1500));
            await route.continue();
        });

        const field = page.getByTestId('field-A1');
        await page.getByRole('button', { name: 'Open field A1' }).click();
        await expect(field).toHaveAttribute('aria-busy', 'true', { timeout: 100 });
        await expect(field).toHaveAttribute('data-state', 'closed');

        // A second tap on the same field while it checks is ignored (one request).
        await field.click();

        await expect(field).toHaveAttribute('data-state', 'open', { timeout: 5000 });
        await expect(field).not.toHaveAttribute('aria-busy', 'true');
        await expect(field).toHaveText(/\S{2}/);
    });

    test('Open field A2 clicked during the A1 flip opens too', async ({ page }) => {
        await openRound(page);
        await page.evaluate(() => {
            const w = window as unknown as { __flipAtClick: boolean[] };
            w.__flipAtClick = [];
            document.addEventListener(
                'click',
                () => w.__flipAtClick.push(document.getAnimations().some((a) => ((a as CSSAnimation).animationName ?? '').startsWith('kit-tile-flip-front') && a.playState === 'running')),
                true,
            );
        });

        await page.getByRole('button', { name: 'Open field A1' }).click();
        await expect(page.getByTestId('field-A1')).toHaveAttribute('data-state', 'open');
        await page.getByRole('button', { name: 'Open field A2' }).click();

        await expect(page.getByTestId('field-A2')).toHaveAttribute('data-state', 'open');
        await expect(page.getByTestId('field-A1')).toHaveAttribute('data-state', 'open');
        // The second click really landed while the first tile was still turning.
        expect(await page.evaluate(() => (window as unknown as { __flipAtClick: boolean[] }).__flipAtClick)).toEqual([false, true]);
        await expect(page.getByRole('button', { name: 'Guess column A', exact: true }).getByTestId('worth')).toHaveText('4');
    });

    test('a solved column cascades its four tiles: staggered starts, transform and opacity only', async ({ page }) => {
        await page.addInitScript(() => {
            const w = window as unknown as { __flips: { id: string; t: number; keys: string[] }[] };
            w.__flips = [];
            document.addEventListener(
                'animationstart',
                (e) => {
                    if (!e.animationName.startsWith('kit-tile-flip-front')) return;
                    const el = e.target as Element;
                    const keys = new Set<string>();
                    for (const a of el.getAnimations()) {
                        for (const kf of (a.effect as KeyframeEffect).getKeyframes()) Object.keys(kf).forEach((k) => keys.add(k));
                    }
                    w.__flips.push({ id: el.closest('[data-testid^="field-"]')?.getAttribute('data-testid') ?? '', t: performance.now(), keys: [...keys] });
                },
                true,
            );
        });
        await openRound(page);
        const puzzle = await openA1(page);

        // Let the A1 flip end, then forget it.
        await expect
            .poll(() => page.evaluate(() => document.getAnimations().filter((a) => ((a as CSSAnimation).animationName ?? '').startsWith('kit-tile-flip')).length))
            .toBe(0);
        await page.evaluate(() => ((window as unknown as { __flips: unknown[] }).__flips.length = 0));

        await page.getByRole('button', { name: 'Guess column A', exact: true }).click();
        await page.getByTestId('dock').getByLabel('Column A', { exact: true }).fill(puzzle.columns[0].typed);
        await page.getByRole('button', { name: 'Guess', exact: true }).click();
        await expect(page.getByText(`Right, it’s ${puzzle.columns[0].answer}! +5.`)).toBeVisible();

        for (const i of [1, 2, 3, 4]) await expect(page.getByTestId(`field-A${i}`)).toHaveAttribute('data-state', 'right');
        // The clues of the column are the tiles' texts.
        for (const i of [1, 2, 3, 4]) await expect(page.getByTestId(`field-A${i}`)).toContainText(puzzle.columns[0].clues[i - 1]);

        await expect.poll(() => page.evaluate(() => (window as unknown as { __flips: unknown[] }).__flips.length)).toBe(4);
        const flips = await page.evaluate(() => (window as unknown as { __flips: { id: string; t: number; keys: string[] }[] }).__flips);

        expect(flips.map((f) => f.id)).toEqual(['field-A1', 'field-A2', 'field-A3', 'field-A4']);
        for (let k = 1; k < flips.length; k++) expect(flips[k].t, `tile ${k + 1} starts after tile ${k}`).toBeGreaterThan(flips[k - 1].t + 20);
        expect(flips[3].t - flips[0].t).toBeGreaterThan(120);

        const allowed = ['offset', 'computedOffset', 'easing', 'composite', 'transform', 'opacity'];
        for (const f of flips) expect(f.keys.filter((k) => !allowed.includes(k)), `${f.id} keyframe keys`).toEqual([]);
    });
});

/**
 * A single play of Associations whose puzzle has a player column with a family name, with field A1 open. A puzzle
 * without one (clubs or stadiums as answers, the hand-written two) is finished through the API and a new play is
 * started, at most 20 times.
 */
async function openFamilyNamePuzzle(page: Page): Promise<{ puzzle: Puzzle; index: number; family: string }> {
    const seen: string[] = [];
    for (let attempt = 0; attempt < 20; attempt++) {
        const game = await startSingle(page, 'Associations');
        const puzzle = await associationsPuzzle(page);
        const index = puzzle.columns.findIndex((c) => c.family !== undefined);
        if (index >= 0) return { puzzle, index, family: puzzle.columns[index].family! };
        seen.push(puzzle.key);
        expect((await apiCall(page, 'POST', `/games/${game.id}/finish`)).status, `finish of play ${game.id}`).toBe(200);
        // The nav's Games entry is hidden on a play page below 1024 px.
        await page.goto('/');
    }
    throw new Error(`no puzzle with a player's family name in 20 plays: ${seen.join(', ')}`);
}

test.describe('generated puzzles', () => {
    test('a player column accepts the family name', async ({ page }) => {
        test.setTimeout(180_000);
        await register(page);
        const { puzzle, index, family } = await openFamilyNamePuzzle(page);
        const letter = LETTERS[index];
        const column = puzzle.columns[index];
        expect(family, 'the family name is shorter than the shown name').not.toBe(column.answer);

        await guessAssociation(page, letter, family);
        await expect(page.getByText(`Right, it’s ${column.answer}! +5.`)).toBeVisible();

        // The round has 4 columns of 4 clues: the solved one shows its four, every other field opens.
        for (const [k, l] of LETTERS.entries()) {
            for (let i = 1; i <= 4; i++) {
                const closed = page.getByRole('button', { name: `Open field ${l}${i}` });
                if (k !== index && !(l === 'A' && i === 1)) await closed.click();
                await expect(closed).toHaveCount(0);
                await expect(page.getByTestId(`field-${l}${i}`)).toContainText(puzzle.columns[k].clues[i - 1]);
            }
        }
    });

    test('no difficulty or tag reaches the board', async ({ page }) => {
        // Every API answer of the page from the first load on, read as it arrives.
        const answers: Promise<{ call: string; body: string }>[] = [];
        page.on('response', (r: Response) => {
            const path = new URL(r.url()).pathname;
            if (!path.startsWith('/api/') || r.status() === 204) return;
            const call = `${r.request().method()} ${path} ${r.status()}`;
            answers.push(r.text().then((body) => ({ call, body })));
        });
        await register(page);
        const game = await startSingle(page, 'Associations');
        const puzzle = await associationsPuzzle(page);
        // The whole page, so the board and its status, dock and side panel too.
        const clean = async (when: string) => expect(await page.locator('body').innerText(), when).not.toMatch(/difficulty/i);
        await clean('with one field open');

        await page.getByRole('button', { name: 'Open field B1' }).click();
        await expect(page.getByRole('button', { name: 'Open field B1' })).toHaveCount(0);
        await guessAssociation(page, 'B', 'Nobody At All');
        await expect(page.getByText('“Nobody At All” is wrong.')).toBeVisible();
        await guessAssociation(page, 'F', puzzle.final);
        await expect(status(page)).toHaveText(/^Solved, \d+ points$/);
        await expect(page.getByTestId('association-final')).toContainText(puzzle.final);
        await clean('with the round solved');
        await page.getByRole('button', { name: 'See your result' }).click();
        await expect(page.getByTestId('final-score')).toBeVisible();
        await clean('at Full Time');

        const read = await Promise.all(answers);
        const calls = read.map((a) => a.call);
        for (const expected of [
            'POST /api/single-games 201',
            `POST /api/games/${game.id}/associations/open 200`,
            `POST /api/games/${game.id}/associations/guess 200`,
        ]) {
            expect(calls, 'the API answers that were checked').toContain(expected);
        }
        for (const { call, body } of read) {
            expect(body, call).not.toContain('"difficulty"');
            expect(body, call).not.toContain('"tags"');
        }
    });
});
