import type { Locator, Page } from '@playwright/test';
import { expect, test } from './support';

// The versus parts of kit/ on /dev/kit (issue #39): OpponentBug, InviteBanner, VersusIntro and VersusNotice from
// pages/devkit/KitVersusDemos.vue. The chromium and mobile projects run with reduced motion; the "motion on" block
// switches it off for its tests. /dev/kit is open without a login on a local stack.

/** Every state element of pages/devkit/KitVersusDemos.vue. */
const STATES = [
    'kit-opponent-bug-none',
    'kit-opponent-bug-three',
    'kit-opponent-bug-finished',
    'kit-opponent-bug-compact',
    'kit-invite-banner-incoming',
    'kit-invite-banner-outgoing',
    'kit-invite-banner-expiring',
    'kit-versus-intro',
    'kit-versus-notice-away',
    'kit-versus-notice-deadline-waiting',
    'kit-versus-notice-deadline-playing',
];

/** The rounds in play order: API key and title. */
const ROUNDS: { key: string; title: string }[] = [
    { key: 'longest_word', title: 'Longest Word' },
    { key: 'connections', title: 'Connections' },
    { key: 'quickfire', title: 'Quickfire' },
    { key: 'steps', title: 'Step by Step' },
    { key: 'associations', title: 'Associations' },
];

/** Keyframe keys an animation may carry: the bookkeeping ones plus transform and opacity. */
const ALLOWED_KEYS = ['offset', 'computedOffset', 'easing', 'composite', 'transform', 'opacity'];

async function openVersus(page: Page): Promise<Locator> {
    await page.goto('/dev/kit');
    const section = page.getByTestId('devkit-kit-versus');
    await expect(section).toBeVisible();
    return section;
}

/** Samples document.getAnimations() every frame from the first paint on, so short animations are seen too. */
async function sampleAnimations(page: Page): Promise<void> {
    await page.addInitScript(() => {
        const seen: Record<string, string[]> = {};
        (window as unknown as { __animKeys: Record<string, string[]> }).__animKeys = seen;
        const sample = () => {
            for (const a of document.getAnimations()) {
                const effect = a.effect as KeyframeEffect | null;
                if (!effect) continue;
                const target = effect.target as Element | null;
                const name = (a as CSSAnimation).animationName ?? (a as CSSTransition).transitionProperty ?? 'script';
                const where = target ? `${target.tagName.toLowerCase()}.${target.getAttribute('class') ?? ''}` : '?';
                const keys = new Set<string>();
                for (const frame of effect.getKeyframes()) for (const k of Object.keys(frame)) keys.add(k);
                seen[`${name} on ${where}`] = [...keys];
            }
            requestAnimationFrame(sample);
        };
        requestAnimationFrame(sample);
    });
}

function animationKeys(page: Page): Promise<Record<string, string[]>> {
    return page.evaluate(() => (window as unknown as { __animKeys: Record<string, string[]> }).__animKeys);
}

function offending(seen: Record<string, string[]>): string[] {
    return Object.entries(seen)
        .filter(([, keys]) => keys.some((k) => !ALLOWED_KEYS.includes(k)))
        .map(([what, keys]) => `${what}: ${keys.join(', ')}`);
}

test('the versus section shows every part in every state', async ({ page }) => {
    const section = await openVersus(page);
    await expect(section.getByRole('heading', { level: 2 })).toBeVisible();
    for (const id of STATES) await expect(section.getByTestId(id), id).toBeVisible();
});

test('the opponent bug shows the name, the total and one pip per round with its done state', async ({ page }) => {
    const section = await openVersus(page);
    for (const [id, name, score, done] of [
        ['kit-opponent-bug-none', 'Rival Rob', '0', 0],
        ['kit-opponent-bug-three', 'Rival Rob', '67', 3],
        ['kit-opponent-bug-finished', 'Rival Rob', '131', 5],
        ['kit-opponent-bug-compact', 'Rival Rob', '67', 3],
    ] as const) {
        const demo = section.getByTestId(id);
        const bug = demo.getByTestId('opponent-bug');
        await expect(bug, id).toBeVisible();
        await expect(bug.getByTestId('opponent-name'), id).toHaveText(name);
        await expect(bug.getByTestId('opponent-score'), id).toHaveText(score);
        for (const [i, r] of ROUNDS.entries()) {
            const pip = bug.getByTestId(`opponent-round-${r.key}`);
            const isDone = i < done;
            await expect(pip, `${id} ${r.key}`).toHaveAttribute('data-done', String(isDone));
            await expect(pip, `${id} ${r.key}`).toHaveAccessibleName(`${r.title}: ${isDone ? 'finished' : 'not finished'}`);
        }
    }
    await expect(section.getByTestId('kit-opponent-bug-compact').getByTestId('opponent-bug')).toHaveAttribute('data-compact', 'true');
    await expect(section.getByTestId('kit-opponent-bug-three').getByTestId('opponent-bug')).toHaveAttribute('data-compact', 'false');
});

