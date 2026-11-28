import type { Page } from '@playwright/test';
import { bestWord, type Content, DATA, exact, expect, expectGameLoaded, register, status, tab, test } from './support';

async function boardLetters(page: Page): Promise<string[]> {
    await page.getByRole('button', { name: 'Stop' }).click();
    await expect(status(page)).toHaveText('Make your word');
    return page.locator('button.lt').evaluateAll((els) => els.map((e) => (e.textContent ?? '').trim()));
}

async function playLongestWord(page: Page): Promise<number> {
    const word = bestWord(await boardLetters(page));
    expect(word.length).toBeGreaterThanOrEqual(7);
    await page.locator('#slin').fill(word);
    await page.getByRole('button', { name: 'Lock in' }).click();

    await expect(status(page)).toHaveText(`+${word.length * 2} points`);
    await expect(page.locator('.wd b').first()).toHaveText(word);
    await expect(page.locator('.wd.pc b')).toHaveText(word);
    return word.length * 2;
}

async function playConnections(page: Page): Promise<void> {
    const title = (await page.locator('.brd > p').first().textContent())?.trim();
    const set = DATA.connections.find((s) => s.title === title);
    expect(set, `Connections set "${title}"`).toBeTruthy();

    for (const [k, [left, right]] of set!.pairs.entries()) {
        await page.locator('button.pl', { has: page.locator('span', { hasText: exact(left) }) }).click();
        await page.locator('button.pr', { has: page.locator('span', { hasText: exact(right) }) }).click();
        await expect(page.locator('.pl.ok')).toHaveCount(k + 1);
    }
    await expect(status(page)).toHaveText('+20 points');
}

async function playQuickfire(page: Page, pick: (q: Content['quickfire'][number]) => number | null): Promise<void> {
    for (let i = 0; i < 10; i++) {
        const box = page.locator('.qbox');
        await expect(box.locator('small')).toHaveText(`Question ${i + 1} of 10`, { timeout: 15_000 });
        const text = ((await box.textContent()) ?? '').replace(`Question ${i + 1} of 10`, '').trim();
        const q = DATA.quickfire.find((x) => x.question === text);
        expect(q, `Quickfire question "${text}"`).toBeTruthy();
        const option = pick(q!);
        if (option === null) {
            await page.getByRole('button', { name: 'Skip' }).click();
        } else {
            await page.locator('.op', { hasText: exact(q!.options[option]) }).click();
        }
        await expect(page.getByText(`The answer is ${q!.options[q!.answer]}.`)).toBeVisible();
    }
}

async function stepPuzzle(page: Page): Promise<Content['steps'][number]> {
    const first = (await page.locator('.steps li span').first().textContent())?.trim();
    const puzzle = DATA.steps.find((p) => p.steps[0] === first);
    expect(puzzle, `Step by Step puzzle starting "${first}"`).toBeTruthy();
    return puzzle!;
}

async function associationsPuzzle(page: Page): Promise<Content['associations'][number]> {
    await page.getByRole('button', { name: 'Open field A1' }).click();
    const text = (await page.locator('.f.open').first().textContent())?.trim();
    const puzzle = DATA.associations.find((p) => p.columns[0].clues[0] === text);
    expect(puzzle, `Associations puzzle with A1 "${text}"`).toBeTruthy();
    return puzzle!;
}

async function guessAssociation(page: Page, target: 'A' | 'B' | 'C' | 'D' | 'F', guess: string): Promise<void> {
    await page.getByRole('button', target === 'F' ? { name: 'Final answer' } : { name: `Guess column ${target}` }).click();
    await page.locator('#asin').fill(guess);
    await page.getByRole('button', { name: 'Guess', exact: true }).click();
}

test('a perfect game scores every round, finishes and reaches the leaderboard and history', async ({ page }) => {
    test.setTimeout(180_000);
    const player = await register(page);

    const longest = await playLongestWord(page);

    await page.getByRole('button', { name: 'Next: Connections' }).click();
    await playConnections(page);

    await page.getByRole('button', { name: 'Next: Quickfire' }).click();
    await playQuickfire(page, (q) => q.answer);
    await expect(status(page)).toHaveText('100 points', { timeout: 15_000 });
    await expect(page.getByText('10 of 10 right.')).toBeVisible();

    await page.getByRole('button', { name: 'Next: Step by Step' }).click();
    const steps = await stepPuzzle(page);
    await page.locator('#kpin').fill(steps.answer);
    await page.getByRole('button', { name: 'Guess' }).click();
    await expect(status(page)).toHaveText('+20 points');
    await expect(page.locator('.sol-k')).toHaveText(steps.answer);

    await page.getByRole('button', { name: 'Next: Associations' }).click();
    const assoc = await associationsPuzzle(page);
    await guessAssociation(page, 'A', assoc.columns[0].answer);
    await expect(page.getByText(`Right, it’s ${assoc.columns[0].answer}! +5.`)).toBeVisible();
    await guessAssociation(page, 'F', assoc.final);
    await expect(status(page)).toHaveText('Solved, 30 points');

    const total = longest + 20 + 100 + 20 + 30;
    await page.getByRole('button', { name: 'See your result' }).click();
    await expect(page.locator('.final .big')).toHaveText(`${total} / 194`);
    await expect(page.locator('.score')).toContainText(`${total}/ 194`);

    await page.goto('/leaderboard');
    const row = page.locator('tbody tr', { hasText: player.name });
    await expect(row).toHaveCount(1);
    await expect(row.locator('td').nth(2)).toHaveText(`${total} / 194`);

    await page.goto('/history');
    await expect(page.locator('tbody tr')).toHaveCount(1);
    await expect(page.locator('tbody tr td').last()).toHaveText(`${total} / 194`);
});

