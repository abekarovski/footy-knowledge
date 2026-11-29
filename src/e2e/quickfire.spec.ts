import type { Page } from '@playwright/test';
import { expect, kickOff, quickfireOption, quickfireQuestion, register, status, tab, test } from './support';

// The Quickfire board (issue #13): ten dots, the question card, four stacked options, Skip in the dock, and the
// 2200 ms answer pause shown as a draining bar. Points flights are covered by motion.spec.ts.

const PAUSE_MS = 2200;

/** A new account with a game, on Quickfire at question 1. */
async function onQuickfire(page: Page): Promise<void> {
    await register(page);
    await kickOff(page);
    await tab(page, 'Quickfire');
    await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText('Question 1 of 10');
}

function dots(page: Page) {
    return page.getByTestId('quickfire-dot');
}

function states(page: Page): Promise<(string | null)[]> {
    return dots(page).evaluateAll((els) => els.map((e) => e.getAttribute('data-state')));
}

/** The horizontal scale of the drain bar right now (1 full, 0 empty). */
function drainScale(page: Page): Promise<number> {
    return page.getByTestId('quickfire-drain').evaluate((el) => {
        const t = getComputedStyle(el).transform;
        return t === 'none' ? 1 : new DOMMatrix(t).a;
    });
}

/** The drain proof, with the clock under the test's control: the bar takes PAUSE_MS, the next question follows it. */
async function drainsOverTheAnswerPause(page: Page): Promise<void> {
    await page.clock.install();
    await onQuickfire(page);
    // Let the round intro (if it shows) go by, then freeze the page's clock.
    await expect(page.getByTestId('round-intro')).toHaveCount(0);
    const now = await page.evaluate(() => Date.now());
    await page.clock.pauseAt(now + 500);

    const q = await quickfireQuestion(page);
    await quickfireOption(page, q.options[q.answer]).click();
    await expect(status(page)).toHaveText('Right, +10');

    // (Not toBeVisible: a drained bar is scaled to no width.)
    const drain = page.getByTestId('quickfire-drain');
    await expect(drain).toHaveCount(1);
    // The bar is a transform animation of exactly PAUSE_MS, scaleX from full to empty.
    const timing = await drain.evaluate((el) =>
        el.getAnimations().map((a) => ({
            duration: Number((a.effect as KeyframeEffect).getTiming().duration),
            keys: (a.effect as KeyframeEffect).getKeyframes().flatMap((k) => Object.keys(k).filter((p) => !['offset', 'computedOffset', 'easing', 'composite'].includes(p))),
        })),
    );
    expect(timing).toHaveLength(1);
    expect(timing[0].duration).toBe(PAUSE_MS);
    expect(new Set(timing[0].keys)).toEqual(new Set(['transform']));
    const early = await drainScale(page);
    expect(early).toBeGreaterThan(0.5);
    await page.waitForTimeout(900);
    const later = await drainScale(page);
    expect(later, 'the bar has drained').toBeLessThan(early - 0.2);
    expect(later).toBeGreaterThan(0);

    // The question stays up for the whole pause and is replaced right after it.
    await page.clock.runFor(PAUSE_MS - 1);
    await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText('Question 1 of 10');
    await expect(drain).toHaveCount(1);
    await page.clock.runFor(1);
    await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText('Question 2 of 10');
    await expect(drain).toHaveCount(0);
    await expect(status(page)).toHaveText('Question 2 of 10');
}

