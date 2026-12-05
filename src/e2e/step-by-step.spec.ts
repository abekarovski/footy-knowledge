import type { Locator, Page } from '@playwright/test';
import { apiCall, DATA, expect, expectSingleLoaded, kickOff, register, status, stepGuess, stepPuzzle, stepTagNames, tab, test, type StepPuzzle } from './support';

// The Step by Step board of issue #13 (stage 4): a ladder of seven clue cards on the stage, and everything the player
// types or taps in the dock: the "Your guess" input, "Next step" / "Give up" and, once the round is over, the result
// plate with its "Next: …" button. Tried guesses are chips (in the side panel from 1024 px, else in the dock's chip
// row), the worth counter rolls down as steps open. game.spec.ts keeps the rules (scores, texts, one guess per step);
// this file is what the redesign adds. chromium and mobile run it with reduced motion; the last block turns motion on.

const FULL = { viewport: { width: 1280, height: 800 }, hasTouch: false };
const PHONE = { viewport: { width: 390, height: 844 }, hasTouch: true };
const NARROW = { viewport: { width: 360, height: 640 }, hasTouch: true };

/** A fresh player on Step by Step. */
async function openSteps(page: Page): Promise<void> {
    await register(page);
    await kickOff(page);
    await tab(page, 'Step by Step');
    await expect(page.getByTestId('clue')).toHaveCount(1);
}

/** The worth the status line names: "Step 3 · worth 16". */
async function statusWorth(page: Page): Promise<string> {
    const head = (await status(page).textContent()) ?? '';
    const match = /worth (\d+)/.exec(head);
    expect(match, `status head "${head}"`).not.toBeNull();
    return match![1];
}

/** A wrong guess on the current step. */
async function guessWrong(page: Page, text = 'Nobody At All'): Promise<void> {
    await page.getByLabel('Your guess').fill(text);
    await page.getByTestId('dock').getByRole('button', { name: 'Guess' }).click();
    await expect(page.getByTestId('tried').last()).toHaveText(text);
}

