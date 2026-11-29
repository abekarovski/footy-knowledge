import type { Page } from '@playwright/test';
import { bestWord, type Content, currentRound, DATA, expect, expectGameLoaded, kickOff, outOf, register, status, tab, test } from './support';

async function boardLetters(page: Page): Promise<string[]> {
    await page.getByRole('button', { name: 'Stop' }).click();
    await expect(status(page)).toHaveText('Make your word');
    return page.getByRole('button', { name: /^Letter [A-Z]$/ }).evaluateAll((els) => els.map((e) => (e.textContent ?? '').trim()));
}

async function playLongestWord(page: Page): Promise<number> {
    const word = bestWord(await boardLetters(page));
    expect(word.length).toBeGreaterThanOrEqual(7);
    await page.getByLabel('Your word').fill(word);
    await page.getByRole('button', { name: 'Lock in' }).click();

    await expect(status(page)).toHaveText(`+${word.length * 2} points`);
    await expect(page.getByTestId('your-word')).toHaveText(word);
    await expect(page.getByTestId('computer-word')).toHaveText(word);
    return word.length * 2;
}

async function connectionsSet(page: Page): Promise<Content['connections'][number]> {
    const title = (await page.getByTestId('connections-title').textContent())?.trim();
    const set = DATA.connections.find((s) => s.title === title);
    expect(set, `Connections set "${title}"`).toBeTruthy();
    return set!;
}

/** Links one pair: the item on the left, then its match on the right. */
async function link(page: Page, left: string, right: string): Promise<void> {
    const item = (side: 'left' | 'right', text: string) =>
        page.getByTestId(`connections-${side}`).getByRole('button').filter({ has: page.getByText(text, { exact: true }) });
    await item('left', left).click();
    await item('right', right).click();
}

async function playConnections(page: Page): Promise<void> {
    const set = await connectionsSet(page);
    for (const [k, [left, right]] of set.pairs.entries()) {
        await link(page, left, right);
        await expect(page.getByTestId('connections-left').getByTestId('connections-linked')).toHaveCount(k + 1);
    }
    await expect(status(page)).toHaveText('+20 points');
}

async function playQuickfire(page: Page, pick: (q: Content['quickfire'][number]) => number | null): Promise<void> {
    for (let i = 0; i < 10; i++) {
        const box = page.getByTestId('question');
        await expect(box.getByTestId('question-number')).toHaveText(`Question ${i + 1} of 10`, { timeout: 15_000 });
        const q = await quickfireQuestion(page);
        const option = pick(q);
        if (option === null) {
            await page.getByRole('button', { name: 'Skip' }).click();
        } else {
            await quickfireOption(page, q.options[option]).click();
        }
        await expect(page.getByText(`The answer is ${q.options[q.answer]}.`)).toBeVisible();
    }
}

async function quickfireQuestion(page: Page): Promise<Content['quickfire'][number]> {
    const text = ((await page.getByTestId('question').getByTestId('question-text').textContent()) ?? '').trim();
    const q = DATA.quickfire.find((x) => x.question === text);
    expect(q, `Quickfire question "${text}"`).toBeTruthy();
    return q!;
}

function quickfireOption(page: Page, text: string) {
    return page.getByTestId('options').getByRole('button', { name: text, exact: true });
}

async function stepPuzzle(page: Page): Promise<Content['steps'][number]> {
    const first = (await page.getByTestId('clue').first().textContent())?.trim();
    const puzzle = DATA.steps.find((p) => p.steps[0] === first);
    expect(puzzle, `Step by Step puzzle starting "${first}"`).toBeTruthy();
    return puzzle!;
}

async function associationsPuzzle(page: Page): Promise<Content['associations'][number]> {
    const closed = page.getByRole('button', { name: 'Open field A1' });
    await closed.click();
    // field-A1 is the closed button until the server answers, then the open field.
    await expect(closed).toHaveCount(0);
    const text = (await page.getByTestId('field-A1').textContent())?.trim();
    const puzzle = DATA.associations.find((p) => p.columns[0].clues[0] === text);
    expect(puzzle, `Associations puzzle with A1 "${text}"`).toBeTruthy();
    return puzzle!;
}

async function guessAssociation(page: Page, target: 'A' | 'B' | 'C' | 'D' | 'F', guess: string): Promise<void> {
    await page.getByRole('button', target === 'F' ? { name: 'Final answer' } : { name: `Guess column ${target}` }).click();
    await page.getByLabel(target === 'F' ? 'Final answer: what links all four?' : `Column ${target}`, { exact: true }).fill(guess);
    await page.getByRole('button', { name: 'Guess', exact: true }).click();
}

