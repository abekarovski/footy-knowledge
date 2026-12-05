import type { Locator, Page } from '@playwright/test';
import { expect, outOf, test } from './support';

// The HUD parts of kit/ on /dev/kit (issue #13, stage 1e): ScoreBug, RoundRail, StatusLine, RoundResult, RoundIntro
// and PointsFly from pages/devkit/KitHudDemos.vue. The chromium and mobile projects run with reduced motion; the
// "motion on" blocks switch it off for their tests. /dev/kit is open without a login on a local stack.

/** Every state element of pages/devkit/KitHudDemos.vue. */
const STATES = [
    'kit-scorebug-default',
    'kit-scorebug-plain',
    'kit-scorebug-add',
    'kit-scorebug-subtract',
    'kit-rail-rail',
    'kit-rail-list',
    'kit-status-neutral',
    'kit-status-right',
    'kit-status-wrong',
    'kit-result-plate',
    'kit-intro-play',
    'kit-points-plus',
    'kit-points-minus',
    'kit-bell-none',
    'kit-bell-3',
    'kit-bell-many',
    'kit-bell-ring',
    'kit-notifications-empty',
    'kit-notifications-list',
    'kit-notifications-actions',
];

/** The rail's tabs in play order, their kit colour token and the demo's done state and score. */
const ROUNDS: { title: string; token: string; score: number | null }[] = [
    { title: 'Longest Word', token: '--kit-longest-word', score: 18 },
    { title: 'Connections', token: '--kit-connections', score: 14 },
    { title: 'Quickfire', token: '--kit-quickfire', score: 35 },
    { title: 'Step by Step', token: '--kit-steps', score: null },
    { title: 'Associations', token: '--kit-associations', score: null },
    { title: 'Full Time', token: '--c-floodlight', score: null },
];

/** The demo ScoreBug's start: the done rounds' scores. */
const START_TOTAL = 18 + 14 + 35;
const MAX = 190;

/** Keyframe keys an animation may carry: the bookkeeping ones plus transform and opacity. */
const ALLOWED_KEYS = ['offset', 'computedOffset', 'easing', 'composite', 'transform', 'opacity'];

async function openHud(page: Page): Promise<Locator> {
    await page.goto('/dev/kit');
    const section = page.getByTestId('devkit-kit-hud');
    await expect(section).toBeVisible();
    return section;
}

/** The computed colour of a probe element coloured with the token, e.g. "rgb(255, 159, 28)". */
function tokenColour(page: Page, token: string): Promise<string> {
    return page.evaluate((name) => {
        const probe = document.createElement('span');
        probe.style.color = `var(${name})`;
        document.body.append(probe);
        const colour = getComputedStyle(probe).color;
        probe.remove();
        return colour;
    }, token);
}

/** The text of the ScoreBug's score element (textContent, which is what outOf matches). */
function scoreOf(page: Page): Locator {
    return page.getByTestId('kit-scorebug-default').getByTestId('score');
}

/** Records, from the first paint on, whether an element with the test id was ever added to the document. */
async function watchFor(page: Page, testId: string): Promise<void> {
    await page.addInitScript((id) => {
        const w = window as unknown as { __seen: Record<string, boolean> };
        w.__seen = w.__seen ?? {};
        w.__seen[id] = false;
        new MutationObserver(() => {
            if (document.querySelector(`[data-testid="${id}"]`)) w.__seen[id] = true;
        }).observe(document, { childList: true, subtree: true });
    }, testId);
}

function seen(page: Page, testId: string): Promise<boolean> {
    return page.evaluate((id) => (window as unknown as { __seen: Record<string, boolean> }).__seen[id], testId);
}

test('the HUD section shows every part in every state', async ({ page }) => {
    const section = await openHud(page);
    await expect(section.getByRole('heading', { level: 2 })).toBeVisible();
    for (const id of STATES) await expect(section.getByTestId(id), id).toBeVisible();
});

