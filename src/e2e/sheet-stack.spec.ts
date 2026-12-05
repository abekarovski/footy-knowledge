import type { Locator } from '@playwright/test';
import { expect, kickOff, register, test } from './support';

// Two open sheets (issue #72, ui/Sheet.vue): the one opened last is on top. It paints over the other, keeps Tab inside
// itself and is the only one Escape closes. Below 1024 px the Rules sheet is the lower one; the New game button behind
// its backdrop is clicked from the test, so the confirm opens over it.

const CONFIRM = 'Start a new game? Your score will be cleared and new letters drawn.';

/** The layer of a sheet: its backdrop and panel, the element that is stacked. */
function layer(dialog: Locator): Locator {
    return dialog.locator('..');
}

test.use({ viewport: { width: 390, height: 844 } });

test('a confirm over a sheet is on top, keeps the focus and takes Escape alone', async ({ page }) => {
    await register(page);
    await kickOff(page);

    await page.getByRole('button', { name: 'Rules', exact: true }).click();
    const rules = page.getByRole('dialog').filter({ has: page.getByRole('button', { name: 'Close' }) });
    await expect(rules).toBeVisible();
    await expect(rules.getByRole('button', { name: 'Close' })).toBeFocused();
    await expect(layer(rules)).toHaveCSS('z-index', '50');

    await page.getByRole('button', { name: 'New game', exact: true }).dispatchEvent('click');
    const confirm = page.getByRole('dialog', { name: CONFIRM });
    const ok = confirm.getByRole('button', { name: 'Start over' });
    const cancel = confirm.getByRole('button', { name: 'Cancel' });
    await expect(ok).toBeFocused();
    await expect(layer(confirm)).toHaveCSS('z-index', '51');
    await expect(layer(rules)).toHaveCSS('z-index', '50');

    // Tab and Shift+Tab stay in the confirm.
    await page.keyboard.press('Tab');
    await expect(cancel).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(ok).toBeFocused();
    await page.keyboard.press('Shift+Tab');
    await expect(cancel).toBeFocused();

    // Escape closes the confirm only; the focus goes back into the sheet under it.
    await page.keyboard.press('Escape');
    await expect(confirm).toHaveCount(0);
    await expect(rules).toBeVisible();
    await expect(rules.getByRole('button', { name: 'Close' })).toBeFocused();

    // Now the sheet is on top again: it keeps Tab and Escape closes it.
    await page.keyboard.press('Tab');
    await expect(rules.getByRole('button', { name: 'Close' })).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);

    // A lone sheet is back at the bottom of the stack.
    await page.getByRole('button', { name: 'New game', exact: true }).click();
    await expect(ok).toBeFocused();
    await expect(layer(confirm)).toHaveCSS('z-index', '50');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
});