test('a perfect game scores every round, finishes and reaches the leaderboard and history', async ({ page }) => {
    test.setTimeout(180_000);
    const player = await register(page);
    await kickOff(page);

    const longest = await playLongestWord(page);

    await page.getByRole('button', { name: 'Next: Connections' }).click();
    await playConnections(page);

    await page.getByRole('button', { name: 'Next: Quickfire' }).click();
    await playQuickfire(page, (q) => q.answer);
    await expect(status(page)).toHaveText('100 points', { timeout: 15_000 });
    await expect(page.getByText('10 of 10 right.')).toBeVisible();

    await page.getByRole('button', { name: 'Next: Step by Step' }).click();
    const steps = await stepPuzzle(page);
    await page.getByLabel('Your guess').fill(steps.answer);
    await page.getByRole('button', { name: 'Guess' }).click();
    await expect(status(page)).toHaveText('+20 points');
    await expect(page.getByTestId('steps-answer')).toHaveText(steps.answer);

    await page.getByRole('button', { name: 'Next: Associations' }).click();
    const assoc = await associationsPuzzle(page);
    await guessAssociation(page, 'A', assoc.columns[0].answer);
    await expect(page.getByText(`Right, it’s ${assoc.columns[0].answer}! +5.`)).toBeVisible();
    await guessAssociation(page, 'F', assoc.final);
    await expect(status(page)).toHaveText('Solved, 30 points');

    const total = longest + 20 + 100 + 20 + 30;
    await page.getByRole('button', { name: 'See your result' }).click();
    await expect(page.getByTestId('final-score')).toHaveText(outOf(total, 194));
    await expect(page.getByTestId('score')).toHaveText(outOf(total, 194));

    await page.goto('/leaderboard');
    const row = page.getByTestId('leaderboard-row').filter({ hasText: player.name });
    await expect(row).toHaveCount(1);
    await expect(row.getByTestId('leaderboard-score')).toHaveText(outOf(total, 194));
    // The caller's own row is marked, nobody else's is.
    await expect(row.getByTestId('you-chip')).toHaveText('You');
    await expect(page.getByTestId('you-chip')).toHaveCount(1);

    await page.goto('/history');
    await expect(page.getByTestId('game-card')).toHaveCount(1);
    await expect(page.getByTestId('game-card').getByTestId('game-score')).toHaveText(outOf(total, 194));
});