test('the bell shows no badge at 0, the count up to 9 and 9+ above, always named Notifications', async ({ page }) => {
    const section = await openHud(page);
    for (const [id, text] of [
        ['kit-bell-none', null],
        ['kit-bell-3', '3'],
        ['kit-bell-many', '9+'],
        ['kit-bell-ring', null],
    ] as const) {
        const demo = section.getByTestId(id);
        const bell = demo.getByRole('button', { name: 'Notifications' });
        await expect(bell, id).toBeVisible();
        const box = (await bell.boundingBox())!;
        expect(box.width, `${id} width`).toBeGreaterThanOrEqual(48);
        expect(box.height, `${id} height`).toBeGreaterThanOrEqual(48);
        if (text === null) {
            await expect(demo.getByTestId('bell-badge'), id).toHaveCount(0);
        } else {
            await expect(demo.getByTestId('bell-badge'), id).toHaveText(text);
            await expect(demo.getByTestId('bell-badge'), id).toHaveAttribute('aria-hidden', 'true');
        }
    }
    await expect(section.getByTestId('kit-bell-3').getByRole('button', { name: 'Notifications' })).toHaveAccessibleDescription('3 unread');
    await expect(section.getByTestId('kit-bell-many').getByRole('button', { name: 'Notifications' })).toHaveAccessibleDescription('12 unread');
});

test('Ring raises the demo bell\'s badge and restarts the shake on its icon, which assistive tech does not see', async ({ page }) => {
    const section = await openHud(page);
    const demo = section.getByTestId('kit-bell-ring');
    const bell = demo.getByRole('button', { name: 'Notifications' });
    const icon = demo.getByTestId('bell-ring');
    await expect(icon).toHaveAttribute('aria-hidden', 'true');
    await expect(icon, 'no shake at mount').not.toHaveClass(/\bfx-shake\b/);
    await expect(demo.getByTestId('bell-badge')).toHaveCount(0);
    // In view first: the click must not scroll, since the boxes are measured in the viewport.
    await demo.scrollIntoViewIfNeeded();
    const box = await bell.boundingBox();

    await demo.getByRole('button', { name: 'Ring', exact: true }).click();
    await expect(icon).toHaveClass(/\bfx-shake\b/);
    await expect(demo.getByTestId('bell-badge')).toHaveText('1');
    expect(await bell.boundingBox(), 'the bell does not move').toEqual(box);

    // Each ring is a new icon element, so the animation starts again.
    const first = await icon.elementHandle();
    await demo.getByRole('button', { name: 'Ring', exact: true }).click();
    await expect(demo.getByTestId('bell-badge')).toHaveText('2');
    expect(await first!.evaluate((el) => el.isConnected), 'the first ring\'s icon is replaced').toBe(false);
    await expect(icon).toHaveClass(/\bfx-shake\b/);
});

test('the notification list shows the empty text, and read and unread entries newest first with their times', async ({ page }) => {
    const section = await openHud(page);
    await expect(section.getByTestId('kit-notifications-empty')).toContainText('No notifications yet.');
    await expect(section.getByTestId('kit-notifications-empty').getByTestId('notification')).toHaveCount(0);

    const rows = section.getByTestId('kit-notifications-list').getByTestId('notification');
    await expect(rows).toHaveCount(3);
    await expect(rows.nth(0)).toHaveAttribute('data-unread', 'true');
    await expect(rows.nth(1)).toHaveAttribute('data-unread', 'false');
    await expect(rows.nth(2)).toHaveAttribute('data-unread', 'false');
    await expect(rows.nth(0)).toContainText('Unread');
    await expect(rows.nth(1)).not.toContainText('Unread');
    const stamps = await rows.locator('time').evaluateAll((els) => els.map((el) => el.getAttribute('datetime')));
    expect(stamps, 'fixed times, newest first').toEqual(['2026-01-15T19:58:00+00:00', '2026-01-15T19:30:00+00:00', '2026-01-14T08:15:00+00:00']);
    for (const row of await rows.all()) await expect(row.locator('time')).not.toHaveText('');
});

