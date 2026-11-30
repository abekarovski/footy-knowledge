import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import type { Locator, Page } from '@playwright/test';
import { expect, test } from './support';

// The ui/ parts on /dev/kit (issue #13, stage 1b): every part in every state, the Sheet's layout and focus, the toast
// queue, NumberRoll's text and direction, and that every animation on the page moves transform and opacity only.
// /dev/kit is open without a login on a local stack (APP_ENV=local).

/** Every state element of pages/devkit/UiDemos.vue. */
const STATES = [
    'ui-button-primary',
    'ui-button-secondary',
    'ui-button-ghost',
    'ui-button-danger',
    'ui-button-pressed',
    'ui-button-disabled',
    'ui-button-busy',
    'ui-button-icon',
    'ui-button-small',
    'ui-button-large',
    'ui-sheet-open',
    'ui-toast-info',
    'ui-toast-error',
    'ui-toast-success',
    'ui-skeleton-line',
    'ui-skeleton-lines',
    'ui-skeleton-block',
    'ui-skeleton-circle',
    'ui-icon-all',
    'ui-icon-labelled',
    'ui-number-roll',
    'ui-number-roll-add',
    'ui-number-roll-subtract',
    'ui-ring-normal',
    'ui-ring-urgent',
    'ui-ring-kit',
    'ui-ring-empty',
    'ui-chip-neutral',
    'ui-chip-you',
    'ui-chip-right',
    'ui-chip-wrong',
    'ui-chip-kit',
    'ui-chip-tried',
];

/** Keyframe keys an animation may carry: the bookkeeping ones plus transform and opacity. */
const ALLOWED_KEYS = ['offset', 'computedOffset', 'easing', 'composite', 'transform', 'opacity'];

async function openKit(page: Page): Promise<Locator> {
    await page.goto('/dev/kit');
    const section = page.getByTestId('devkit-ui');
    await expect(section).toBeVisible();
    return section;
}

async function containsFocus(locator: Locator): Promise<boolean> {
    return locator.evaluate((el) => el.contains(document.activeElement));
}