test.describe('ladder and dock', () => {
    test.use(PHONE);

    test('the ladder has seven cards; only the opened steps carry a clue', async ({ page }) => {
        await openSteps(page);
        const board = page.getByTestId('board');

        await expect(board.getByTestId('step-card')).toHaveCount(7);
        await expect(board.getByTestId('clue')).toHaveCount(1);
        await expect(board.getByTestId('step-card').first()).toHaveAttribute('data-state', 'current');
        await expect(board.getByTestId('step-card').nth(1)).toHaveAttribute('data-state', 'locked');

        for (let step = 2; step <= 7; step++) {
            await page.getByTestId('dock').getByRole('button', { name: 'Next step' }).click();
            await expect(status(page)).toHaveText(new RegExp(`^Step ${step} · `));
            await expect(board.getByTestId('clue')).toHaveCount(step);
            await expect(board.getByTestId('step-card').nth(step - 1)).toHaveAttribute('data-state', 'current');
            await expect(board.getByTestId('step-card').nth(step - 2)).toHaveAttribute('data-state', 'open');
            // Every card names its points; a locked one names its step.
            if (step < 7) await expect(board.getByTestId('step-card').nth(step)).toContainText(`Step ${step + 1}`);
        }
        await expect(board.getByTestId('step-card')).toHaveCount(7);
    });

    test('the guess input is in the dock, not on the stage, and goes away once the step is guessed', async ({ page }) => {
        await openSteps(page);
        const dock = page.getByTestId('dock');

        await expect(dock.getByLabel('Your guess')).toBeVisible();
        await expect(page.getByTestId('stage').getByRole('textbox')).toHaveCount(0);
        await expect(page.getByTestId('stage').getByRole('button')).toHaveCount(0);
        await expect(page.getByTestId('stage').getByTestId('status-head')).toHaveCount(0);

        await guessWrong(page);
        // Removed, not hidden: game.spec.ts counts it.
        await expect(page.getByLabel('Your guess')).toHaveCount(0);
        await expect(page.getByRole('textbox')).toHaveCount(0);
        await expect(page.getByText('You’ve guessed on this step. Open the next one.')).toBeVisible();

        await dock.getByRole('button', { name: 'Next step' }).click();
        await expect(status(page)).toHaveText(/^Step 2 · /);
        await expect(dock.getByLabel('Your guess')).toBeVisible();
    });

    test('"Next step" is in the dock; Give up replaces it on the last step', async ({ page }) => {
        await openSteps(page);
        const dock = page.getByTestId('dock');

        await expect(dock.getByRole('button', { name: 'Next step' })).toBeVisible();
        await expect(page.getByTestId('stage').getByRole('button', { name: 'Next step' })).toHaveCount(0);
        for (let step = 2; step <= 7; step++) await dock.getByRole('button', { name: 'Next step' }).click();
        await expect(status(page)).toHaveText(/^Step 7 · /);
        await expect(dock.getByRole('button', { name: 'Next step' })).toHaveCount(0);
        await dock.getByRole('button', { name: 'Give up' }).click();
        await expect(status(page)).toHaveText('Not solved');
        await expect(page.getByText('No points this round.')).toBeVisible();
        await expect(page.getByTestId('steps-answer')).toHaveText(/\S/);
        await expect(page.getByTestId('board').getByTestId('clue')).toHaveCount(7);
        await expect(dock.getByRole('button', { name: 'Next: Associations' })).toBeVisible();
    });

    test('the worth counter shows the worth of the status line and ticks down with every step', async ({ page }) => {
        await openSteps(page);
        const worth = page.getByTestId('steps-worth');

        await expect(worth).toHaveText('20');
        expect(await statusWorth(page)).toBe('20');
        const seen = ['20'];
        for (let step = 2; step <= 7; step++) {
            await page.getByRole('button', { name: 'Next step' }).click();
            await expect(status(page)).toHaveText(new RegExp(`^Step ${step} · `));
            const now = await statusWorth(page);
            await expect(worth).toHaveText(now);
            seen.push(now);
        }
        expect(seen).toEqual(['20', '18', '16', '14', '12', '10', '8']);
    });

    test('with the guess endpoint slow, the Guess button shows busy and repeats are ignored', async ({ page }) => {
        await openSteps(page);
        let guesses = 0;
        await page.route('**/steps/guess', async (route) => {
            guesses++;
            await new Promise((done) => setTimeout(done, 1500));
            await route.continue();
        });

        await page.getByLabel('Your guess').fill('Nobody At All');
        const button = page.getByTestId('dock').getByRole('button', { name: 'Guess' });
        await button.click();
        await expect(button).toHaveAttribute('aria-busy', 'true', { timeout: 100 });
        await button.click({ force: true });
        await expect(page.getByTestId('tried')).toHaveText(['Nobody At All']);
        await expect(page.getByLabel('Your guess')).toHaveCount(0);
        expect(guesses).toBe(1);
    });

    test('with the next-step endpoint slow, "Next step" shows busy', async ({ page }) => {
        await openSteps(page);
        await page.route('**/steps/next', async (route) => {
            await new Promise((done) => setTimeout(done, 1500));
            await route.continue();
        });

        const button = page.getByTestId('dock').getByRole('button', { name: 'Next step' });
        await button.click();
        await expect(button).toHaveAttribute('aria-busy', 'true', { timeout: 100 });
        await expect(status(page)).toHaveText(/^Step 2 · /);
        await expect(page.getByTestId('clue')).toHaveCount(2);
    });

    test('a right guess ends the round: the answer card, the result plate and the next round in the dock', async ({ page }) => {
        await openSteps(page);
        const puzzle = await stepPuzzle(page);
        expect(await statusWorth(page)).toBe('20');

        await page.getByLabel('Your guess').fill(stepGuess(puzzle));
        await page.getByTestId('dock').getByRole('button', { name: 'Guess' }).click();

        await expect(status(page)).toHaveText('+20 points');
        await expect(page.getByTestId('status-head')).toHaveCount(1);
        await expect(page.getByTestId('board').getByTestId('steps-answer')).toHaveText(puzzle.answer);
        await expect(page.getByTestId('board').getByTestId('clue')).toHaveCount(7);
        await expect(page.getByText('Solved on step 1.')).toBeVisible();
        await expect(page.getByTestId('dock').getByRole('button', { name: 'Next: Associations' })).toBeVisible();
        await expect(page.getByLabel('Your guess')).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Next step' })).toHaveCount(0);
        await expect(page.getByTestId('steps-answer')).toHaveCount(1);
    });

    test('there is no steps-answer while the round is open', async ({ page }) => {
        await openSteps(page);
        await expect(page.getByTestId('steps-answer')).toHaveCount(0);
        await guessWrong(page);
        await expect(page.getByTestId('steps-answer')).toHaveCount(0);
    });
});