test('a notification offers the actions it has a label for, an outcome or a gone row none, and one row is busy', async ({ page }) => {
    const section = await openHud(page);
    const demo = section.getByTestId('kit-notifications-actions');
    const rows = demo.getByTestId('notification');
    await expect(rows).toHaveCount(4);
    const button = (row: Locator, name: string) => row.getByRole('button', { name, exact: true });

    // An open friend request: Accept, Decline, delete, and its body is a link.
    const open = rows.nth(0);
    await expect(button(open, 'Accept')).toBeVisible();
    await expect(button(open, 'Decline')).toBeVisible();
    await expect(button(open, 'Delete notification')).toBeVisible();
    await expect(open.getByRole('button')).toHaveCount(3);
    await expect(open.getByTestId('notification-open')).toHaveAttribute('href', '/friends?tab=requests');

    // One with an outcome: the delete button alone.
    const answered = rows.nth(1);
    await expect(answered.locator('p')).toContainText('Declined.');
    await expect(answered.getByRole('button')).toHaveCount(1);
    await expect(button(answered, 'Delete notification')).toBeVisible();
    await expect(answered.getByTestId('notification-gone')).toHaveCount(0);

    // A gone one: the local note outside the text, no actions.
    const gone = rows.nth(2);
    await expect(gone.getByTestId('notification-gone')).toHaveText('No longer pending.');
    await expect(gone.locator('p')).toHaveCount(1);
    await expect(gone.locator('p')).not.toContainText('No longer pending.');
    await expect(gone.getByRole('button')).toHaveCount(1);
    await expect(button(gone, 'Delete notification')).toBeVisible();

    // An invite whose Accept is in flight.
    const busy = rows.nth(3);
    await expect(button(busy, 'Accept')).toHaveAttribute('aria-busy', 'true');
    await expect(button(busy, 'Decline')).toBeDisabled();
    await expect(busy.getByTestId('notification-open')).toHaveAttribute('href', '/versus');

    // "Delete all" is on every list with rows, not on the empty one.
    await expect(button(demo, 'Delete all')).toBeVisible();
    await expect(section.getByTestId('kit-notifications-list').getByRole('button', { name: 'Delete all', exact: true })).toBeVisible();
    await expect(section.getByTestId('kit-notifications-empty').getByRole('button')).toHaveCount(0);

    for (const target of await demo.locator('a, button').all()) {
        const box = (await target.boundingBox())!;
        expect(box.height, await target.innerText()).toBeGreaterThanOrEqual(48);
        expect(box.width, await target.innerText()).toBeGreaterThanOrEqual(48);
    }
});

test('the score bug shows the name and the total out of the maximum, and rolls to a new total', async ({ page }) => {
    const section = await openHud(page);
    const bug = section.getByTestId('kit-scorebug-default');
    await expect(bug.getByTestId('player-name')).toHaveText('Floodlight Fan');
    await expect(scoreOf(page)).toHaveText(outOf(START_TOTAL, MAX));
    await expect(bug.getByTestId('scorebug-label')).toHaveText('Quickfire: 35 of 100');
    await expect(bug.getByTestId('scorebug-label')).toHaveCSS('color', await tokenColour(page, '--kit-quickfire'));
    await expect(section.getByTestId('kit-scorebug-plain').getByTestId('score')).toHaveText(outOf(0, MAX));
    await expect(section.getByTestId('kit-scorebug-plain').getByTestId('scorebug-label')).toHaveCount(0);

    await section.getByTestId('kit-scorebug-add').click();
    await expect(scoreOf(page)).toHaveText(outOf(START_TOTAL + 10, MAX));
    await section.getByTestId('kit-scorebug-subtract').click();
    await expect(scoreOf(page)).toHaveText(outOf(START_TOTAL + 5, MAX));
    // NumberRoll holds the plain value once it is not rolling.
    await expect(scoreOf(page).locator('.ui-roll')).toHaveText(String(START_TOTAL + 5), { useInnerText: false });
});

