import type { Page, Request, Response } from '@playwright/test';
import { boardLetters, expect, kickOff, nonWord, register, status, tab, test } from './support';

// "Report a problem" on every round page (issue #12, on the boards of issue #13): a button in the match HUD opens the
// form in a sheet; the thanks show in the toast (a polite live region). The board on screen decides what a report is
// about.

const LINK = 'Report a problem';
const THANKS = 'Thanks, we’ll look into it.';
const ROUNDS = ['Longest Word', 'Connections', 'Quickfire', 'Step by Step', 'Associations'];

function isReport(r: Request): boolean {
    return r.method() === 'POST' && /^\/api\/games\/\d+\/report$/.test(new URL(r.url()).pathname);
}

function questionNumber(page: Page) {
    return page.getByTestId('question').getByTestId('question-number');
}

/**
 * Sends the filled form; the API must answer 204 and this report's own thanks must show. An earlier report's thanks
 * (4 s on screen, then fading out) are gone first: still up, they would be restarted instead of a new one shown, and
 * fading out, they would be a second one next to it.
 */
async function submitReport(page: Page): Promise<Response> {
    await expect(page.getByText(THANKS)).toHaveCount(0);
    const [response] = await Promise.all([
        page.waitForResponse((r) => isReport(r.request())),
        page.getByRole('button', { name: 'Send report' }).click(),
    ]);
    expect(response.status()).toBe(204);
    await expect(page.getByText(THANKS)).toBeVisible();
    return response;
}

/** Opens the form, sends a note and returns what the request carried. */
async function sendReport(page: Page, note: string): Promise<{ round: string; target: string; note: string }> {
    await page.getByRole('button', { name: LINK }).click();
    await page.getByLabel(/^What’s wrong with /).fill(note);
    const response = await submitReport(page);
    await expect(page.getByLabel(/^What’s wrong with /)).toHaveCount(0);
    return response.request().postDataJSON();
}

test('every round page has a Report a problem link that sends a report', async ({ page }) => {
    test.setTimeout(120_000);
    await register(page);
    await kickOff(page);

    // Longest Word: no word yet, then the computer's word once the round is over.
    await expect(page.getByRole('button', { name: LINK })).toBeVisible();
    expect(await sendReport(page, 'The letters look odd.')).toEqual({ round: 'longest_word', target: 'word:-', note: 'The letters look odd.' });
    await page.getByRole('button', { name: 'Stop' }).click();
    await expect(status(page)).toHaveText('Make your word');
    await page.getByRole('button', { name: 'No word' }).click();
    await expect(status(page)).toHaveText('No points');
    const computer = ((await page.getByTestId('computer-word').textContent()) ?? '').trim();
    expect(computer).toMatch(/^[A-Z]+$/);
    expect((await sendReport(page, 'Not a football word.')).target).toBe(`word:${computer}`);

    await tab(page, 'Connections');
    expect(await sendReport(page, 'One pair is wrong.')).toEqual({ round: 'connections', target: 'round', note: 'One pair is wrong.' });

    // Quickfire: the question on screen when the form opened, even after the round moves on. The form is modal, so
    // here the round moves on under it by itself: the answer to question 2 shows for a moment, then question 3.
    await tab(page, 'Quickfire');
    expect(await sendReport(page, 'Two options are right.')).toEqual({ round: 'quickfire', target: 'q:1', note: 'Two options are right.' });
    await page.getByRole('button', { name: 'Skip' }).click();
    await expect(questionNumber(page)).toHaveText('Question 2 of 10', { timeout: 15_000 });
    await page.getByRole('button', { name: 'Skip' }).click();
    await expect(status(page)).toHaveText('Skipped');
    await page.getByRole('button', { name: LINK }).click();
    await expect(page.getByLabel('What’s wrong with question 2?')).toBeVisible();
    await expect(questionNumber(page)).toHaveText('Question 3 of 10', { timeout: 15_000 });
    await page.getByLabel('What’s wrong with question 2?').fill('The answer is out of date.');
    const second = await submitReport(page);
    expect(second.request().postDataJSON().target).toBe('q:2');

    await tab(page, 'Step by Step');
    expect(await sendReport(page, 'Clue 3 is wrong.')).toEqual({ round: 'steps', target: 'round', note: 'Clue 3 is wrong.' });

    await tab(page, 'Associations');
    expect(await sendReport(page, 'Column B has two answers.')).toEqual({ round: 'associations', target: 'round', note: 'Column B has two answers.' });
});

