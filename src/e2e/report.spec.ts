import type { Page, Request } from '@playwright/test';
import { DATA, expect, register, status, tab, test } from './support';

const LINK = 'Report a problem';
const THANKS = 'Thanks, we’ll look into it.';

function isReport(r: Request): boolean {
    return r.method() === 'POST' && /^\/api\/games\/\d+\/report$/.test(new URL(r.url()).pathname);
}

/** Opens the form, sends a note and returns what the request carried; the API must answer 204. */
async function sendReport(page: Page, note: string): Promise<{ round: string; target: string; note: string }> {
    await page.getByRole('button', { name: LINK }).click();
    await page.getByLabel(/^What’s wrong with /).fill(note);
    const [response] = await Promise.all([
        page.waitForResponse((r) => isReport(r.request())),
        page.getByRole('button', { name: 'Send report' }).click(),
    ]);
    expect(response.status()).toBe(204);
    await expect(page.getByText(THANKS)).toBeVisible();
    await expect(page.getByLabel(/^What’s wrong with /)).toHaveCount(0);
    return response.request().postDataJSON();
}

test('every round page has a Report a problem link that sends a report', async ({ page }) => {
    test.setTimeout(120_000);
    await register(page);

    // Longest Word: no word yet, then the computer's word once the round is over.
    await expect(page.getByRole('button', { name: LINK })).toBeVisible();
    expect(await sendReport(page, 'The letters look odd.')).toEqual({ round: 'longest_word', target: 'word:-', note: 'The letters look odd.' });
    await page.getByRole('button', { name: 'Stop' }).click();
    await expect(status(page)).toHaveText('Make your word');
    await page.getByRole('button', { name: 'No word' }).click();
    await expect(status(page)).toHaveText('No points');
    const computer = ((await page.locator('.wd.pc b').textContent()) ?? '').trim();
    expect(computer).toMatch(/^[A-Z]+$/);
    expect((await sendReport(page, 'Not a football word.')).target).toBe(`word:${computer}`);

    await tab(page, 'Connections');
    expect(await sendReport(page, 'One pair is wrong.')).toEqual({ round: 'connections', target: 'round', note: 'One pair is wrong.' });

    // Quickfire: the question on screen when the form opened, even after the round moves on.
    await tab(page, 'Quickfire');
    expect(await sendReport(page, 'Two options are right.')).toEqual({ round: 'quickfire', target: 'q:1', note: 'Two options are right.' });
    await page.getByRole('button', { name: 'Skip' }).click();
    await expect(page.locator('.qbox small')).toHaveText('Question 2 of 10', { timeout: 15_000 });
    await page.getByRole('button', { name: LINK }).click();
    await expect(page.getByLabel('What’s wrong with question 2?')).toBeVisible();
    await page.getByRole('button', { name: 'Skip' }).click();
    await expect(page.locator('.qbox small')).toHaveText('Question 3 of 10', { timeout: 15_000 });
    await page.getByLabel('What’s wrong with question 2?').fill('The answer is out of date.');
    const [second] = await Promise.all([
        page.waitForResponse((r) => isReport(r.request())),
        page.getByRole('button', { name: 'Send report' }).click(),
    ]);
    expect(second.status()).toBe(204);
    expect(second.request().postDataJSON().target).toBe('q:2');
    await expect(page.getByText(THANKS)).toBeVisible();

    await tab(page, 'Step by Step');
    expect(await sendReport(page, 'Clue 3 is wrong.')).toEqual({ round: 'steps', target: 'round', note: 'Clue 3 is wrong.' });

    await tab(page, 'Associations');
    expect(await sendReport(page, 'Column B has two answers.')).toEqual({ round: 'associations', target: 'round', note: 'Column B has two answers.' });
});

test('with a word locked in, Longest Word lets the player report the computer’s word', async ({ page }) => {
    await register(page);
    await page.getByRole('button', { name: 'Stop' }).click();
    await expect(status(page)).toHaveText('Make your word');
    const letters = await page.locator('button.lt').evaluateAll((els) => els.map((e) => (e.textContent ?? '').trim()));
    const own = `${letters[0]}${letters[1]}`;
    expect(DATA.words).not.toContain(own);
    await page.locator('#slin').fill(own);
    await page.getByRole('button', { name: 'Lock in' }).click();
    await expect(status(page)).toHaveText('No points');
    const computer = ((await page.locator('.wd.pc b').textContent()) ?? '').trim();
    expect(computer).toMatch(/^[A-Z]+$/);
    expect(computer).not.toBe(own);

    // Both words are on screen: the form asks which one, the player's word first.
    await page.getByRole('button', { name: LINK }).click();
    await expect(page.getByRole('radio', { name: `Your word: ${own}`, exact: true })).toBeChecked();
    await expect(page.getByLabel(`What’s wrong with the word ${own}?`)).toBeVisible();
    await page.getByRole('radio', { name: `The computer’s word: ${computer}`, exact: true }).check();
    await page.getByLabel(`What’s wrong with the word ${computer}?`).fill('Not a football word.');
    const [response] = await Promise.all([
        page.waitForResponse((r) => isReport(r.request())),
        page.getByRole('button', { name: 'Send report' }).click(),
    ]);
    expect(response.status()).toBe(204);
    expect(response.request().postDataJSON()).toEqual({ round: 'longest_word', target: `word:${computer}`, note: 'Not a football word.' });
    await expect(page.getByText(THANKS)).toBeVisible();
});

test('cancel closes the form without sending', async ({ page }) => {
    await register(page);
    const sent: string[] = [];
    page.on('request', (r) => {
        if (isReport(r)) sent.push(r.url());
    });

    await tab(page, 'Step by Step');
    await page.getByRole('button', { name: LINK }).click();
    await page.getByLabel('What’s wrong with this round?').fill('Never mind.');
    await expect(page.getByRole('button', { name: 'Send report' })).toBeEnabled();
    await page.getByRole('button', { name: 'Cancel' }).click();

    await expect(page.getByLabel('What’s wrong with this round?')).toHaveCount(0);
    await expect(page.getByRole('button', { name: LINK })).toBeVisible();
    await expect(page.getByText(THANKS)).toHaveCount(0);
    expect(sent).toEqual([]);

    // An empty note can't be sent.
    await page.getByRole('button', { name: LINK }).click();
    await expect(page.getByRole('button', { name: 'Send report' })).toBeDisabled();
});