test('a name too long for the score bug ends in an ellipsis at 390 px', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const section = await openHud(page);
    const name = section.getByTestId('kit-scorebug-default').getByTestId('player-name');
    // A name as long as an account may have; the text node is changed in place, so the markup stays the component's.
    const holder = await name.evaluate((el) => {
        const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
        let text: Text | null = null;
        while (walker.nextNode()) if ((walker.currentNode as Text).data.trim()) text = walker.currentNode as Text;
        text!.data = 'Maximilian Featherstonehaugh';
        const box = text!.parentElement!;
        const css = getComputedStyle(box);
        return {
            display: css.display,
            overflowX: css.overflowX,
            textOverflow: css.textOverflow,
            whiteSpace: css.whiteSpace,
            overflows: box.scrollWidth > box.clientWidth,
        };
    });
    expect(holder.overflows, 'the long name is wider than its box').toBe(true);
    // text-overflow works on a block container only; in a flex or grid container the text sits in an anonymous item
    // that is clipped without an ellipsis.
    expect(['block', 'inline-block', 'flow-root'], 'display of the element holding the name').toContain(holder.display);
    expect(['hidden', 'clip'], 'overflow-x').toContain(holder.overflowX);
    expect(holder.textOverflow).toBe('ellipsis');
    expect(holder.whiteSpace).toBe('nowrap');
    // The score keeps its full text next to it.
    await expect(section.getByTestId('kit-scorebug-default').getByTestId('score')).toHaveText(outOf(START_TOTAL, MAX));
    const plate = (await section.getByTestId('kit-scorebug-default').boundingBox())!;
    expect(plate.x + plate.width).toBeLessThanOrEqual(390);
});

test('each rail layout is one tablist named Rounds whose tabs are named exactly the six game titles', async ({ page }) => {
    const section = await openHud(page);
    for (const layout of ['kit-rail-rail', 'kit-rail-list']) {
        const rail = section.getByTestId(layout);
        await expect(rail.getByRole('tablist')).toHaveCount(1);
        await expect(rail.getByRole('tablist')).toHaveAccessibleName('Rounds');
        const tabs = rail.getByRole('tab');
        await expect(tabs).toHaveCount(ROUNDS.length);
        for (const [i, r] of ROUNDS.entries()) {
            const tab = tabs.nth(i);
            await expect(tab).toHaveAccessibleName(r.title);
            expect(await tab.evaluate((el) => el.tagName)).toBe('BUTTON');
            const controls = await tab.getAttribute('aria-controls');
            expect(controls, `${r.title} controls a panel`).toBeTruthy();
            await expect(page.locator(`[id="${controls}"]`)).toHaveCount(1);
            // The glyph is decorative.
            for (const svg of await tab.locator('svg').all()) await expect(svg).toHaveAttribute('aria-hidden', 'true');
        }
        await expect(rail.getByRole('tab', { selected: true })).toHaveAccessibleName('Quickfire');
        await expect(rail.getByRole('tab', { name: 'Quickfire', exact: true })).toHaveAttribute('data-current', 'true');
    }
});

