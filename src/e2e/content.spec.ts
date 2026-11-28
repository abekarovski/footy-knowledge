import type { Locator, Page } from '@playwright/test';
import { bestWord, DATA, exact, expect, PACK_TEXTS, register, RETIRED_TEXTS, status, test } from './support';

// What a player sees comes from the content pack (database/content) that db:seed syncs, and nothing from the
// prototype puzzles the sync retired.

async function texts(locator: Locator): Promise<string[]> {
    return (await locator.allTextContents()).map((t) => t.trim());
}

function expectFromPack(shown: string[], what: string): void {
    expect(shown.length, `${what} on screen`).toBeGreaterThan(0);
    for (const text of shown) expect(PACK_TEXTS.has(text), `${what} "${text}" is in the pack`).toBe(true);
}

function escape(text: string): string {
    return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

/** No prototype text that the pack dropped is anywhere on the page (as a whole word or phrase). */
async function expectNoRetiredText(page: Page, where: string): Promise<void> {
    const body = await page.locator('body').innerText();
    const found = RETIRED_TEXTS.filter((t) => new RegExp(`(^|[^\\p{L}\\p{N}])${escape(t)}($|[^\\p{L}\\p{N}])`, 'u').test(body));
    expect(found, `retired prototype texts on ${where}`).toEqual([]);
}

test('the retired prototype texts include the ones the pack rewrote or replaced', () => {
    expect(RETIRED_TEXTS).toEqual(expect.arrayContaining(['Na slepo', 'Ignorant', 'Trans', 'Kylian Mbappé']));
    for (const text of RETIRED_TEXTS) expect(PACK_TEXTS.has(text), text).toBe(false);
});

test('a registered player plays all five games on pack content only', async ({ page }) => {
    test.setTimeout(240_000);
    await register(page);

    // Longest Word: the player's word and the computer's word are pack words.
    await page.getByRole('button', { name: 'Stop' }).click();
    await expect(status(page)).toHaveText('Make your word');
    const word = bestWord(await texts(page.locator('button.lt')));
    expect(word.length).toBeGreaterThanOrEqual(7);
    await page.locator('#slin').fill(word);
    await page.getByRole('button', { name: 'Lock in' }).click();
    await expect(status(page)).toHaveText(`+${word.length * 2} points`);
    const words = await texts(page.locator('.wd b'));
    expect(words).toHaveLength(2);
    for (const w of words) expect(DATA.words, `Longest Word "${w}"`).toContain(w);
    await expectNoRetiredText(page, 'Longest Word');

    // Connections: the title and all 20 items are one pack set.
    await page.getByRole('button', { name: 'Next: Connections' }).click();
    const title = ((await page.locator('.brd > p').first().textContent()) ?? '').trim();
    const set = DATA.connections.find((s) => s.title === title);
    expect(set, `Connections set "${title}"`).toBeTruthy();
    const lefts = await texts(page.locator('.pl span'));
    const rights = await texts(page.locator('.pr span'));
    expect([...lefts].sort()).toEqual(set!.pairs.map(([l]) => l).sort());
    expect([...rights].sort()).toEqual(set!.pairs.map(([, r]) => r).sort());
    expectFromPack([title, ...lefts, ...rights], 'Connections text');
    for (const [k, [left, right]] of set!.pairs.entries()) {
        await page.locator('button.pl', { has: page.locator('span', { hasText: exact(left) }) }).click();
        await page.locator('button.pr', { has: page.locator('span', { hasText: exact(right) }) }).click();
        await expect(page.locator('.pl.ok')).toHaveCount(k + 1);
    }
    await expect(status(page)).toHaveText('+20 points');
    await expectNoRetiredText(page, 'Connections');

    // Quickfire: exactly 10 questions, 10 different pack questions with their pack options.
    await page.getByRole('button', { name: 'Next: Quickfire' }).click();
    const asked: string[] = [];
    for (let i = 0; i < 10; i++) {
        const box = page.locator('.qbox');
        await expect(box.locator('small')).toHaveText(`Question ${i + 1} of 10`, { timeout: 15_000 });
        const question = ((await box.textContent()) ?? '').replace(`Question ${i + 1} of 10`, '').trim();
        const q = DATA.quickfire.find((x) => x.question === question);
        expect(q, `Quickfire question "${question}"`).toBeTruthy();
        const options = await texts(page.locator('.op'));
        expect(options).toEqual(q!.options);
        expectFromPack([question, ...options], 'Quickfire text');
        await expectNoRetiredText(page, `Quickfire question ${i + 1}`);
        asked.push(q!.key);
        await page.locator('.op', { hasText: exact(q!.options[q!.answer]) }).click();
        await expect(page.getByText(`The answer is ${q!.options[q!.answer]}.`)).toBeVisible();
    }
    expect(new Set(asked).size).toBe(10);
    await expect(status(page)).toHaveText('100 points', { timeout: 15_000 });
    await expect(page.getByText('10 of 10 right.')).toBeVisible();
    await expect(page.locator('.qbox')).toHaveCount(0);

    // Step by Step: all seven steps are one pack puzzle's, in order, and its answer solves it.
    await page.getByRole('button', { name: 'Next: Step by Step' }).click();
    for (let step = 2; step <= 7; step++) {
        await page.getByRole('button', { name: 'Next step' }).click();
        await expect(status(page)).toHaveText(new RegExp(`^Step ${step} · `));
    }
    const steps = await texts(page.locator('.steps li span'));
    const puzzle = DATA.steps.find((p) => p.steps[0] === steps[0]);
    expect(puzzle, `Step by Step puzzle starting "${steps[0]}"`).toBeTruthy();
    expect(steps).toEqual(puzzle!.steps);
    await page.locator('#kpin').fill(puzzle!.answer);
    await page.getByRole('button', { name: 'Guess' }).click();
    await expect(status(page)).toHaveText(/^\+\d+ points$/);
    await expect(page.locator('.sol-k')).toHaveText(puzzle!.answer);
    expectFromPack([...steps, puzzle!.answer], 'Step by Step text');
    await expectNoRetiredText(page, 'Step by Step');

    // Associations: all 16 clues, the four answers and the final are one pack puzzle's.
    await page.getByRole('button', { name: 'Next: Associations' }).click();
    await page.getByRole('button', { name: 'Open field A1' }).click();
    const a1 = ((await page.locator('.f.open').first().textContent()) ?? '').trim();
    const assoc = DATA.associations.find((p) => p.columns[0].clues[0] === a1);
    expect(assoc, `Associations puzzle with A1 "${a1}"`).toBeTruthy();
    for (const c of ['A', 'B', 'C', 'D']) {
        for (let i = 1; i <= 4; i++) {
            if (c === 'A' && i === 1) continue;
            await page.getByRole('button', { name: `Open field ${c}${i}` }).click();
            await expect(page.getByRole('button', { name: `Open field ${c}${i}` })).toHaveCount(0);
        }
    }
    const clues = await texts(page.locator('.f.open'));
    expect([...clues].sort()).toEqual(assoc!.columns.flatMap((col) => col.clues).sort());
    for (const [k, c] of (['A', 'B', 'C', 'D'] as const).entries()) {
        await page.getByRole('button', { name: `Guess column ${c}` }).click();
        await page.locator('#asin').fill(assoc!.columns[k].answer);
        await page.getByRole('button', { name: 'Guess', exact: true }).click();
        await expect(page.locator('.sol.ok')).toHaveCount(k + 1);
    }
    await page.getByRole('button', { name: 'Final answer' }).click();
    await page.locator('#asin').fill(assoc!.final);
    await page.getByRole('button', { name: 'Guess', exact: true }).click();
    await expect(status(page)).toHaveText(/^Solved, \d+ points$/);
    const answers = await texts(page.locator('.sol'));
    expect(answers).toEqual(expect.arrayContaining(assoc!.columns.map((col) => col.answer)));
    expect(answers).toHaveLength(4);
    await expect(page.locator('.fin')).toHaveText(assoc!.final);
    expectFromPack([...clues, ...answers, assoc!.final], 'Associations text');
    await expectNoRetiredText(page, 'Associations');

    await page.getByRole('button', { name: 'See your result' }).click();
    await expect(page.locator('.final .big')).toHaveText(/^\d+ \/ 194$/);
});