test('the opponent bug is visibly the opponent: not the player-name and score test ids of the own bug', async ({ page }) => {
    const section = await openVersus(page);
    const bug = section.getByTestId('kit-opponent-bug-three');
    await expect(bug.getByTestId('player-name')).toHaveCount(0);
    await expect(bug.getByTestId('score')).toHaveCount(0);
});

test('the away flag marks the opponent bug as disconnected', async ({ page }) => {
    const section = await openVersus(page);
    await expect(section.getByTestId('kit-opponent-bug-away').getByTestId('opponent-bug')).toHaveAttribute('data-away', 'true');
    await expect(section.getByTestId('kit-opponent-bug-none').getByTestId('opponent-bug')).toHaveAttribute('data-away', 'false');
});

test('a name too long for the opponent bug ends in an ellipsis at 390 px', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const section = await openVersus(page);
    const name = section.getByTestId('kit-opponent-bug-long').getByTestId('opponent-name');
    const css = await name.evaluate((el) => {
        const s = getComputedStyle(el);
        return { overflowX: s.overflowX, textOverflow: s.textOverflow, whiteSpace: s.whiteSpace, overflows: el.scrollWidth > el.clientWidth };
    });
    expect(css.overflows, 'the long name is wider than its box').toBe(true);
    expect(['hidden', 'clip']).toContain(css.overflowX);
    expect(css.textOverflow).toBe('ellipsis');
    expect(css.whiteSpace).toBe('nowrap');
    const box = (await section.getByTestId('kit-opponent-bug-long').getByTestId('opponent-bug').boundingBox())!;
    expect(box.x + box.width).toBeLessThanOrEqual(390);
    await expect(section.getByTestId('kit-opponent-bug-long').getByTestId('opponent-score')).toHaveText('67');
});

test('the incoming banner shows the challenger, the countdown, Accept and Decline', async ({ page }) => {
    const section = await openVersus(page);
    const demo = section.getByTestId('kit-invite-banner-incoming');
    const banner = demo.getByTestId('invite-banner');
    await expect(banner).toHaveAttribute('data-variant', 'incoming');
    await expect(demo.getByRole('region', { name: 'Challenge' })).toBeVisible();
    await expect(banner).toContainText('Floodlight Fan challenged you.');
    await expect(banner.getByTestId('invite-countdown')).toHaveText('15');
    await expect(banner.getByTestId('invite-accept')).toHaveText('Accept');
    await expect(banner.getByTestId('invite-decline')).toHaveText('Decline');
    await expect(banner.getByTestId('invite-cancel')).toHaveCount(0);
    // A frozen demo clock does not tick.
    await page.waitForTimeout(1_500);
    await expect(banner.getByTestId('invite-countdown')).toHaveText('15');
});

test('the outgoing banner shows the waiting text, the countdown and Cancel', async ({ page }) => {
    const section = await openVersus(page);
    const banner = section.getByTestId('kit-invite-banner-outgoing').getByTestId('invite-banner');
    await expect(banner).toHaveAttribute('data-variant', 'outgoing');
    await expect(banner).toContainText('Waiting for Rival Rob…');
    await expect(banner.getByTestId('invite-countdown')).toHaveText('15');
    await expect(banner.getByTestId('invite-cancel')).toHaveText('Cancel');
    await expect(banner.getByTestId('invite-accept')).toHaveCount(0);
    await expect(banner.getByTestId('invite-decline')).toHaveCount(0);
});

test('Accept, Decline and Cancel emit their event, and a busy banner disables its buttons', async ({ page }) => {
    const section = await openVersus(page);
    const event = section.getByTestId('kit-invite-event');
    await expect(event).toHaveText('none');
    await section.getByTestId('kit-invite-banner-incoming').getByTestId('invite-accept').click();
    await expect(event).toHaveText('accept');
    await section.getByTestId('kit-invite-banner-incoming').getByTestId('invite-decline').click();
    await expect(event).toHaveText('decline');
    await section.getByTestId('kit-invite-banner-outgoing').getByTestId('invite-cancel').click();
    await expect(event).toHaveText('cancel');

    const busy = section.getByTestId('kit-invite-banner-busy');
    await expect(busy.getByTestId('invite-accept')).toBeDisabled();
    await expect(busy.getByTestId('invite-decline')).toBeDisabled();
});