test.describe('1280x800', () => {
    test.use({ viewport: { width: 1280, height: 800 } });

    test('the section has a heading and every state is visible', async ({ page }) => {
        const section = await openKit(page);
        await expect(section.getByRole('heading', { level: 2 })).toBeVisible();
        for (const id of STATES) {
            await expect(page.getByTestId(id), id).toBeVisible();
        }
    });

    test('buttons are real buttons, at least 48 px tall, in the display face', async ({ page }) => {
        const section = await openKit(page);
        for (const id of STATES.filter((s) => s.startsWith('ui-button-'))) {
            const button = page.getByTestId(id);
            expect(await button.evaluate((el) => el.tagName), id).toBe('BUTTON');
            await expect(button, id).toHaveAttribute('type', 'button');
        }
        for (const button of await section.getByRole('button').all()) {
            const box = await button.boundingBox();
            expect(box, (await button.textContent()) ?? '').not.toBeNull();
            expect(box!.height, (await button.textContent()) ?? '').toBeGreaterThanOrEqual(48);
        }
        const primary = page.getByTestId('ui-button-primary');
        await expect(primary).toHaveCSS('font-family', /Barlow Condensed/);
        await expect(primary).toHaveCSS('font-style', 'italic');
        await expect(primary).toHaveCSS('font-weight', '800');
        await expect(primary).toHaveCSS('text-transform', 'uppercase');
    });

    test('button states: pressed, disabled, busy', async ({ page }) => {
        await openKit(page);
        await expect(page.getByTestId('ui-button-pressed')).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByTestId('ui-button-disabled')).toBeDisabled();
        await expect(page.getByTestId('ui-button-busy')).toHaveAttribute('aria-busy', 'true');
        await expect(page.getByTestId('ui-button-primary')).not.toHaveAttribute('aria-busy', 'true');
    });

    test('the sheet is a centred dialog, closes on Escape and returns focus', async ({ page }) => {
        await openKit(page);
        const opener = page.getByTestId('ui-sheet-open');
        const dialog = page.getByRole('dialog', { name: 'Demo sheet' });
        await expect(dialog).toHaveCount(0);

        await opener.click();
        await expect(dialog).toBeVisible();
        await expect(dialog).toHaveAttribute('aria-modal', 'true');
        await expect(dialog).toHaveCSS('border-top-left-radius', '22px');
        await expect.poll(() => containsFocus(dialog)).toBe(true);
        const box = (await dialog.boundingBox())!;
        expect(Math.abs(box.x + box.width / 2 - 640)).toBeLessThanOrEqual(2);
        expect(Math.abs(box.y + box.height / 2 - 400)).toBeLessThanOrEqual(2);
        expect(box.width).toBeLessThan(1280);

        await page.keyboard.press('Escape');
        await expect(dialog).toHaveCount(0);
        await expect(opener).toBeFocused();
    });

    test('the sheet closes on the backdrop and on its own button', async ({ page }) => {
        await openKit(page);
        const opener = page.getByTestId('ui-sheet-open');
        const dialog = page.getByRole('dialog', { name: 'Demo sheet' });

        await opener.click();
        await expect(dialog).toBeVisible();
        await page.mouse.click(20, 20);
        await expect(dialog).toHaveCount(0);
        await expect(opener).toBeFocused();

        await opener.click();
        await dialog.getByRole('button', { name: 'Close' }).click();
        await expect(dialog).toHaveCount(0);
        await expect(opener).toBeFocused();
    });

    test('toasts show in a status region with icon and text, and go away', async ({ page }) => {
        await openKit(page);
        const kinds = [
            ['info', 'An info toast.'],
            ['error', 'An error toast.'],
            ['success', 'A success toast.'],
        ] as const;
        for (const [kind, text] of kinds) {
            await page.getByTestId(`ui-toast-${kind}`).click();
            const region = page.getByRole('status').filter({ hasText: text });
            await expect(region).toBeVisible();
            await expect(region).toHaveAttribute('aria-live', 'polite');
            const toast = region.locator(`[data-kind="${kind}"]`).filter({ hasText: text });
            await expect(toast).toBeVisible();
            await expect(toast.locator('svg').first()).toBeVisible();
        }
        // The success toast goes at once with its dismiss button; the others dismiss themselves.
        await page
            .locator('[data-kind="success"]')
            .filter({ hasText: 'A success toast.' })
            .getByRole('button', { name: 'Dismiss' })
            .click();
        await expect(page.getByText('A success toast.')).toHaveCount(0, { timeout: 1_000 });
        await expect(page.getByText('An info toast.')).toHaveCount(0);
        await expect(page.getByText('An error toast.')).toHaveCount(0);
    });

    test('NumberRoll ends at 0, 10, 5 (reduced motion: plain text)', async ({ page }) => {
        await openKit(page);
        const roll = page.getByTestId('ui-number-roll');
        await expect(roll).toHaveText('0', { useInnerText: false });
        await page.getByTestId('ui-number-roll-add').click();
        await expect.poll(() => roll.evaluate((el) => el.textContent)).toBe('10');
        expect(await roll.getAttribute('data-roll')).toBeNull();
        await page.getByTestId('ui-number-roll-subtract').click();
        await expect.poll(() => roll.evaluate((el) => el.textContent)).toBe('5');
        expect(await roll.getAttribute('data-roll')).toBeNull();
    });

    test('the urgent ring is marked; the skeleton does not shimmer under reduced motion', async ({ page }) => {
        await openKit(page);
        await expect(page.getByTestId('ui-ring-urgent')).toHaveAttribute('data-urgent', 'true');
        await expect(page.getByTestId('ui-ring-normal')).toHaveAttribute('data-urgent', 'false');
        await expect(page.getByTestId('ui-ring-normal')).toHaveAttribute('role', 'progressbar');
        await expect(page.getByTestId('ui-ring-normal')).toHaveAttribute('aria-valuenow', /\d+/);
        expect(await page.getByTestId('ui-skeleton-line').evaluate((el) => el.getAnimations({ subtree: true }).length)).toBe(0);
    });

    test('chips: right and wrong carry an icon and text, tried guesses are struck', async ({ page }) => {
        await openKit(page);
        for (const [id, label] of [
            ['ui-chip-right', 'Right'],
            ['ui-chip-wrong', 'Wrong'],
        ] as const) {
            const chip = page.getByTestId(id);
            await expect(chip.getByRole('img', { name: label })).toBeVisible();
            await expect(chip).not.toHaveText('');
        }
        await expect(page.getByTestId('ui-chip-tried')).toHaveCSS('text-decoration-line', 'line-through');
        await expect(page.getByTestId('ui-icon-labelled').getByRole('img', { name: 'Sound on' })).toBeVisible();
        // One decorative icon per ICONS entry, counted from the object in ui/Icon.vue so a new icon needs no edit here.
        const source = readFileSync(fileURLToPath(new URL('../resources/js/ui/Icon.vue', import.meta.url)), 'utf8');
        const entries = /export const ICONS = \{([^}]*)\} as const;/.exec(source)?.[1].match(/^\s+\w+(?::\s*\w+)?,$/gm) ?? [];
        expect(entries.length).toBeGreaterThan(0);
        expect(await page.getByTestId('ui-icon-all').locator('svg[aria-hidden="true"]').count()).toBe(entries.length);
        await expect(page.getByTestId('ui-icon-all').locator('svg.lucide-bell')).toHaveCount(1);
    });
});