test.describe('Quickfire board', () => {
    test('ten dots start empty and show right, skipped and wrong as the answers come in', async ({ page }) => {
        await onQuickfire(page);
        await expect(dots(page)).toHaveCount(10);
        expect(await states(page)).toEqual(Array(10).fill('empty'));

        // Right.
        let q = await quickfireQuestion(page);
        await quickfireOption(page, q.options[q.answer]).click();
        await expect(dots(page).nth(0)).toHaveAttribute('data-state', 'right');
        await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText('Question 2 of 10', { timeout: 15_000 });

        // Skipped.
        await page.getByRole('button', { name: 'Skip' }).click();
        await expect(dots(page).nth(1)).toHaveAttribute('data-state', 'skipped');
        await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText('Question 3 of 10', { timeout: 15_000 });

        // Wrong.
        q = await quickfireQuestion(page);
        await quickfireOption(page, q.options[(q.answer + 1) % 4]).click();
        await expect(dots(page).nth(2)).toHaveAttribute('data-state', 'wrong');

        expect(await states(page)).toEqual(['right', 'skipped', 'wrong', ...Array(7).fill('empty')]);
        // Every dot says what it is for a screen reader, not by colour alone.
        await expect(dots(page).nth(0)).toContainText('right');
        await expect(dots(page).nth(1)).toContainText('skipped');
        await expect(dots(page).nth(2)).toContainText('wrong');
    });

    test('a question card, four stacked options and Skip in the dock', async ({ page }) => {
        await onQuickfire(page);
        const card = page.getByTestId('question');
        await expect(card).toBeVisible();
        await expect(card.getByTestId('question-number')).toHaveText('Question 1 of 10');
        await expect(card.getByTestId('question-text')).not.toBeEmpty();

        const buttons = page.getByTestId('options').getByRole('button');
        await expect(buttons).toHaveCount(4);
        const boxes = await buttons.evaluateAll((els) => els.map((e) => e.getBoundingClientRect()).map((r) => ({ x: r.x, y: r.y, w: r.width, h: r.height })));
        for (let i = 0; i < 4; i++) {
            expect(boxes[i].h, `option ${i} height`).toBeGreaterThanOrEqual(48);
            expect(boxes[i].x, `option ${i} is in the column of option 0`).toBeCloseTo(boxes[0].x, 0);
            expect(boxes[i].w, `option ${i} is as wide as option 0`).toBeCloseTo(boxes[0].w, 0);
            if (i > 0) expect(boxes[i].y, `option ${i} sits below option ${i - 1}`).toBeGreaterThanOrEqual(boxes[i - 1].y + boxes[i - 1].h - 1);
        }
        // The card sits above the options.
        const cardBox = (await card.boundingBox())!;
        expect(cardBox.y + cardBox.height).toBeLessThanOrEqual(boxes[0].y + 1);

        // Skip lives in the dock, not on the stage.
        await expect(page.getByTestId('dock').getByRole('button', { name: 'Skip' })).toBeVisible();
        await expect(page.getByTestId('stage').getByRole('button', { name: 'Skip' })).toHaveCount(0);
        await expect(page.getByTestId('dock').getByTestId('status-head')).toHaveText('Question 1 of 10');
        await expect(page.getByTestId('dock').getByText('Pick an answer, or skip if you don’t know.')).toBeVisible();
        // The status line is the only one on screen.
        await expect(status(page)).toHaveCount(1);
    });

    test('right and wrong show an icon and a word, never colour alone', async ({ page }) => {
        await onQuickfire(page);
        const q = await quickfireQuestion(page);

        // Wrong: the chosen option is wrong, the right one is shown as right.
        const wrong = quickfireOption(page, q.options[(q.answer + 1) % 4]);
        await wrong.click();
        await expect(status(page)).toHaveText('Wrong, -5');
        const options = page.getByTestId('options');
        const wrongTile = options.locator('button[data-state="wrong"]');
        const rightTile = options.locator('button[data-state="right"]');
        await expect(wrongTile).toHaveCount(1);
        await expect(rightTile).toHaveCount(1);
        await expect(wrongTile).toContainText(q.options[(q.answer + 1) % 4]);
        await expect(rightTile).toContainText(q.options[q.answer]);
        await expect(wrongTile.locator('svg')).toHaveCount(1);
        await expect(rightTile.locator('svg')).toHaveCount(1);
        await expect(wrongTile).toContainText('Wrong');
        await expect(rightTile).toContainText('Right');
        await expect(page.getByTestId('dock').getByTestId('status-state')).toHaveText('Wrong');
        await expect(page.getByText(`The answer is ${q.options[q.answer]}.`)).toBeVisible();
        await expect(page.getByText('Next question coming up…')).toBeVisible();
        await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText('Question 2 of 10', { timeout: 15_000 });

        // Right.
        const q2 = await quickfireQuestion(page);
        await quickfireOption(page, q2.options[q2.answer]).click();
        await expect(status(page)).toHaveText('Right, +10');
        await expect(page.getByTestId('dock').getByTestId('status-state')).toHaveText('Right');
        await expect(options.locator('button[data-state="right"] svg')).toHaveCount(1);
        await expect(options.locator('button[data-state="wrong"]')).toHaveCount(0);
        await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText('Question 3 of 10', { timeout: 15_000 });

        // Skipped: the right option is still shown.
        const q3 = await quickfireQuestion(page);
        await page.getByRole('button', { name: 'Skip' }).click();
        await expect(status(page)).toHaveText('Skipped');
        await expect(options.locator('button[data-state="right"]')).toContainText(q3.options[q3.answer]);
        // While the answer shows there is nothing to skip (the button stays, so the dock keeps its height).
        await expect(page.getByRole('button', { name: 'Skip' })).toBeDisabled();
    });

    test('the tapped option is busy within 100 ms while the answer is on its way, and a second tap sends nothing', async ({ page }) => {
        await onQuickfire(page);
        const answers: string[] = [];
        await page.route('**/quickfire/answer', async (route) => {
            answers.push(route.request().postData() ?? '');
            await new Promise((done) => setTimeout(done, 1500));
            await route.continue();
        });
        const q = await quickfireQuestion(page);
        const tapped = quickfireOption(page, q.options[q.answer]);
        const other = quickfireOption(page, q.options[(q.answer + 1) % 4]);
        await tapped.click();
        await expect(tapped).toHaveAttribute('aria-busy', 'true', { timeout: 100 });
        await expect(other).not.toHaveAttribute('aria-busy', 'true');

        // Taps on the other option, on the tapped one and on Skip while it waits are ignored.
        await other.click();
        await tapped.click();
        await page.getByRole('button', { name: 'Skip' }).click();
        await expect(status(page)).toHaveText('Right, +10');
        expect(answers).toHaveLength(1);
        await expect(page.locator('[aria-busy="true"]')).toHaveCount(0);
    });

    test('Skip is busy within 100 ms while its request is on its way', async ({ page }) => {
        await onQuickfire(page);
        await page.route('**/quickfire/answer', async (route) => {
            await new Promise((done) => setTimeout(done, 1500));
            await route.continue();
        });
        const skip = page.getByRole('button', { name: 'Skip' });
        await skip.click();
        await expect(skip).toHaveAttribute('aria-busy', 'true', { timeout: 100 });
        await expect(status(page)).toHaveText('Skipped');
    });

    test('the answer shows for 2200 ms, drained by a bar, then the next question comes', async ({ page }) => {
        await drainsOverTheAnswerPause(page);
    });

    test.describe('with motion', () => {
        test.use({ reducedMotion: 'no-preference' });
        test('the drain and the next question hold with motion on', async ({ page }) => {
            await drainsOverTheAnswerPause(page);
        });
    });

    test('ten answers end the round with the score and the next round button', async ({ page }) => {
        // Skipped all ten: 0 points, no waiting for the pause between them with the clock in our hands.
        await page.clock.install();
        await onQuickfire(page);
        await expect(page.getByTestId('round-intro')).toHaveCount(0);
        for (let i = 0; i < 10; i++) {
            await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText(`Question ${i + 1} of 10`);
            await page.getByRole('button', { name: 'Skip' }).click();
            await expect(status(page)).toHaveText('Skipped');
            await page.clock.fastForward(PAUSE_MS);
        }
        await expect(status(page)).toHaveText('0 points');
        await expect(page.getByTestId('dock').getByText('0 of 10 right.')).toBeVisible();
        await expect(page.getByTestId('dock').getByRole('button', { name: 'Next: Step by Step' })).toBeVisible();
        await expect(page.getByTestId('question')).toHaveCount(0);
        expect(await states(page)).toEqual(Array(10).fill('skipped'));
    });

    test.describe('on a 360x640 phone', () => {
        test.use({ viewport: { width: 360, height: 640 }, hasTouch: true });

        test('nothing overflows, before and during an answer', async ({ page }) => {
            await onQuickfire(page);

            async function expectFits(label: string): Promise<void> {
                const m = await page.evaluate(() => {
                    const doc = document.documentElement;
                    const stage = document.querySelector('[data-testid="stage"]')!;
                    const board = document.querySelector('[data-testid="board"]')!;
                    const s = stage.getBoundingClientRect();
                    const inside = [...board.querySelectorAll('button, [data-testid="question"]')].map((e) => {
                        const r = e.getBoundingClientRect();
                        return { r: [r.left, r.top, r.right, r.bottom], h: r.height };
                    });
                    return {
                        scrollWidth: doc.scrollWidth,
                        innerWidth: window.innerWidth,
                        scrollHeight: doc.scrollHeight,
                        innerHeight: window.innerHeight,
                        boardScrollW: board.scrollWidth,
                        boardClientW: board.clientWidth,
                        stageScrollH: stage.scrollHeight,
                        stageClientH: stage.clientHeight,
                        stage: [s.left, s.top, s.right, s.bottom],
                        inside,
                    };
                });
                expect(m.scrollWidth, `${label}: page width`).toBeLessThanOrEqual(m.innerWidth);
                expect(m.scrollHeight, `${label}: page height`).toBeLessThanOrEqual(m.innerHeight);
                expect(m.boardScrollW, `${label}: board width`).toBeLessThanOrEqual(m.boardClientW);
                expect(m.stageScrollH, `${label}: the stage does not scroll or clip`).toBeLessThanOrEqual(m.stageClientH);
                for (const [i, e] of m.inside.entries()) {
                    expect(e.r[0], `${label}: element ${i} left`).toBeGreaterThanOrEqual(m.stage[0] - 0.5);
                    expect(e.r[2], `${label}: element ${i} right`).toBeLessThanOrEqual(m.stage[2] + 0.5);
                    expect(e.r[1], `${label}: element ${i} top`).toBeGreaterThanOrEqual(m.stage[1] - 0.5);
                    expect(e.r[3], `${label}: element ${i} bottom`).toBeLessThanOrEqual(m.stage[3] + 0.5);
                }
                for (const b of await page.getByTestId('options').getByRole('button').all()) {
                    expect((await b.boundingBox())!.height, `${label}: option height`).toBeGreaterThanOrEqual(48);
                }
            }

            await expectFits('question');
            const q = await quickfireQuestion(page);
            await quickfireOption(page, q.options[(q.answer + 1) % 4]).click();
            await expect(status(page)).toHaveText('Wrong, -5');
            await expectFits('answer shown');
            await expect(page.getByTestId('dock').getByRole('button', { name: 'Skip' })).toBeDisabled();
        });
    });
});