test('the countdown counts down in whole seconds, honours the server offset and stops at 0', async ({ page }) => {
    const section = await openVersus(page);
    const time = section.getByTestId('kit-invite-banner-expiring').getByTestId('invite-countdown');
    // About 3 s left; the demo's offset is 5 s, so a countdown that ignored it would start at 8.
    await expect(time).toHaveText(/^[23]$/);
    await expect(time).toHaveText('1', { timeout: 4_000 });
    await expect(time).toHaveText('0', { timeout: 4_000 });
    await page.waitForTimeout(1_500);
    await expect(time).toHaveText('0');
    // The restart button starts it again.
    await section.getByTestId('kit-invite-expiring-restart').click();
    await expect(time).toHaveText(/^[23]$/);
});

test('every button of the versus section is at least 48 px', async ({ page }) => {
    const section = await openVersus(page);
    await section.getByTestId('kit-invite-fixed-toggle').click();
    await expect(page.getByTestId('kit-invite-banner-fixed').getByTestId('invite-banner')).toBeVisible();
    const buttons = await page.locator('[data-testid="devkit-kit-versus"] button, [data-testid="kit-invite-banner-fixed"] button').all();
    expect(buttons.length).toBeGreaterThanOrEqual(8);
    for (const button of buttons) {
        const box = (await button.boundingBox())!;
        const label = (await button.textContent())?.trim();
        expect(box.width, `${label} width`).toBeGreaterThanOrEqual(48);
        expect(box.height, `${label} height`).toBeGreaterThanOrEqual(48);
    }
});

test('the static banner stays in the flow; the fixed banner sits top left of the bell, above sheets and below toasts', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const section = await openVersus(page);
    const staticBanner = section.getByTestId('kit-invite-banner-incoming').getByTestId('invite-banner');
    await expect(staticBanner).toHaveCSS('position', 'static');

    await section.getByTestId('kit-invite-fixed-toggle').click();
    const fixed = page.getByTestId('kit-invite-banner-fixed').getByTestId('invite-banner');
    await expect(fixed).toBeVisible();
    await expect(fixed).toHaveCSS('position', 'fixed');
    await expect(fixed).toHaveCSS('z-index', '55');
    const small = (await fixed.boundingBox())!;
    expect(small.y).toBeGreaterThanOrEqual(8);
    expect(small.y).toBeLessThan(16);
    expect(small.x).toBeGreaterThanOrEqual(12);
    expect(small.x).toBeLessThan(16);
    // The right edge leaves 12 px and the 56 px for the bell.
    expect(Math.round(small.x + small.width)).toBe(390 - 12 - 56);

    await page.setViewportSize({ width: 1280, height: 800 });
    const wide = (await fixed.boundingBox())!;
    expect(Math.round(wide.x), 'left of the 112 px rail plus 24 px').toBe(136);
    expect(Math.round(wide.x + wide.width), 'right edge within 24 px plus the 56 px for the bell').toBeLessThanOrEqual(1280 - 24 - 56);
});

test('the notices show the exact texts with an m:ss time', async ({ page }) => {
    const section = await openVersus(page);

    const waiting = section.getByTestId('kit-versus-notice-deadline-waiting').getByTestId('versus-notice');
    await expect(waiting).toHaveAttribute('data-kind', 'deadline');
    await expect(waiting).toHaveAttribute('role', 'status');
    await expect(waiting).toHaveText('Waiting for Rival Rob: 1:58');
    await expect(waiting.getByTestId('versus-notice-time')).toHaveText('1:58');

    const playing = section.getByTestId('kit-versus-notice-deadline-playing').getByTestId('versus-notice');
    await expect(playing).toHaveAttribute('data-kind', 'deadline');
    await expect(playing).toHaveAttribute('role', 'status');
    await expect(playing).toHaveText('Rival Rob reached Full Time. 1:58 to finish.');
    await expect(playing.getByTestId('versus-notice-time')).toHaveText('1:58');

    const away = section.getByTestId('kit-versus-notice-away').getByTestId('versus-notice');
    await expect(away).toHaveAttribute('data-kind', 'away');
    await expect(away).toHaveAttribute('role', 'status');
    await expect(away).toHaveText('Rival Rob disconnected 0:27');
    await expect(away.getByTestId('versus-notice-time')).toHaveText('0:27');
});

test('a notice counts down by the second from the server offset and clamps at 0:00', async ({ page }) => {
    const section = await openVersus(page);
    const ticking = section.getByTestId('kit-versus-notice-deadline-ticking').getByTestId('versus-notice-time');
    // About 2:05 left, with the demo's 5 s offset: a notice that ignored the offset would start at 2:10.
    await expect(ticking).toHaveText(/^2:0[45]$/);
    await expect(ticking).toHaveText(/^2:0[23]$/, { timeout: 4_000 });
    await expect(section.getByTestId('kit-versus-notice-expired').getByTestId('versus-notice-time')).toHaveText('0:00');
});