/** The view of a Step by Step round as the game API answers it. */
interface StepsGame {
    id: number;
    rounds: { steps: { view: { clues: string[]; answer: string | null } } };
}

/**
 * A fresh player in a single play of Step by Step on a generated player puzzle that has a family name among its extra
 * aliases. The server picks at random, so plays are started (each one ends the one before) until it is such a puzzle.
 */
async function openGeneratedPlayer(page: Page): Promise<{ id: number; puzzle: StepPuzzle }> {
    await register(page);
    for (let attempt = 0; attempt < 30; attempt++) {
        const started = await apiCall<StepsGame>(page, 'POST', '/single-games', { game: 'steps' });
        expect(started.status, 'POST /api/single-games').toBe(201);
        const first = started.json.rounds.steps.view.clues[0];
        const puzzle = DATA.steps.find((p) => p.steps[0] === first);
        expect(puzzle, `Step by Step puzzle starting "${first}"`).toBeTruthy();
        if (puzzle!.generated && puzzle!.kind === 'player' && puzzle!.aliases.length > 0) {
            await page.goto('/games/steps/play');
            await expectSingleLoaded(page, 'Step by Step');
            await expect(page.getByTestId('clue')).toHaveText([first]);
            return { id: started.json.id, puzzle: puzzle! };
        }
    }
    throw new Error('30 Step by Step plays and none on a generated player puzzle with a family name');
}

/** Opens the next clue; the status line then names this step. */
async function openStep(page: Page, step: number): Promise<void> {
    await page.getByTestId('dock').getByRole('button', { name: 'Next step' }).click();
    await expect(status(page)).toHaveText(new RegExp(`^Step ${step} · `));
}

/** Every text under `root`, hidden ones and labels too, without the opened clues' own texts. */
async function textsBesideClues(root: Locator): Promise<string> {
    return root.evaluate((el) => {
        const copy = el.cloneNode(true) as Element;
        copy.querySelectorAll('[data-testid="clue"], script, style').forEach((n) => n.remove());
        const found: string[] = [];
        const walker = document.createTreeWalker(copy, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) found.push(walker.currentNode.textContent ?? '');
        for (const node of [copy, ...copy.querySelectorAll('*')]) {
            for (const name of ['aria-label', 'title', 'alt', 'placeholder']) found.push(node.getAttribute(name) ?? '');
        }
        return found.join('\n');
    });
}

/** The words of `wanted` that `text` holds as whole words or phrases, in any letter case. */
function wholeWordsIn(text: string, wanted: string[]): string[] {
    const escape = (word: string) => word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    return wanted.filter((word) => new RegExp(`(^|[^\\p{L}\\p{N}])${escape(word)}($|[^\\p{L}\\p{N}])`, 'iu').test(text));
}

/**
 * While the round is open: no difficulty label anywhere on the page, no tag name (the answer is one) on the board or in
 * the dock beyond what the opened clues say, and a game answer without difficulty, tags or the answer.
 */
async function expectNothingGivenAway(page: Page, id: number, puzzle: StepPuzzle, step: number): Promise<void> {
    await expect(page.getByTestId('clue')).toHaveCount(step);
    await expect(page.getByTestId('steps-answer')).toHaveCount(0);

    const body = await textsBesideClues(page.locator('body'));
    expect(wholeWordsIn(body, ['Difficulty', 'Easy', 'Medium', 'Hard']), `difficulty labels on step ${step}`).toEqual([]);
    const round = `${await textsBesideClues(page.getByTestId('board'))}\n${await textsBesideClues(page.getByTestId('dock'))}`;
    const tags = stepTagNames(puzzle);
    expect(tags).toContain(puzzle.answer);
    expect(wholeWordsIn(round, tags), `tag names on step ${step}`).toEqual([]);

    const game = await apiCall<StepsGame>(page, 'GET', `/games/${id}`);
    expect(game.status, `GET /api/games/${id}`).toBe(200);
    expect(Object.keys(game.json.rounds.steps.view).sort()).toEqual(
        ['answer', 'clues', 'done', 'guessed_this_step', 'points', 'step', 'step_points', 'steps', 'tried', 'win', 'worth'],
    );
    expect(game.json.rounds.steps.view.answer).toBeNull();
    expect(game.json.rounds.steps.view.clues).toEqual(puzzle.steps.slice(0, step));
    const raw = JSON.stringify(game.json);
    expect(raw).not.toContain('"difficulty"');
    expect(raw).not.toContain('"tags"');
    expect(raw).not.toContain(puzzle.answer);
}