test('a done round shows its score in its kit colour pip, linked as a description', async ({ page }) => {
    const section = await openHud(page);
    for (const layout of ['kit-rail-rail', 'kit-rail-list']) {
        const rail = section.getByTestId(layout);
        for (const r of ROUNDS) {
            const tab = rail.getByRole('tab', { name: r.title, exact: true });
            const colour = await tokenColour(page, r.token);
            expect(colour, `${r.token} is defined`).toMatch(/^rgb\(/);
            await expect(tab.getByTestId('pip'), `${layout} ${r.title} pip`).toHaveCSS('border-top-color', colour);
            if (r.score === null) {
                await expect(tab).toHaveAttribute('data-done', 'false');
                await expect(tab.getByTestId('pip-score')).toHaveCount(0);
                continue;
            }
            await expect(tab).toHaveAttribute('data-done', 'true');
            await expect(tab.getByTestId('pip')).toHaveCSS('background-color', colour);
            const pipScore = tab.getByTestId('pip-score');
            await expect(pipScore).toHaveText(String(r.score));
            await expect(pipScore).toHaveAttribute('aria-hidden', 'true');
            await expect(tab).toHaveAccessibleDescription(`${r.score} points`);
        }
    }
});

test('arrow keys move between the tabs (roving tabindex) and Enter selects one', async ({ page }) => {
    const section = await openHud(page);
    for (const layout of ['kit-rail-rail', 'kit-rail-list']) {
        const rail = section.getByTestId(layout);
        const tab = (name: string) => rail.getByRole('tab', { name, exact: true });
        const [next, prev] = layout === 'kit-rail-rail' ? ['ArrowRight', 'ArrowLeft'] : ['ArrowDown', 'ArrowUp'];

        // Only the selected tab is in the tab order.
        await expect(rail.locator('[role="tab"][tabindex="0"]')).toHaveCount(1);
        await expect(tab('Quickfire')).toHaveAttribute('tabindex', '0');

        await tab('Quickfire').focus();
        await page.keyboard.press(next);
        await expect(tab('Step by Step')).toBeFocused();
        await page.keyboard.press(next);
        await expect(tab('Associations')).toBeFocused();
        await page.keyboard.press(prev);
        await expect(tab('Step by Step')).toBeFocused();
        await page.keyboard.press('End');
        await expect(tab('Full Time')).toBeFocused();
        await page.keyboard.press(next);
        await expect(tab('Longest Word')).toBeFocused();
        await page.keyboard.press(prev);
        await expect(tab('Full Time')).toBeFocused();
        await page.keyboard.press('Home');
        await expect(tab('Longest Word')).toBeFocused();
        await page.keyboard.press(next);
        await expect(tab('Connections')).toBeFocused();
        // Moving focus does not select (opening a round, or Full Time's confirm, waits for Enter or a tap).
        await expect(tab('Quickfire')).toHaveAttribute('aria-selected', 'true');

        await page.keyboard.press('Enter');
        await expect(tab('Connections')).toHaveAttribute('aria-selected', 'true');
        await expect(tab('Connections')).toHaveAttribute('tabindex', '0');
        await expect(tab('Quickfire')).toHaveAttribute('aria-selected', 'false');
        await expect(tab('Quickfire')).toHaveAttribute('tabindex', '-1');
        await expect(rail.getByTestId('kit-rail-selected')).toHaveText('connections');

        await tab('Step by Step').click();
        await expect(tab('Step by Step')).toHaveAttribute('aria-selected', 'true');
        await expect(rail.getByTestId('kit-rail-selected')).toHaveText('steps');
    }
});

test('the status line and the result plate speak politely; right and wrong carry an icon and text', async ({ page }) => {
    const section = await openHud(page);
    for (const id of ['kit-status-neutral', 'kit-status-right', 'kit-status-wrong', 'kit-result-plate']) {
        const head = section.getByTestId(id).getByTestId('status-head');
        await expect(head, id).toHaveCount(1);
        await expect(head).not.toHaveText('');
        await expect(head.locator('xpath=ancestor-or-self::*[@aria-live="polite"]'), id).toHaveCount(1);
    }
    for (const [id, word] of [
        ['kit-status-right', 'Right'],
        ['kit-status-wrong', 'Wrong'],
    ] as const) {
        const line = section.getByTestId(id);
        await expect(line).toHaveAttribute('data-state', word.toLowerCase());
        await expect(line.getByTestId('status-state')).toHaveText(word);
        await expect(line.getByTestId('status-state').locator('svg')).toHaveCount(1);
    }
    await expect(section.getByTestId('kit-status-neutral').getByTestId('status-state')).toHaveCount(0);
    await expect(section.getByTestId('kit-status-neutral')).toHaveAttribute('data-state', 'neutral');

    const plate = section.getByTestId('kit-result-plate');
    await expect(plate.getByTestId('status-head')).toHaveText('Round over');
    await expect(plate.getByTestId('result-points')).toHaveText(/14\s*of\s*16/);
    await expect(plate.getByRole('button', { name: 'Next: Quickfire' })).toBeVisible();
});

test('under reduced motion the round intro never shows and reports done at once', async ({ page }) => {
    await watchFor(page, 'round-intro');
    const section = await openHud(page);
    await section.getByTestId('kit-intro-play').click();
    await expect(section.getByTestId('kit-intro-state')).toHaveText('done');
    await expect(section.getByTestId('kit-intro-reason')).toHaveText('reduced');
    expect(await seen(page, 'round-intro')).toBe(false);
});

test('under reduced motion points fade in at the score bug instead of flying', async ({ page }) => {
    const section = await openHud(page);
    await section.getByTestId('kit-points-plus').click();
    const fly = page.getByTestId('points-fly');
    await expect(fly).toHaveText('+10');
    // Measured after the click, which may have scrolled the page. The chip shows right under the score, centred on
    // it, and never over it: the total stays readable while the chip is there.
    const target = (await scoreOf(page).boundingBox())!;
    const chip = (await fly.locator('[data-sign]').boundingBox())!;
    const overlapX = Math.min(chip.x + chip.width, target.x + target.width) - Math.max(chip.x, target.x);
    const overlapY = Math.min(chip.y + chip.height, target.y + target.height) - Math.max(chip.y, target.y);
    expect(overlapX <= 0 || overlapY <= 0, `the chip ${JSON.stringify(chip)} stays off the score ${JSON.stringify(target)}`).toBe(true);
    expect(Math.abs(chip.x + chip.width / 2 - (target.x + target.width / 2)), 'centred under the score').toBeLessThan(2);
    expect(chip.y - (target.y + target.height), 'gap under the score').toBeGreaterThanOrEqual(0);
    expect(chip.y - (target.y + target.height), 'gap under the score').toBeLessThanOrEqual(12);
    const keys = await fly.evaluate((el) =>
        el.getAnimations({ subtree: true }).flatMap((a) => (a.effect as KeyframeEffect).getKeyframes().flatMap(Object.keys)),
    );
    expect(keys).toContain('opacity');
    expect(keys).not.toContain('transform');
    await expect(fly).toHaveCount(0);
    await expect(scoreOf(page)).toHaveText(outOf(START_TOTAL + 10, MAX));
});

test.describe('motion on', () => {
    test.use({ reducedMotion: 'no-preference' });

    test('the round intro shows its kit, name, rule and maximum and ends by itself after about 900 ms', async ({
        page,
    }) => {
        const section = await openHud(page);
        await section.getByTestId('kit-intro-play').click();
        const intro = page.getByTestId('round-intro');
        await expect(intro).toBeVisible();
        await expect(intro).toContainText('Quickfire');
        await expect(intro).toContainText('Ten questions. Right is +10, wrong is −5, skipping is 0.');
        await expect(intro).toContainText('100');
        await expect(page.getByRole('dialog')).toHaveCount(0);

        await expect(section.getByTestId('kit-intro-state')).toHaveText('done', { timeout: 3_000 });
        await expect(section.getByTestId('kit-intro-reason')).toHaveText('timeout');
        const ms = Number(await section.getByTestId('kit-intro-ms').textContent());
        expect(ms).toBeGreaterThanOrEqual(880);
        expect(ms).toBeLessThan(1_400);
        await expect(intro).toHaveCount(0);
    });

    test('a tap skips the round intro at once and still reaches the board under it', async ({ page }) => {
        const section = await openHud(page);
        await section.getByTestId('kit-intro-play').click();
        const intro = page.getByTestId('round-intro');
        await expect(intro).toBeVisible();

        await section.getByTestId('kit-intro-board').click();
        await expect(intro).toHaveCount(0, { timeout: 200 });
        await expect(section.getByTestId('kit-intro-reason')).toHaveText('skip');
        await expect(section.getByTestId('kit-intro-taps')).toHaveText('1');

        // A key skips it too.
        await section.getByTestId('kit-intro-play').click();
        await expect(intro).toBeVisible();
        await page.keyboard.press('Shift');
        await expect(intro).toHaveCount(0, { timeout: 200 });
        await expect(section.getByTestId('kit-intro-reason')).toHaveText('skip');
    });

    test('points fly into the score bug: +10 in Turf, then -5 in Red card, hidden from assistive tech', async ({
        page,
    }) => {
        const section = await openHud(page);
        const fly = page.getByTestId('points-fly');

        await section.getByTestId('kit-points-plus').click();
        await expect(fly).toHaveText('+10');
        await expect(fly).toHaveAttribute('aria-hidden', 'true');
        expect(await fly.evaluate((el) => el.parentElement === document.body)).toBe(true);
        await expect(fly.locator('[data-sign="plus"]')).toHaveCSS('background-color', await tokenColour(page, '--c-turf'));
        const keys = await fly.evaluate((el) =>
            el.getAnimations({ subtree: true }).flatMap((a) => (a.effect as KeyframeEffect).getKeyframes().flatMap(Object.keys)),
        );
        expect(keys).toContain('transform');
        await expect(fly).toHaveCount(0);
        await expect(scoreOf(page)).toHaveText(outOf(START_TOTAL + 10, MAX));

        await section.getByTestId('kit-points-minus').click();
        await expect(fly).toHaveText('-5');
        await expect(fly.locator('[data-sign="minus"]')).toHaveCSS('background-color', await tokenColour(page, '--c-red'));
        await expect(fly).toHaveCount(0);
        await expect(scoreOf(page)).toHaveText(outOf(START_TOTAL + 5, MAX));
    });

    test('flights overlap and the score rolls down for minus points', async ({ page }) => {
        const section = await openHud(page);
        // The second click one frame after the first, so its flight starts while the first is in the air.
        const direction = await page.evaluate(async () => {
            (document.querySelector('[data-testid="kit-points-plus"]') as HTMLElement).click();
            await new Promise((r) => requestAnimationFrame(() => r(null)));
            (document.querySelector('[data-testid="kit-points-minus"]') as HTMLElement).click();
            await new Promise((r) => requestAnimationFrame(() => r(null)));
            return {
                chips: document.querySelectorAll('[data-testid="points-fly"] [data-sign]').length,
                roll: (document.querySelector('[data-testid="kit-scorebug-default"] .ui-roll') as HTMLElement).dataset.roll,
            };
        });
        expect(direction.chips).toBe(2);
        expect(direction.roll).toBe('down');
        await expect(page.getByTestId('points-fly')).toHaveCount(0);
        await expect(scoreOf(page)).toHaveText(outOf(START_TOTAL + 5, MAX));
    });

    test('the HUD animations move transform and opacity only', async ({ page }) => {
        // Samples document.getAnimations() every frame from the first paint on, so short animations are seen too.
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
        const section = await openHud(page);

        await section.getByTestId('kit-intro-play').click();
        await expect(section.getByTestId('kit-intro-state')).toHaveText('done', { timeout: 3_000 });
        await section.getByTestId('kit-points-plus').click();
        await section.getByTestId('kit-points-minus').click();
        await expect(page.getByTestId('points-fly')).toHaveCount(0);
        await section.getByTestId('kit-scorebug-add').click();
        await section.getByTestId('kit-scorebug-subtract').click();
        await section.getByTestId('kit-rail-rail').getByRole('tab', { name: 'Associations', exact: true }).click();
        await section.getByTestId('kit-bell-ring').getByRole('button', { name: 'Ring', exact: true }).click();
        await page.waitForTimeout(600);

        const seenKeys = await page.evaluate(
            () => (window as unknown as { __animKeys: Record<string, string[]> }).__animKeys,
        );
        const names = Object.keys(seenKeys).join('\n');
        expect(names, 'the intro animated').toContain('kit-intro');
        expect(names, 'a flight animated').toContain('script on span.kit-fly');
        expect(names, 'the bell shook').toMatch(/fx-shake on span\.kit-bell-icon/);
        const offending = Object.entries(seenKeys)
            .filter(([, keys]) => keys.some((k) => !ALLOWED_KEYS.includes(k)))
            .map(([what, keys]) => `${what}: ${keys.join(', ')}`);
        expect(offending).toEqual([]);
    });
});
