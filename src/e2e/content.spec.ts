import type { Locator, Page } from '@playwright/test';
import { bestWord, boardLetters, DATA, expect, expectComputerWord, HAND_TEXTS, kickOff, PACK_TEXTS, register, RETIRED_TEXTS, status, stepGuess, test } from './support';

// What a player sees comes from the content pack (database/content) and the generated Step by Step file that db:seed
// syncs, and nothing from the prototype puzzles the sync retired. The one exception is Longest Word's computer word,
// which may be a name derived from the catalogue snapshot.

async function texts(locator: Locator): Promise<string[]> {
    return (await locator.allTextContents()).map((t) => t.trim());
}

/** The texts of these elements without their decorative parts (aria-hidden, such as a Connections item's number). */
async function shownTexts(locator: Locator): Promise<string[]> {
    return locator.evaluateAll((els) =>
        els.map((el) => {
            const copy = el.cloneNode(true) as Element;
            copy.querySelectorAll('[aria-hidden="true"]').forEach((n) => n.remove());
            return (copy.textContent ?? '').trim();
        }),
    );
}

function expectFromPack(shown: string[], what: string): void {
    expect(shown.length, `${what} on screen`).toBeGreaterThan(0);
    for (const text of shown) expect(PACK_TEXTS.has(text), `${what} "${text}" is in the pack`).toBe(true);
}