// Quickfire once all ten are answered (issue #15): no question is on screen, so the form asks which one the report is
// about, question 1 picked. The button stays through the last answer's pause, after it, after a reload and on the
// finished game (Full Time, then back to the Quickfire tab).
test('a finished Quickfire round can still be reported, about any of its questions', async ({ page }) => {
    test.setTimeout(120_000);
    const PAUSE_MS = 2200;
    const button = page.getByRole('button', { name: LINK });
    await page.clock.install();
    await register(page);
    await kickOff(page);
    await tab(page, 'Quickfire');
    await expect(page.getByTestId('round-intro')).toHaveCount(0);

    const questions: string[] = [];
    for (let i = 0; i < 10; i++) {
        await expect(questionNumber(page)).toHaveText(`Question ${i + 1} of 10`);
        questions.push(((await page.getByTestId('question').getByTestId('question-text').textContent()) ?? '').trim());
        await page.getByRole('button', { name: 'Skip' }).click();
        await expect(status(page)).toHaveText('Skipped');
        await expect(button, `question ${i + 1}: while its answer shows`).toBeVisible();
        await page.clock.fastForward(PAUSE_MS);
    }
    await expect(status(page)).toHaveText('0 points');
    await expect(page.getByTestId('dock').getByText('0 of 10 right.')).toBeVisible();
    await expect(button, 'after the last answer’s pause').toBeVisible();

    // One choice per question, the first picked; picking question 4 reports question 4.
    await button.click();
    const radios = page.getByRole('dialog', { name: LINK }).getByRole('radio');
    await expect(radios).toHaveCount(10);
    for (const [i, q] of questions.entries()) {
        await expect(page.getByRole('radio', { name: `Question ${i + 1}: ${q}`, exact: true })).toBeVisible();
    }
    await expect(page.getByRole('radio', { name: `Question 1: ${questions[0]}`, exact: true })).toBeChecked();
    await expect(page.getByLabel('What’s wrong with question 1?')).toBeVisible();
    await page.getByRole('radio', { name: `Question 4: ${questions[3]}`, exact: true }).check();
    await page.getByLabel('What’s wrong with question 4?').fill('Two options are right.');
    const [response] = await Promise.all([
        page.waitForResponse((r) => isReport(r.request())),
        page.getByRole('button', { name: 'Send report' }).click(),
    ]);
    expect(response.status()).toBe(204);
    expect(response.request().postDataJSON()).toEqual({ round: 'quickfire', target: 'q:4', note: 'Two options are right.' });
    await expect(page.getByText(THANKS)).toBeVisible();

    // A reload with the round done.
    await page.reload();
    await tab(page, 'Quickfire');
    await expect(status(page)).toHaveText('0 points');
    await expect(button, 'after a reload').toBeVisible();

    // The finished game: Full Time (confirmed), then back to Quickfire.
    await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
    await page.getByRole('button', { name: 'Finish game' }).click();
    await expect(page.getByTestId('final-score')).toBeVisible();
    await expect(button).toHaveCount(0);
    await tab(page, 'Quickfire');
    await expect(button, 'on the finished game').toBeVisible();
    await button.click();
    await expect(radios).toHaveCount(10);
    await expect(page.getByRole('radio', { name: `Question 1: ${questions[0]}`, exact: true })).toBeChecked();
});

test('with a word locked in, Longest Word lets the player report the computer’s word', async ({ page }) => {
    await register(page);
    await kickOff(page);
    const letters = await boardLetters(page);
    const own = nonWord(letters);
    await page.getByTestId('dock').getByLabel('Your word').fill(own);
    await page.getByRole('button', { name: 'Lock in' }).click();
    await expect(status(page)).toHaveText('No points');
    const computer = ((await page.getByTestId('computer-word').textContent()) ?? '').trim();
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
    await kickOff(page);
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

test('the thanks are in a polite live region; Full Time has no report button', async ({ page }) => {
    await register(page);
    await kickOff(page);
    await sendReport(page, 'The letters look odd.');
    expect(await page.getByText(THANKS).evaluate((el) => !!el.closest('[role="status"][aria-live="polite"]'))).toBe(true);

    await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
    await page.getByRole('button', { name: 'Finish game' }).click();
    await expect(page.getByTestId('final-score')).toBeVisible();
    await expect(page.getByRole('button', { name: LINK })).toHaveCount(0);
});

// The placement (lead decision): on every round page the button shows without opening anything first, at least
// 44x44 and inside the viewport; the form opens over the page (a dialog), so the board, the stage and the dock keep
// their boxes and the document does not scroll or overflow sideways (320 and 360 px wide too). Chromium only: these
// set their own viewports.
for (const v of [
    { width: 320, height: 640 },
    { width: 360, height: 640 },
    { width: 390, height: 844 },
    { width: 768, height: 1024 },
    { width: 1280, height: 800 },
]) {
    test.describe(`${v.width}x${v.height}`, () => {
        test.use({ viewport: v, hasTouch: v.width < 768 });

        test('every round shows the button; the form opens in a dialog over the board', async ({ page }, info) => {
            test.skip(info.project.name !== 'chromium', 'sets its own viewports');
            await register(page);
            await kickOff(page);
            const boxes = async () => JSON.stringify(await Promise.all(['board', 'stage', 'dock'].map((id) => page.getByTestId(id).boundingBox())));

            for (const round of ROUNDS) {
                await tab(page, round);
                const button = page.getByRole('button', { name: LINK });
                await expect(button, `${round}: the button`).toBeVisible();
                const box = (await button.boundingBox())!;
                expect(box.width, `${round}: width`).toBeGreaterThanOrEqual(44);
                expect(box.height, `${round}: height`).toBeGreaterThanOrEqual(44);
                expect(box.x, `${round}: left`).toBeGreaterThanOrEqual(0);
                expect(box.y, `${round}: top`).toBeGreaterThanOrEqual(0);
                expect(box.x + box.width, `${round}: right`).toBeLessThanOrEqual(v.width);
                expect(box.y + box.height, `${round}: bottom`).toBeLessThanOrEqual(v.height);
                const widths = await page.evaluate(() => ({ scroll: document.documentElement.scrollWidth, inner: window.innerWidth }));
                expect(widths.scroll, `${round}: document scrollWidth`).toBeLessThanOrEqual(widths.inner);

                const before = await boxes();
                await button.click();
                const dialog = page.getByRole('dialog', { name: LINK });
                await expect(dialog, `${round}: the dialog`).toBeVisible();
                await expect(dialog.getByLabel(/^What’s wrong with /)).toBeVisible();
                expect(await boxes(), `${round}: board, stage and dock boxes with the form open`).toBe(before);
                const doc = await page.evaluate(() => ({ scroll: document.documentElement.scrollHeight, inner: window.innerHeight }));
                expect(doc.scroll, `${round}: document scrollHeight`).toBeLessThanOrEqual(doc.inner);
                await page.keyboard.press('Escape');
                await expect(dialog).toHaveCount(0);
                await expect(button).toBeFocused();
            }
        });
    });
}