test.describe('generated player puzzles', () => {
    test.use(PHONE);

    test('the seven clues open one by one and the family name is accepted', async ({ page }) => {
        const { puzzle } = await openGeneratedPlayer(page);
        const family = puzzle.aliases[0];
        // A part of the name, not the whole of it.
        expect(puzzle.answer).toContain(family);
        expect(family).not.toBe(puzzle.answer);

        const clues = page.getByTestId('board').getByTestId('clue');
        await expect(clues).toHaveText(puzzle.steps.slice(0, 1));
        for (let step = 2; step <= 7; step++) {
            await openStep(page, step);
            await expect(clues).toHaveText(puzzle.steps.slice(0, step));
        }

        await page.getByLabel('Your guess').fill(family);
        await page.getByTestId('dock').getByRole('button', { name: 'Guess' }).click();
        await expect(status(page)).toHaveText('+8 points');
        await expect(page.getByText('Solved on step 7.')).toBeVisible();
        await expect(page.getByTestId('steps-answer')).toHaveText(puzzle.answer);
    });

    test('before the reveal nothing shows the difficulty or a tag, on the page or in the game answer', async ({ page }) => {
        const { id, puzzle } = await openGeneratedPlayer(page);
        await expectNothingGivenAway(page, id, puzzle, 1);
        for (let step = 2; step <= 7; step++) {
            await openStep(page, step);
            await expectNothingGivenAway(page, id, puzzle, step);
        }
    });
});

test.describe('tried guesses on a wide screen', () => {
    test.use(FULL);

    test('they are chips in the side panel, rendered once', async ({ page }) => {
        await openSteps(page);
        await guessWrong(page, 'Nobody At All');

        const side = page.locator('#side-tried');
        await expect(side.getByTestId('tried')).toHaveText(['Nobody At All']);
        await expect(page.getByTestId('tried')).toHaveCount(1);
        await expect(page.getByTestId('dock').getByTestId('tried')).toHaveCount(0);
        await expect(page.getByTestId('stage').getByTestId('tried')).toHaveCount(0);

        await page.getByRole('button', { name: 'Next step' }).click();
        await guessWrong(page, 'Somebody Else');
        await expect(side.getByTestId('tried')).toHaveText(['Nobody At All', 'Somebody Else']);
        await expect(page.getByTestId('tried')).toHaveCount(2);
    });

    test('the three columns: round list, board and side panel, with the input in the dock under the board', async ({ page }) => {
        await openSteps(page);
        await expect(page.getByTestId('round-list')).toBeVisible();
        await expect(page.getByTestId('board')).toBeVisible();
        await expect(page.getByTestId('side-panel')).toBeVisible();
        await expect(page.getByTestId('dock').getByLabel('Your guess')).toBeVisible();
        await expect(page.getByTestId('step-card')).toHaveCount(7);
    });
});