function escape(text: string): string {
    return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

function wholeText(text: string, flags: string): RegExp {
    return new RegExp(`(^|[^\\p{L}\\p{N}])${escape(text)}($|[^\\p{L}\\p{N}])`, flags);
}

/**
 * No prototype text that the pack dropped is anywhere on the page (as a whole word or phrase). A dropped text that is
 * part of one of `shown`, the texts of the puzzle on screen, does not count (in any letter case: the board puts some
 * of them in capitals).
 */
async function expectNoRetiredText(page: Page, where: string, shown: string[] = []): Promise<void> {
    const body = await page.locator('body').innerText();
    const found = RETIRED_TEXTS.filter((t) => wholeText(t, 'u').test(body) && !shown.some((s) => wholeText(t, 'iu').test(s)));
    expect(found, `retired prototype texts on ${where}`).toEqual([]);
}

test('the retired prototype texts include the ones the pack rewrote or replaced', () => {
    expect(RETIRED_TEXTS).toEqual(expect.arrayContaining(['Na slepo', 'Ignorant', 'Trans', 'Kylian Mbappé']));
    for (const text of RETIRED_TEXTS) expect(HAND_TEXTS.has(text), text).toBe(false);
});

test('a registered player plays all five games on pack content only', async ({ page }) => {
    test.setTimeout(240_000);
    await register(page);
    await kickOff(page);
    const board = page.getByTestId('board');

    // Longest Word: the player's word is a pack word; the computer's is the pack's best or a longer catalogue name.
    const letters = await boardLetters(page);
    const word = bestWord(letters);
    expect(word.length).toBeGreaterThanOrEqual(7);
    await page.getByLabel('Your word').fill(word);
    await page.getByRole('button', { name: 'Lock in' }).click();
    await expect(status(page)).toHaveText(`+${word.length * 2} points`);
    await expect(page.getByTestId('your-word')).toHaveText(word);
    expect(DATA.words, `Longest Word "${word}"`).toContain(word);
    await expectComputerWord(page, letters);
    await expectNoRetiredText(page, 'Longest Word');

    // Connections: the title and all 20 items are one pack set.
    await page.getByRole('button', { name: 'Next: Connections' }).click();
    const title = ((await page.getByTestId('connections-title').textContent()) ?? '').trim();
    const set = DATA.connections.find((s) => s.title === title);
    expect(set, `Connections set "${title}"`).toBeTruthy();
    const column = (side: 'left' | 'right') => page.getByTestId(`connections-${side}`);
    for (const side of ['left', 'right'] as const) await expect(column(side).getByRole('button')).toHaveCount(set!.pairs.length);
    const lefts = await shownTexts(column('left').getByRole('button'));
    const rights = await shownTexts(column('right').getByRole('button'));
    expect([...lefts].sort()).toEqual(set!.pairs.map(([l]) => l).sort());
    expect([...rights].sort()).toEqual(set!.pairs.map(([, r]) => r).sort());
    expectFromPack([title, ...lefts, ...rights], 'Connections text');
    const item = (side: 'left' | 'right', text: string) => column(side).getByRole('button').filter({ has: page.getByText(text, { exact: true }) });
    for (const [k, [left, right]] of set!.pairs.entries()) {
        await item('left', left).click();
        await item('right', right).click();
        await expect(column('left').getByTestId('connections-linked')).toHaveCount(k + 1);
    }
    await expect(status(page)).toHaveText('+20 points');
    await expectNoRetiredText(page, 'Connections');

    // Quickfire: exactly 10 questions, 10 different pack questions with their pack options.
    await page.getByRole('button', { name: 'Next: Quickfire' }).click();
    const asked: string[] = [];
    for (let i = 0; i < 10; i++) {
        const box = page.getByTestId('question');
        await expect(box.getByTestId('question-number')).toHaveText(`Question ${i + 1} of 10`, { timeout: 15_000 });
        const question = ((await box.getByTestId('question-text').textContent()) ?? '').trim();
        const q = DATA.quickfire.find((x) => x.question === question);
        expect(q, `Quickfire question "${question}"`).toBeTruthy();
        await expect(page.getByTestId('options').getByRole('button')).toHaveCount(q!.options.length);
        const options = await texts(page.getByTestId('options').getByRole('button'));
        expect(options).toEqual(q!.options);
        expectFromPack([question, ...options], 'Quickfire text');
        await expectNoRetiredText(page, `Quickfire question ${i + 1}`);
        asked.push(q!.key);
        await page.getByTestId('options').getByRole('button', { name: q!.options[q!.answer], exact: true }).click();
        await expect(page.getByText(`The answer is ${q!.options[q!.answer]}.`)).toBeVisible();
    }
    expect(new Set(asked).size).toBe(10);
    await expect(status(page)).toHaveText('100 points', { timeout: 15_000 });
    await expect(page.getByText('10 of 10 right.')).toBeVisible();
    await expect(page.getByTestId('question')).toHaveCount(0);

    // Step by Step: all seven steps are one puzzle's (pack or generated), in order, and its answer solves it.
    await page.getByRole('button', { name: 'Next: Step by Step' }).click();
    for (let step = 2; step <= 7; step++) {
        await page.getByRole('button', { name: 'Next step' }).click();
        await expect(status(page)).toHaveText(new RegExp(`^Step ${step} · `));
    }
    const steps = await texts(page.getByTestId('clue'));
    const puzzle = DATA.steps.find((p) => p.steps[0] === steps[0]);
    expect(puzzle, `Step by Step puzzle starting "${steps[0]}"`).toBeTruthy();
    expect(steps).toEqual(puzzle!.steps);
    await page.getByLabel('Your guess').fill(stepGuess(puzzle!));
    await page.getByRole('button', { name: 'Guess' }).click();
    await expect(status(page)).toHaveText(/^\+\d+ points$/);
    await expect(page.getByTestId('steps-answer')).toHaveText(puzzle!.answer);
    expectFromPack([...steps, puzzle!.answer], 'Step by Step text');
    await expectNoRetiredText(page, 'Step by Step', [...steps, puzzle!.answer]);

    // Associations: all 16 clues, the four answers and the final are one pack puzzle's.
    await page.getByRole('button', { name: 'Next: Associations' }).click();
    const closedA1 = page.getByRole('button', { name: 'Open field A1' });
    await closedA1.click();
    // field-A1 is the closed button until the server answers, then the open field.
    await expect(closedA1).toHaveCount(0);
    const a1 = ((await page.getByTestId('field-A1').textContent()) ?? '').trim();
    const assoc = DATA.associations.find((p) => p.columns[0].clues[0] === a1);
    expect(assoc, `Associations puzzle with A1 "${a1}"`).toBeTruthy();
    for (const c of ['A', 'B', 'C', 'D']) {
        for (let i = 1; i <= 4; i++) {
            if (c === 'A' && i === 1) continue;
            await page.getByRole('button', { name: `Open field ${c}${i}` }).click();
            await expect(page.getByRole('button', { name: `Open field ${c}${i}` })).toHaveCount(0);
        }
    }
    const clues = await texts(board.getByTestId(/^field-[A-D][1-4]$/));
    expect([...clues].sort()).toEqual(assoc!.columns.flatMap((col) => col.clues).sort());
    for (const [k, c] of (['A', 'B', 'C', 'D'] as const).entries()) {
        await page.getByRole('button', { name: `Guess column ${c}`, exact: true }).click();
        await page.getByLabel(`Column ${c}`, { exact: true }).fill(assoc!.columns[k].answer);
        await page.getByRole('button', { name: 'Guess', exact: true }).click();
        // A solved column's button gives way to its answer.
        await expect(board.getByRole('button', { name: /^Guess column [A-D]$/ })).toHaveCount(3 - k);
    }
    await page.getByRole('button', { name: 'Final answer', exact: true }).click();
    await page.getByLabel('Final answer: what links all four?', { exact: true }).fill(assoc!.final);
    await page.getByRole('button', { name: 'Guess', exact: true }).click();
    await expect(status(page)).toHaveText(/^Solved, \d+ points$/);
    // The four column answers and the final are on the board, word for word.
    const answers = assoc!.columns.map((col) => col.answer);
    for (const answer of answers) await expect(board.getByText(answer, { exact: true }), `column answer "${answer}"`).toBeVisible();
    await expect(page.getByTestId('association-final').getByText(assoc!.final, { exact: true })).toBeVisible();
    expectFromPack([...clues, ...answers, assoc!.final], 'Associations text');
    await expectNoRetiredText(page, 'Associations');

    await page.getByRole('button', { name: 'See your result' }).click();
    await expect(page.getByTestId('final-score')).toHaveText(/^\s*\d+\s*\/\s*194\s*$/);
});