test.describe('390x844', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('the sheet is a bottom sheet across the full width', async ({ page }) => {
        await openKit(page);
        const opener = page.getByTestId('ui-sheet-open');
        await opener.click();
        const dialog = page.getByRole('dialog', { name: 'Demo sheet' });
        await expect(dialog).toBeVisible();
        await expect(dialog).toHaveAttribute('aria-modal', 'true');
        await expect(dialog).toHaveCSS('border-top-left-radius', '22px');
        const box = (await dialog.boundingBox())!;
        expect(box.x).toBe(0);
        expect(box.width).toBe(390);
        expect(Math.abs(box.y + box.height - 844)).toBeLessThanOrEqual(1);

        await page.keyboard.press('Escape');
        await expect(dialog).toHaveCount(0);
        await expect(opener).toBeFocused();
    });

    test('no horizontal overflow', async ({ page }) => {
        await openKit(page);
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
    });
});

test.describe('motion on', () => {
    test.use({ viewport: { width: 1280, height: 800 }, reducedMotion: 'no-preference' });

    test('NumberRoll rolls up for more and down for less, then shows the plain value', async ({ page }) => {
        await openKit(page);
        const roll = page.getByTestId('ui-number-roll');
        await expect(roll).toHaveText('0');

        /** Clicks the button and reads the roll's direction in the frame after Vue re-rendered. */
        async function clickAndReadDirection(button: string): Promise<string | undefined> {
            return page.evaluate(async (testId) => {
                (document.querySelector(`[data-testid="${testId}"]`) as HTMLElement).click();
                await new Promise((r) => requestAnimationFrame(() => r(null)));
                return (document.querySelector('[data-testid="ui-number-roll"]') as HTMLElement).dataset.roll;
            }, button);
        }

        expect(await clickAndReadDirection('ui-number-roll-add')).toBe('up');
        await expect.poll(() => roll.evaluate((el) => el.textContent)).toBe('10');
        await expect(roll).not.toHaveAttribute('data-roll', /.+/);

        expect(await clickAndReadDirection('ui-number-roll-subtract')).toBe('down');
        await expect.poll(() => roll.evaluate((el) => el.textContent)).toBe('5');
        await expect(roll).not.toHaveAttribute('data-roll', /.+/);
    });

    test('every animation on the page moves transform and opacity only', async ({ page }) => {
        // Samples document.getAnimations() every frame from the first paint on, so short transitions are seen too.
        await page.addInitScript(() => {
            const seen: Record<string, string[]> = {};
            (window as unknown as { __animKeys: Record<string, string[]> }).__animKeys = seen;
            const sample = () => {
                for (const a of document.getAnimations()) {
                    const effect = a.effect as KeyframeEffect | null;
                    if (!effect) continue;
                    const target = effect.target as Element | null;
                    const name =
                        (a as CSSAnimation).animationName ?? (a as CSSTransition).transitionProperty ?? 'script';
                    const where = target ? `${target.tagName.toLowerCase()}.${target.getAttribute('class') ?? ''}` : '?';
                    const keys = new Set<string>();
                    for (const frame of effect.getKeyframes()) for (const k of Object.keys(frame)) keys.add(k);
                    seen[`${name} on ${where}`] = [...keys];
                }
                requestAnimationFrame(sample);
            };
            requestAnimationFrame(sample);
        });
        await openKit(page);

        await page.getByTestId('ui-sheet-open').click();
        await expect(page.getByRole('dialog', { name: 'Demo sheet' })).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.getByRole('dialog', { name: 'Demo sheet' })).toHaveCount(0);
        await page.getByTestId('ui-toast-info').click();
        await page
            .locator('[data-kind="info"]')
            .filter({ hasText: 'An info toast.' })
            .getByRole('button', { name: 'Dismiss' })
            .click();
        await page.getByTestId('ui-number-roll-add').click();
        await page.getByTestId('ui-number-roll-subtract').click();
        const primary = (await page.getByTestId('ui-button-primary').boundingBox())!;
        await page.mouse.move(primary.x + primary.width / 2, primary.y + primary.height / 2);
        await page.mouse.down();
        await page.waitForTimeout(150);
        await page.mouse.up();
        await page.waitForTimeout(800);

        const seen = await page.evaluate(() => (window as unknown as { __animKeys: Record<string, string[]> }).__animKeys);
        expect(Object.keys(seen).length, 'animations sampled').toBeGreaterThan(0);
        const offending = Object.entries(seen)
            .filter(([, keys]) => keys.some((k) => !ALLOWED_KEYS.includes(k)))
            .map(([what, keys]) => `${what}: ${keys.join(', ')}`);
        expect(offending).toEqual([]);
    });
});