test.describe('tried guesses on a phone', () => {
    test.use(PHONE);

    test('they are chips in the dock row, rendered once', async ({ page }) => {
        await openSteps(page);
        await guessWrong(page, 'Nobody At All');

        const row = page.getByTestId('dock').locator('#dock-tried');
        await expect(row.getByTestId('tried')).toHaveText(['Nobody At All']);
        await expect(page.getByTestId('tried')).toHaveCount(1);
        await expect(page.getByTestId('stage').getByTestId('tried')).toHaveCount(0);

        await page.getByRole('button', { name: 'Next step' }).click();
        await guessWrong(page, 'Somebody Else');
        await expect(row.getByTestId('tried')).toHaveText(['Nobody At All', 'Somebody Else']);
        await expect(page.getByTestId('tried')).toHaveCount(2);
    });

    test('the document does not scroll at 390x844 and the board keeps its box when the input is focused', async ({ page }) => {
        await openSteps(page);
        for (let step = 2; step <= 4; step++) await page.getByRole('button', { name: 'Next step' }).click();
        await expect(page.getByTestId('clue')).toHaveCount(4);

        const scrolls = () => page.evaluate(() => document.documentElement.scrollHeight - window.innerHeight);
        expect(await scrolls()).toBeLessThanOrEqual(0);
        const before = await page.getByTestId('board').boundingBox();
        await page.getByLabel('Your guess').focus();
        const after = await page.getByTestId('board').boundingBox();
        expect(after).toEqual(before);
        expect(await scrolls()).toBeLessThanOrEqual(0);
    });
});

test.describe('narrow screen', () => {
    test.use(NARROW);

    test('nothing overflows sideways at 360x640 with all seven clues open, and the dock stays visible', async ({ page }) => {
        await openSteps(page);
        for (let step = 2; step <= 7; step++) await page.getByRole('button', { name: 'Next step' }).click();
        await expect(page.getByTestId('clue')).toHaveCount(7);
        await guessWrong(page, 'A very long wrong guess that is forty ch');

        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        expect(overflow).toBeLessThanOrEqual(0);
        const box = await page.getByTestId('board').boundingBox();
        expect(box!.x).toBeGreaterThanOrEqual(0);
        expect(box!.x + box!.width).toBeLessThanOrEqual(360);
        await expect(page.getByTestId('dock')).toBeVisible();
        // Every card is reachable: the stage's scroller scrolls when the ladder is taller than the room.
        await page.getByTestId('step-card').last().scrollIntoViewIfNeeded();
        await expect(page.getByTestId('step-card').last()).toBeVisible();
        const dockBox = await page.getByTestId('dock').boundingBox();
        expect(dockBox!.y + dockBox!.height).toBeLessThanOrEqual(640);
    });
});

/** How far the card of the current step (of the solved one once the round is won) is outside the stage's scroller. */
function cardOutside(page: Page): Promise<{ above: number; below: number }> {
    return page.getByTestId('stage-scroll').evaluate((scroller) => {
        const card = scroller.querySelector('[data-testid="step-card"]:is([data-state="current"], [data-state="right"])')!;
        const c = card.getBoundingClientRect();
        const s = scroller.getBoundingClientRect();
        return { above: Math.max(0, s.top - c.top - 0.5), below: Math.max(0, c.bottom - s.bottom - 0.5) };
    });
}

async function expectCardInView(page: Page, label: string): Promise<void> {
    await expect.poll(() => cardOutside(page), { message: label }).toEqual({ above: 0, below: 0 });
}

/** Scrolls the stage's scroller to its top or its end and answers where it landed. */
function scrollStage(page: Page, to: 'top' | 'end'): Promise<number> {
    return page.getByTestId('stage-scroll').evaluate((el, to) => {
        el.scrollTop = to === 'top' ? 0 : el.scrollHeight;
        return el.scrollTop;
    }, to);
}

/** Presses a dock button without Playwright scrolling it into view first, so only the board moves the scroller. */
async function pressInDock(page: Page, name: string): Promise<void> {
    await page
        .getByTestId('dock')
        .getByRole('button', { name })
        .evaluate((button: HTMLElement) => button.click());
}

// #73: the dock follows the board in the stage's scroller, which is what has to bring the current card into view.
// Only the lowest screen has cards below its first view; 390x560 holds all seven when the scroller is at the top.
test.describe('current card below the first view of an 844x390 screen', () => {
    test.use({ viewport: { width: 844, height: 390 }, hasTouch: true });

    test('a step opened with the scroller at the top brings the card up from below', async ({ page }) => {
        await openSteps(page);
        await expect(page.getByTestId('round-intro')).toHaveCount(0);
        for (let step = 2; step <= 7; step++) {
            expect(await scrollStage(page, 'top')).toBe(0);
            await pressInDock(page, 'Next step');
            await expect(status(page)).toHaveText(new RegExp(`^Step ${step} · `));
            await expectCardInView(page, `step ${step}`);
        }
        // The last card is not on the first screen: the scroller had to move for it.
        expect(await page.getByTestId('stage-scroll').evaluate((el) => el.scrollTop)).toBeGreaterThan(0);

        // The board put on the screen again (another round and back) opens on the current card too.
        await tab(page, 'Quickfire');
        await expect(page.getByTestId('question')).toBeVisible();
        await scrollStage(page, 'top');
        await tab(page, 'Step by Step');
        await expect(page.getByTestId('clue')).toHaveCount(7);
        await expectCardInView(page, 'step 7 after coming back');
    });
});

