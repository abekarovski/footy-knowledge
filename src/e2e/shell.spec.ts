import type { Page } from '@playwright/test';
import { expect, fixture, signedInStubs, stubApi, tab, test } from './support';

// The app shell of issue #13 stage 2 (layouts/AppShell.vue, App.vue, ConfirmDialog.vue, the toast of a refused move).
// The API is stubbed with the fixtures in src/e2e/fixtures; the nav's own layout per viewport is also in layout.spec.ts.

const NEW_GAME_QUESTION = 'Start a new game? Your score will be cleared and new letters drawn.';

/** The match page with the "New game" confirm opened (TitleBand's button, which stays on /play until stage 3). */
async function openConfirmOnMatch(page: Page) {
    await stubApi(page, signedInStubs());
    await page.goto('/play');
    await page.getByRole('button', { name: 'New game' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toContainText(NEW_GAME_QUESTION);
    return dialog;
}

test.describe('the nav', () => {
    test('has Home, Leaderboard, My games and Account, and marks the page you are on', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await page.goto('/leaderboard');

        const nav = page.getByTestId('app-nav');
        await expect(page.getByRole('navigation', { name: 'Main' })).toHaveCount(1);
        await expect(nav).toBeVisible();
        await expect(nav.getByRole('link', { name: 'Home' })).toHaveAttribute('href', '/');
        await expect(nav.getByRole('link', { name: 'Leaderboard' })).toHaveAttribute('href', '/leaderboard');
        await expect(nav.getByRole('link', { name: 'My games' })).toHaveAttribute('href', '/history');
        await expect(nav.getByRole('button', { name: 'Account' })).toBeVisible();
        await expect(nav.getByRole('link', { name: 'Leaderboard' })).toHaveAttribute('aria-current', 'page');
        await expect(nav.getByRole('link', { name: 'Home' })).not.toHaveAttribute('aria-current', 'page');

        await nav.getByRole('link', { name: 'My games' }).click();
        await expect(page).toHaveURL(/\/history$/);
        await expect(nav.getByRole('link', { name: 'My games' })).toHaveAttribute('aria-current', 'page');
    });

    test('Account opens a sheet with the player’s name; Escape closes it', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await page.goto('/leaderboard');

        const account = page.getByTestId('app-nav').getByRole('button', { name: 'Account' });
        await account.click();
        const dialog = page.getByRole('dialog', { name: 'Account' });
        await expect(dialog).toBeVisible();
        await expect(dialog.getByTestId('account-name')).toHaveText('Sam Keeper');
        await expect(dialog.getByRole('button', { name: 'Log out' })).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(dialog).toHaveCount(0);
        await expect(account).toBeFocused();
    });

    test('Log out ends the session and goes to the login page', async ({ page }) => {
        const unexpected = await stubApi(page, signedInStubs({ 'POST /api/auth/logout': {} }));
        await page.goto('/leaderboard');
        await page.getByTestId('app-nav').getByRole('button', { name: 'Account' }).click();

        const loggedOut = page.waitForRequest((r) => r.method() === 'POST' && new URL(r.url()).pathname === '/api/auth/logout');
        await page.getByRole('dialog', { name: 'Account' }).getByRole('button', { name: 'Log out' }).click();
        await loggedOut;
        await expect(page).toHaveURL(/\/login/);
        await expect(page.getByRole('dialog')).toHaveCount(0);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('no page has a <details> element', async ({ page }) => {
        await stubApi(page, signedInStubs());
        for (const path of ['/leaderboard', '/history', '/play']) {
            await page.goto(path);
            await expect(page.getByTestId('loading')).toHaveCount(0);
            await expect(page.locator('details'), `${path} has a <details>`).toHaveCount(0);
        }
    });

    test.describe('on a phone (390x844)', () => {
        test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

        test('the bottom bar sits on the bottom edge on My games and is not there on the match', async ({ page }) => {
            await stubApi(page, signedInStubs());
            await page.goto('/history');
            const nav = page.getByTestId('app-nav');
            await expect(nav).toBeVisible();
            const box = (await nav.boundingBox())!;
            expect(box.y + box.height).toBeGreaterThanOrEqual(843);
            expect(box.y + box.height).toBeLessThanOrEqual(845);
            expect(box.height).toBeGreaterThanOrEqual(48);

            await page.goto('/play');
            await expect(page.getByRole('tab', { name: 'Longest Word' })).toBeVisible();
            await expect(page.getByTestId('app-nav')).toBeHidden();
        });
    });

    test.describe('on a desktop (1280x800)', () => {
        test.use({ viewport: { width: 1280, height: 800 }, hasTouch: false });

        test('the nav is a left rail, on the match too', async ({ page }) => {
            await stubApi(page, signedInStubs());
            for (const path of ['/leaderboard', '/play']) {
                await page.goto(path);
                const nav = page.getByTestId('app-nav');
                await expect(nav, path).toBeVisible();
                const box = (await nav.boundingBox())!;
                expect(box.x, `${path}: left edge`).toBeLessThanOrEqual(1);
                expect(box.height, `${path}: a rail is taller than wide`).toBeGreaterThan(box.width);
            }
        });
    });
});

test.describe('the confirm dialog', () => {
    test('is a dialog with the question and its buttons; Cancel closes it, Escape too', async ({ page }) => {
        const dialog = await openConfirmOnMatch(page);
        await expect(dialog).toHaveAttribute('aria-modal', 'true');
        await expect(dialog.getByRole('button', { name: 'Start over' })).toBeVisible();
        await dialog.getByRole('button', { name: 'Cancel' }).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);

        await page.getByRole('button', { name: 'New game' }).click();
        await expect(page.getByRole('dialog')).toContainText(NEW_GAME_QUESTION);
        await page.keyboard.press('Escape');
        await expect(page.getByRole('dialog')).toHaveCount(0);
    });

    test.describe('on a phone (390x844)', () => {
        test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

        test('is a bottom sheet', async ({ page }) => {
            const dialog = await openConfirmOnMatch(page);
            await expect
                .poll(async () => {
                    const box = (await dialog.boundingBox())!;
                    return [Math.round(box.x), Math.round(box.width), Math.round(box.y + box.height)];
                })
                .toEqual([0, 390, 844]);
        });
    });

    test.describe('on a desktop (1280x800)', () => {
        test.use({ viewport: { width: 1280, height: 800 }, hasTouch: false });

        test('is a centred dialog', async ({ page }) => {
            const dialog = await openConfirmOnMatch(page);
            await expect
                .poll(async () => {
                    const box = (await dialog.boundingBox())!;
                    return [Math.abs(box.x + box.width / 2 - 640) <= 2, Math.abs(box.y + box.height / 2 - 400) <= 4, box.y + box.height < 800];
                })
                .toEqual([true, true, true]);
        });
    });
});

test.describe('a refused move', () => {
    test('a 409 shows its message as a toast, not only in the status line', async ({ page }) => {
        const game = fixture<{ id: number }>('current-game.json');
        const message = 'This round is already finished.';
        await stubApi(
            page,
            signedInStubs({
                [`POST /api/games/${game.id}/connections/match`]: { status: 409, json: { message } },
                [`GET /api/games/${game.id}`]: { json: game },
            }),
        );
        await page.goto('/play');
        await tab(page, 'Connections');
        await page.getByTestId('connections-left').getByRole('button').first().click();
        await page.getByTestId('connections-right').getByRole('button').first().click();

        const toast = page.getByRole('status').filter({ hasText: message });
        await expect(toast).toBeVisible();
    });

    test('a 422 shows its message as a toast', async ({ page }) => {
        const game = fixture<{ id: number }>('current-game.json');
        const message = 'That item is not on the board.';
        await stubApi(
            page,
            signedInStubs({
                [`POST /api/games/${game.id}/connections/match`]: { status: 422, json: { message, errors: { left_id: [message] } } },
            }),
        );
        await page.goto('/play');
        await tab(page, 'Connections');
        await page.getByTestId('connections-left').getByRole('button').first().click();
        await page.getByTestId('connections-right').getByRole('button').first().click();

        await expect(page.getByRole('status').filter({ hasText: message })).toBeVisible();
    });
});
