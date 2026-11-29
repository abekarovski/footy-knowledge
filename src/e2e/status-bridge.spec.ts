import type { Page } from '@playwright/test';
import { expect, kickOff, register, status, tab, test } from './support';

// The status line and the round result plate in the dock (issue #13). Every board teleports its head text and buttons
// into #dock-status and #dock-action as kit/StatusLine, or as kit/RoundResult with the "Next: …" button once the round
// has ended. These tests state the contract for whatever board is on the stage: one status head, one live region,
// everything inside the dock.

const ROUNDS = ['Longest Word', 'Connections', 'Quickfire', 'Step by Step', 'Associations'];

/** Connections, finished with nothing linked: the quickest round end (same steps as match.spec.ts). */
async function finishConnections(page: Page): Promise<void> {
    await tab(page, 'Connections');
    await expect(status(page)).toHaveText('10 left to link');
    await page.getByRole('button', { name: 'Finish' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Finish' }).click();
    await expect(status(page)).toHaveText('+0 points');
}

/** The number of aria-live regions around the status head, itself included: 1 means they are not nested. */
function liveRegionsAround(page: Page): Promise<number> {
    return status(page).evaluate((el) => {
        let n = 0;
        for (let node: Element | null = el; node; node = node.parentElement) {
            if (node.hasAttribute('aria-live')) n++;
        }
        return n;
    });
}

test.describe('status line and result plate: one head, one live region', () => {
    test('there is exactly one status head on every round', async ({ page }) => {
        await register(page);
        await kickOff(page);
        for (const name of ROUNDS) {
            await tab(page, name);
            await expect(status(page), name).toBeVisible();
            await expect(page.getByTestId('status-head'), name).toHaveCount(1);
        }
    });

    test('the status head sits in one polite live region, not nested in another', async ({ page }) => {
        await register(page);
        await kickOff(page);
        await expect(status(page)).toHaveText('Pick the letters');
        expect(await liveRegionsAround(page)).toBe(1);
        expect(await status(page).evaluate((el) => !!el.closest('[aria-live="polite"]'))).toBe(true);

        await finishConnections(page);
        expect(await liveRegionsAround(page), 'result plate').toBe(1);
    });

    test('a finished round shows its result with the same "Next: …" button, once', async ({ page }) => {
        await register(page);
        await kickOff(page);
        await finishConnections(page);

        await expect(page.getByTestId('status-head')).toHaveCount(1);
        await expect(page.getByText('0 of 10 linked. Dashed lines show the ones you missed.')).toBeVisible();
        const next = page.getByRole('button', { name: 'Next: Quickfire' });
        await expect(next).toHaveCount(1);
        await next.click();
        await expect(page.getByRole('tab', { name: 'Quickfire', exact: true, selected: true })).toBeVisible();
        await expect(page.getByTestId('status-head')).toHaveCount(1);
        await expect(status(page)).toHaveText('Question 1 of 10');
    });

    test('the board buttons keep their names and work', async ({ page }) => {
        await register(page);
        await kickOff(page);
        await expect(page.getByRole('button', { name: 'Stop' })).toBeEnabled();
        await page.getByRole('button', { name: 'Stop' }).click();
        await expect(status(page)).toHaveText('Make your word');
        await expect(page.getByRole('button', { name: 'No word' })).toBeVisible();
        await page.getByRole('button', { name: 'No word' }).click();
        await expect(status(page)).toHaveText('No points');
        await expect(page.getByRole('button', { name: 'Next: Connections' })).toBeVisible();
    });
});

test.describe('status line and result plate: in the dock of the match shell', () => {
    test('the status head and the board buttons sit inside the dock, not the stage', async ({ page }) => {
        await register(page);
        await kickOff(page);
        const dock = page.getByTestId('dock');
        const stage = page.getByTestId('stage');

        await expect(dock.getByTestId('status-head')).toHaveText('Pick the letters');
        await expect(page.getByTestId('status-head')).toHaveCount(1);
        await expect(stage.getByTestId('status-head')).toHaveCount(0);
        await expect(dock.getByRole('button', { name: 'Stop' })).toBeVisible();
        await expect(stage.getByRole('button', { name: 'Stop' })).toHaveCount(0);

        await tab(page, 'Quickfire');
        await expect(dock.getByTestId('status-head')).toHaveCount(1);
        await expect(dock.getByRole('button', { name: 'Skip' })).toBeVisible();
        await expect(stage.getByRole('button', { name: 'Skip' })).toHaveCount(0);
    });

    test('the result plate and "Next: …" sit inside the dock, the status line is replaced by it', async ({ page }) => {
        await register(page);
        await kickOff(page);
        const dock = page.getByTestId('dock');
        const stage = page.getByTestId('stage');

        await finishConnections(page);
        await expect(dock.getByTestId('round-result')).toBeVisible();
        await expect(dock.getByTestId('round-result').getByTestId('status-head')).toHaveText('+0 points');
        await expect(dock.getByTestId('round-result').getByText('0 of 10 linked.')).toBeVisible();
        await expect(page.getByTestId('status-head')).toHaveCount(1);
        await expect(dock.getByRole('button', { name: 'Next: Quickfire' })).toBeVisible();
        await expect(stage.getByRole('button', { name: /^Next: / })).toHaveCount(0);
        expect(await liveRegionsAround(page)).toBe(1);
    });

    test('the #dock-status element stays mounted while its content changes', async ({ page }) => {
        await register(page);
        await kickOff(page);
        await expect(page.getByTestId('dock').getByTestId('status-head')).toHaveText('Pick the letters');
        await page.evaluate(() => document.getElementById('dock-status')?.setAttribute('data-probe', 'kept'));

        await finishConnections(page);
        await expect(page.getByTestId('dock').getByTestId('round-result')).toBeVisible();
        expect(await page.evaluate(() => document.getElementById('dock-status')?.getAttribute('data-probe'))).toBe('kept');
    });
});