for (const viewport of [
    { width: 390, height: 560 },
    { width: 844, height: 390 },
]) {
    test.describe(`current card on a short ${viewport.width}x${viewport.height} screen`, () => {
        test.use({ viewport, hasTouch: true });

        test('a step opened from the dock at the end of the scroller brings the card down from above', async ({ page }) => {
            await openSteps(page);
            await expect(page.getByTestId('round-intro')).toHaveCount(0);
            expect(await scrollStage(page, 'end'), 'the board and the dock are taller than the screen').toBeGreaterThan(0);
            expect((await cardOutside(page)).above, 'the first card is off the screen from the end').toBeGreaterThan(0);
            await pressInDock(page, 'Next step');
            await expect(status(page)).toHaveText(/^Step 2 · /);
            await expectCardInView(page, 'step 2');
        });

        test('a wrong guess leaves the player at the dock; a right one shows the card it was solved on', async ({ page }) => {
            await openSteps(page);
            await expect(page.getByTestId('round-intro')).toHaveCount(0);
            const puzzle = await stepPuzzle(page);

            await page.getByLabel('Your guess').fill('Nobody At All');
            await scrollStage(page, 'end');
            await pressInDock(page, 'Guess');
            await expect(page.getByTestId('tried')).toHaveText(['Nobody At All']);
            await expect(page.getByTestId('status-head')).toBeInViewport({ ratio: 1 });

            await pressInDock(page, 'Next step');
            await expect(status(page)).toHaveText(/^Step 2 · /);
            await page.getByLabel('Your guess').fill(stepGuess(puzzle));
            await scrollStage(page, 'end');
            await pressInDock(page, 'Guess');
            await expect(status(page)).toHaveText('+18 points');
            await expectCardInView(page, 'the solved card');
        });
    });
}

test.describe('motion on', () => {
    test.use({ ...PHONE, reducedMotion: 'no-preference' });

    test('the worth counter rolls down and the new card comes in with a transform and opacity animation', async ({ page }) => {
        await page.clock.install();
        await openSteps(page);
        await expect(page.getByTestId('round-intro')).toHaveCount(0);
        await page.evaluate(() => {
            const w = window as unknown as { __anims: string[] };
            w.__anims = [];
            document.addEventListener('animationstart', (e) => w.__anims.push((e as AnimationEvent).animationName), true);
        });
        await page.clock.pauseAt(new Date(Date.now() + 60_000));

        await page.getByRole('button', { name: 'Next step' }).click();
        await expect(page.getByTestId('steps-worth')).toHaveAttribute('data-roll', 'down');
        await expect(page.getByTestId('clue')).toHaveCount(2);
        // animationstart is dispatched with the next rendering update, after the new card is already in the DOM.
        await expect
            .poll(() => page.evaluate(() => (window as unknown as { __anims: string[] }).__anims.some((n) => n.startsWith('steps-card'))))
            .toBe(true);

        // Only transform and opacity animate on the card.
        const props = await page.getByTestId('step-card').nth(1).evaluate((el) =>
            el.getAnimations().flatMap((a) => (a.effect as KeyframeEffect).getKeyframes().flatMap((k) => Object.keys(k))),
        );
        for (const p of new Set(props)) expect(['offset', 'computedOffset', 'easing', 'composite', 'transform', 'opacity']).toContain(p);

        await page.clock.runFor(1000);
        await expect(page.getByTestId('steps-worth')).not.toHaveAttribute('data-roll', /.+/);
        await expect(page.getByTestId('steps-worth')).toHaveText('18');
    });
});