test('under reduced motion the versus intro is one short fade and reports done', async ({ page }) => {
    const section = await openVersus(page);
    await section.getByTestId('kit-versus-intro-play').click();
    await expect(section.getByTestId('kit-versus-intro-state')).toHaveText('done', { timeout: 1_000 });
    const ms = Number(await section.getByTestId('kit-versus-intro-ms').textContent());
    expect(ms).toBeLessThan(600);
    await expect(page.getByTestId('versus-intro')).toHaveCount(0);
});

test('under reduced motion the banner entrance is a fade without a slide', async ({ page }) => {
    await sampleAnimations(page);
    const section = await openVersus(page);
    await section.getByTestId('kit-invite-fixed-toggle').click();
    await expect(page.getByTestId('kit-invite-banner-fixed').getByTestId('invite-banner')).toBeVisible();
    await page.waitForTimeout(400);
    const seen = await animationKeys(page);
    const entries = Object.entries(seen).filter(([name]) => name.includes('kit-invite'));
    expect(entries.length, 'the banner animated').toBeGreaterThan(0);
    for (const [name, keys] of entries) expect(keys, name).not.toContain('transform');
    expect(entries.some(([, keys]) => keys.includes('opacity'))).toBe(true);
});

test.describe('motion on', () => {
    test.use({ reducedMotion: 'no-preference' });

    test('the versus intro shows both names and VS, then reports done after about 1.8 s', async ({ page }) => {
        const section = await openVersus(page);
        await section.getByTestId('kit-versus-intro-play').click();
        const intro = page.getByTestId('versus-intro');
        await expect(intro).toBeVisible();
        await expect(intro).toContainText('Floodlight Fan');
        await expect(intro).toContainText('Rival Rob');
        await expect(intro).toContainText('VS');
        await expect(page.getByRole('dialog')).toHaveCount(0);

        await expect(section.getByTestId('kit-versus-intro-state')).toHaveText('done', { timeout: 4_000 });
        const ms = Number(await section.getByTestId('kit-versus-intro-ms').textContent());
        expect(ms).toBeGreaterThanOrEqual(1_700);
        expect(ms).toBeLessThan(2_500);
        await expect(intro).toHaveCount(0);
    });

    test('a tap skips the versus intro at once, and so does a key', async ({ page }) => {
        const section = await openVersus(page);
        await section.getByTestId('kit-versus-intro-play').click();
        const intro = page.getByTestId('versus-intro');
        await expect(intro).toBeVisible();
        await page.mouse.click(20, 20);
        await expect(intro).toHaveCount(0, { timeout: 300 });
        await expect(section.getByTestId('kit-versus-intro-state')).toHaveText('done');
        expect(Number(await section.getByTestId('kit-versus-intro-ms').textContent())).toBeLessThan(1_200);
        await expect(section.getByTestId('kit-versus-intro-done-count')).toHaveText('1');

        await section.getByTestId('kit-versus-intro-play').click();
        await expect(intro).toBeVisible();
        await page.keyboard.press('Shift');
        await expect(intro).toHaveCount(0, { timeout: 300 });
        // One done per play: a skip followed by the timer never emits twice.
        await page.waitForTimeout(2_200);
        await expect(section.getByTestId('kit-versus-intro-done-count')).toHaveText('2');
    });

    test('the banner slides in by transform and opacity', async ({ page }) => {
        await sampleAnimations(page);
        const section = await openVersus(page);
        await section.getByTestId('kit-invite-fixed-toggle').click();
        await expect(page.getByTestId('kit-invite-banner-fixed').getByTestId('invite-banner')).toBeVisible();
        await page.waitForTimeout(600);
        const entries = Object.entries(await animationKeys(page)).filter(([name]) => name.includes('kit-invite'));
        expect(entries.length, 'the banner animated').toBeGreaterThan(0);
        expect(entries.some(([, keys]) => keys.includes('transform'))).toBe(true);
        expect(entries.some(([, keys]) => keys.includes('opacity'))).toBe(true);
    });

    test('the versus animations move transform and opacity only', async ({ page }) => {
        await sampleAnimations(page);
        const section = await openVersus(page);
        await section.getByTestId('kit-versus-intro-play').click();
        await expect(section.getByTestId('kit-versus-intro-state')).toHaveText('done', { timeout: 4_000 });
        await section.getByTestId('kit-invite-fixed-toggle').click();
        await page.waitForTimeout(600);
        // Take the fixed banner away again and put it back, the other way a banner enters.
        await section.getByTestId('kit-invite-fixed-toggle').click();
        await section.getByTestId('kit-invite-fixed-toggle').click();
        await page.waitForTimeout(600);

        const seen = await animationKeys(page);
        const names = Object.keys(seen).join('\n');
        expect(names, 'the intro animated').toContain('kit-vs');
        expect(names, 'the banner animated').toContain('kit-invite');
        expect(offending(seen)).toEqual([]);
    });
});