test('giving up everywhere scores nothing and still finishes the game', async ({ page }) => {
    test.setTimeout(180_000);
    await register(page);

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
    await expect(page.locator('.fin.miss')).toHaveText(/\S/);

    await page.getByRole('button', { name: 'See your result' }).click();
    await expect(page.locator('.final .big')).toHaveText('0 / 194');
});

test('wrong answers are refused, listed and scored', async ({ page }) => {
    await register(page);

    // Longest Word: letters that are not on the board are refused; a word outside the list counts only when the
    // player says so.
    const letters = await boardLetters(page);
    const missing = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'.split('').find((c) => !letters.includes(c))!;
    await page.locator('#slin').fill(`${letters[0]}${missing}`);
    await page.getByRole('button', { name: 'Lock in' }).click();
    await expect(page.getByText('That word uses letters that aren’t on the board.')).toBeVisible();
    const own = `${letters[0]}${letters[1]}`;
    expect(DATA.words).not.toContain(own);
    await page.locator('#slin').fill(own);
    await page.getByRole('button', { name: 'Lock in' }).click();
    await expect(status(page)).toHaveText('No points');
    await expect(page.getByText('Not in the football list')).toBeVisible();
    await page.getByRole('button', { name: 'It’s a football word, count it' }).click();
    await expect(status(page)).toHaveText('+4 points');
    await page.getByRole('button', { name: 'Don’t count it' }).click();
    await expect(status(page)).toHaveText('No points');

    // Quickfire: a wrong answer is -5.
    await tab(page, 'Quickfire');
    const text = ((await page.locator('.qbox').textContent()) ?? '').replace('Question 1 of 10', '').trim();
    const q = DATA.quickfire.find((x) => x.question === text)!;
    await page.locator('.op', { hasText: exact(q.options[(q.answer + 1) % 4]) }).click();
    await expect(page.getByText(`The answer is ${q.options[q.answer]}.`)).toBeVisible();
    await expect(page.locator('.score')).toContainText('-5/ 194');

    // Step by Step: one guess per step, wrong guesses listed.
    await tab(page, 'Step by Step');
    await page.locator('#kpin').fill('Nobody At All');
    await page.getByRole('button', { name: 'Guess' }).click();
    await expect(page.locator('.tried s')).toHaveText(['Nobody At All']);
    await expect(page.getByText('You’ve guessed on this step. Open the next one.')).toBeVisible();
    await expect(page.locator('#kpin')).toHaveCount(0);

    // Associations: a wrong column guess is listed and scores nothing.
    await tab(page, 'Associations');
    await guessAssociation(page, 'B', 'Nobody At All');
    await expect(page.getByText('“Nobody At All” is wrong.')).toBeVisible();
    await expect(page.locator('.tried li')).toHaveText(['B: Nobody At All']);
    await expect(status(page)).toHaveText('0 points so far');
});

test('the game survives a reload', async ({ page }) => {
    await register(page);
    await tab(page, 'Connections');
    const title = (await page.locator('.brd > p').first().textContent())?.trim();
    const [left, right] = DATA.connections.find((s) => s.title === title)!.pairs[0];
    await page.locator('button.pl', { has: page.locator('span', { hasText: exact(left) }) }).click();
    await page.locator('button.pr', { has: page.locator('span', { hasText: exact(right) }) }).click();
    await expect(status(page)).toHaveText('9 left to link');

    await page.reload();
    await expectGameLoaded(page);
    await expect(page.locator('.ghead h2')).toHaveText('Connections');
    await expect(status(page)).toHaveText('9 left to link');
    await expect(page.locator('.score')).toContainText('2/ 194');
});

test('Full Time finishes an unfinished game after a confirm, and New game starts over', async ({ page }) => {
    await register(page);
    await tab(page, 'Step by Step');
    await page.getByRole('button', { name: 'Next step' }).click();

    await page.getByRole('tab', { name: 'Full Time' }).click();
    await expect(page.getByRole('dialog')).toContainText('Finish the game now?');
    await page.getByRole('button', { name: 'Cancel' }).click();
    await expect(page.locator('.ghead h2')).toHaveText('Step by Step');

    await page.getByRole('tab', { name: 'Full Time' }).click();
    await page.getByRole('button', { name: 'Finish game' }).click();
    await expect(page.locator('.final .big')).toHaveText('0 / 194');

    await tab(page, 'Step by Step');
    await expect(page.getByText('This game is finished. Use New game to play again.')).toBeVisible();

    await page.getByRole('button', { name: 'New game' }).click();
    await page.getByRole('button', { name: 'Start over' }).click();
    await expect(page.locator('.ghead h2')).toHaveText('Longest Word');
    await expect(status(page)).toHaveText('Pick the letters');
    await expect(page.getByText('This game is finished.')).toHaveCount(0);

    await page.goto('/history');
    await expect(page.locator('tbody tr')).toHaveCount(1);
});