test('giving up everywhere scores nothing and still finishes the game', async ({ page }) => {
    test.setTimeout(180_000);
    await register(page);
    await kickOff(page);

    await page.getByRole('button', { name: 'Stop' }).click();
    await expect(status(page)).toHaveText('Make your word');
    await page.getByRole('button', { name: 'No word' }).click();
    await expect(status(page)).toHaveText('No points');

    await page.getByRole('button', { name: 'Next: Connections' }).click();
    await page.getByRole('button', { name: 'Finish' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toContainText('Finish Connections? Anything not linked counts as missed.');
    await dialog.getByRole('button', { name: 'Finish' }).click();
    await expect(status(page)).toHaveText('+0 points');
    await expect(page.getByText('0 of 10 linked.')).toBeVisible();

    await page.getByRole('button', { name: 'Next: Quickfire' }).click();
    await playQuickfire(page, () => null);
    await expect(status(page)).toHaveText('0 points', { timeout: 15_000 });

    await page.getByRole('button', { name: 'Next: Step by Step' }).click();
    for (let step = 2; step <= 7; step++) {
        await page.getByRole('button', { name: 'Next step' }).click();
        await expect(status(page)).toHaveText(new RegExp(`^Step ${step} · `));
    }
    await page.getByRole('button', { name: 'Give up' }).click();
    await expect(status(page)).toHaveText('Not solved');

    await page.getByRole('button', { name: 'Next: Associations' }).click();
    await page.getByRole('button', { name: 'Give up and reveal the answers' }).click();
    await expect(page.getByRole('dialog')).toContainText('Reveal every answer in this round?');
    await page.getByRole('button', { name: 'Reveal answers' }).click();
    await expect(status(page)).toHaveText('Revealed, 0 points');
    await expect(page.getByTestId('association-final')).toHaveText(/\S/);

    await page.getByRole('button', { name: 'See your result' }).click();
    await expect(page.getByTestId('final-score')).toHaveText(outOf(0, 194));
});

test('wrong answers are refused, listed and scored', async ({ page }) => {
    await register(page);
    await kickOff(page);

    // Longest Word: letters that are not on the board are refused; a word outside the list counts only when the
    // player says so.
    const letters = await boardLetters(page);
    const missing = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'.split('').find((c) => !letters.includes(c))!;
    await page.getByLabel('Your word').fill(`${letters[0]}${missing}`);
    await page.getByRole('button', { name: 'Lock in' }).click();
    await expect(page.getByText('That word uses letters that aren’t on the board.')).toBeVisible();
    const own = `${letters[0]}${letters[1]}`;
    expect(DATA.words).not.toContain(own);
    await page.getByLabel('Your word').fill(own);
    await page.getByRole('button', { name: 'Lock in' }).click();
    await expect(status(page)).toHaveText('No points');
    await expect(page.getByText('Not in the football list')).toBeVisible();
    await page.getByRole('button', { name: 'It’s a football word, count it' }).click();
    await expect(status(page)).toHaveText('+4 points');
    await page.getByRole('button', { name: 'Don’t count it' }).click();
    await expect(status(page)).toHaveText('No points');

    // Quickfire: a wrong answer is -5.
    await tab(page, 'Quickfire');
    const q = await quickfireQuestion(page);
    await quickfireOption(page, q.options[(q.answer + 1) % 4]).click();
    await expect(page.getByText(`The answer is ${q.options[q.answer]}.`)).toBeVisible();
    await expect(page.getByTestId('score')).toHaveText(outOf(-5, 194));

    // Step by Step: one guess per step, wrong guesses listed.
    await tab(page, 'Step by Step');
    await page.getByLabel('Your guess').fill('Nobody At All');
    await page.getByRole('button', { name: 'Guess' }).click();
    await expect(page.getByTestId('tried')).toHaveText(['Nobody At All']);
    await expect(page.getByText('You’ve guessed on this step. Open the next one.')).toBeVisible();
    await expect(page.getByLabel('Your guess')).toHaveCount(0);

    // Associations: a wrong column guess is listed and scores nothing.
    await tab(page, 'Associations');
    await guessAssociation(page, 'B', 'Nobody At All');
    await expect(page.getByText('“Nobody At All” is wrong.')).toBeVisible();
    await expect(page.getByTestId('tried')).toHaveText(['B: Nobody At All']);
    await expect(status(page)).toHaveText('0 points so far');
});

test('the game survives a reload', async ({ page }) => {
    await register(page);
    await kickOff(page);
    await tab(page, 'Connections');
    const [left, right] = (await connectionsSet(page)).pairs[0];
    await link(page, left, right);
    await expect(status(page)).toHaveText('9 left to link');

    await page.reload();
    await expectGameLoaded(page);
    await expect(currentRound(page, 'Connections')).toBeVisible();
    await expect(status(page)).toHaveText('9 left to link');
    await expect(page.getByTestId('score')).toHaveText(outOf(2, 194));
});

test('Full Time finishes an unfinished game after a confirm, and New game starts over', async ({ page }) => {
    await register(page);
    await kickOff(page);
    await tab(page, 'Step by Step');
    await page.getByRole('button', { name: 'Next step' }).click();

    await page.getByRole('tab', { name: 'Full Time' }).click();
    await expect(page.getByRole('dialog')).toContainText('Finish the game now?');
    await page.getByRole('button', { name: 'Cancel' }).click();
    await expect(currentRound(page, 'Step by Step')).toBeVisible();

    await page.getByRole('tab', { name: 'Full Time' }).click();
    await page.getByRole('button', { name: 'Finish game' }).click();
    await expect(page.getByTestId('final-score')).toHaveText(outOf(0, 194));

    await tab(page, 'Step by Step');
    await expect(page.getByText('This game is finished. Use New game to play again.')).toBeVisible();

    await page.getByRole('button', { name: 'New game' }).click();
    await page.getByRole('button', { name: 'Start over' }).click();
    await expect(currentRound(page, 'Longest Word')).toBeVisible();
    await expect(status(page)).toHaveText('Pick the letters');
    await expect(page.getByText('This game is finished.')).toHaveCount(0);

    await page.goto('/history');
    await expect(page.getByTestId('game-card')).toHaveCount(1);
});
