import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import type { Locator, Page } from '@playwright/test';
import { expect, test } from './support';

// The fx section of /dev/kit (pages/devkit/GlyphDemos.vue): the game glyphs in their kit colours, the view
// transition wrapper (fx/viewTransition.ts) and the reduced-motion readout (fx/motion.ts). The chromium and mobile
// projects run with reduced motion; the "motion on" block switches it off for its tests.

/** Folder of each game under components/games and its kit colour token. */
const GLYPHS: [folder: string, token: string][] = [
    ['longest-word', '--kit-longest-word'],
    ['connections', '--kit-connections'],
    ['quickfire', '--kit-quickfire'],
    ['step-by-step', '--kit-steps'],
    ['associations', '--kit-associations'],
];

interface VtLog {
    calls: number;
    finished: number;
}

/** Wraps document.startViewTransition before the app loads, counting calls and finished transitions. */
async function countViewTransitions(page: Page): Promise<void> {
    await page.addInitScript(() => {
        const log: VtLog = { calls: 0, finished: 0 };
        (window as unknown as { __vt: VtLog }).__vt = log;
        const original = document.startViewTransition?.bind(document);
        if (original === undefined) return;
        document.startViewTransition = ((arg?: ViewTransitionUpdateCallback | StartViewTransitionOptions) => {
            log.calls++;
            const transition = original(arg);
            transition.finished.then(
                () => log.finished++,
                () => log.finished++,
            );
            return transition;
        }) as typeof document.startViewTransition;
    });
}

function vtLog(page: Page): Promise<VtLog> {
    return page.evaluate(() => (window as unknown as { __vt: VtLog }).__vt);
}

async function openFx(page: Page): Promise<Locator> {
    await page.goto('/dev/kit');
    const section = page.getByTestId('devkit-fx');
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

test('every game glyph is an own, hidden SVG in its kit colour at 20 and 48 px', async ({ page }) => {
    const section = await openFx(page);
    await expect(section.getByRole('heading', { level: 2 })).toBeVisible();

    for (const [folder, token] of GLYPHS) {
        const glyph = section.getByTestId(`glyph-${folder}`);
        await expect(glyph).toBeVisible();
        const svgs = glyph.locator('svg');
        await expect(svgs).toHaveCount(2);

        const expected = await tokenColour(page, token);
        expect(expected, `${token} is defined`).toMatch(/^rgb\(/);

        const sizes: number[] = [];
        for (const svg of await svgs.all()) {
            await expect(svg).toBeVisible();
            await expect(svg).toHaveAttribute('aria-hidden', 'true');
            const shape = await svg.evaluate((el) => {
                const shapes = [...el.querySelectorAll('path, rect, circle, line, polygon, polyline')];
                const drawn = shapes.filter((s) => {
                    const box = (s as SVGGraphicsElement).getBBox();
                    return box.width > 0 || box.height > 0;
                });
                const paints = drawn.map((s) => {
                    const style = getComputedStyle(s);
                    return style.fill !== 'none' ? style.fill : style.stroke;
                });
                return {
                    drawn: drawn.length,
                    paints,
                    colour: getComputedStyle(el).color,
                    width: el.getBoundingClientRect().width,
                    lucide: el.classList.contains('lucide'),
                };
            });
            expect(shape.drawn, `${folder} draws shapes`).toBeGreaterThan(0);
            expect(shape.colour, `${folder} takes the colour of ${token}`).toBe(expected);
            expect(new Set(shape.paints), `${folder} paints with currentColor`).toEqual(new Set([expected]));
            expect(shape.lucide, `${folder} is not a lucide icon`).toBe(false);
            sizes.push(Math.round(shape.width));
        }
        expect(sizes.sort((a, b) => a - b)).toEqual([20, 48]);
    }
});

test('with reduced motion the panel swaps without a view transition', async ({ page }) => {
    await countViewTransitions(page);
    const section = await openFx(page);
    await expect(section.getByTestId('fx-reduced')).toHaveText('on');

    const panel = section.getByTestId('fx-panel');
    await expect(panel).toHaveText('Kick-off');
    await section.getByTestId('fx-view-transition').click();
    await expect(panel).toHaveText('Full time');
    await expect(section.getByTestId('fx-transition-state')).toHaveText('done');
    expect((await vtLog(page)).calls).toBe(0);
});

test('with reduced motion a route change through the router helper starts no view transition', async ({ page }) => {
    await countViewTransitions(page);
    const section = await openFx(page);

    await expect(section.getByTestId('fx-route')).toHaveText('/home');
    await section.getByTestId('fx-route-transition').click();
    await expect(section.getByTestId('fx-route')).toHaveText('/table');
    // The demo router's async beforeEach guard ran for the initial navigation and for this one.
    await expect(section.getByTestId('fx-route-guards')).toHaveText('2');
    expect((await vtLog(page)).calls).toBe(0);
});

test('the reduced-motion readout follows the media feature', async ({ page }) => {
    const section = await openFx(page);
    await expect(section.getByTestId('fx-reduced')).toHaveText('on');
    await page.emulateMedia({ reducedMotion: 'no-preference' });
    await expect(section.getByTestId('fx-reduced')).toHaveText('off');
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await expect(section.getByTestId('fx-reduced')).toHaveText('on');
});

test.describe('motion on', () => {
    test.use({ reducedMotion: 'no-preference' });

    test('the panel swaps through one view transition and the update does not wait for its animation', async ({
        page,
    }) => {
        await countViewTransitions(page);
        const section = await openFx(page);
        await expect(section.getByTestId('fx-reduced')).toHaveText('off');
        // A long transition: if the wrapper waited for the animation, "done" would take 5 s.
        await page.addStyleTag({
            content: '::view-transition-group(*), ::view-transition-old(*), ::view-transition-new(*) { animation-duration: 5s !important; }',
        });

        const panel = section.getByTestId('fx-panel');
        await expect(panel).toHaveText('Kick-off');
        await section.getByTestId('fx-view-transition').click();
        await expect(section.getByTestId('fx-transition-state')).toHaveText('done', { timeout: 2_000 });
        await expect(panel).toHaveText('Full time');
        const log = await vtLog(page);
        expect(log.calls).toBe(1);
        expect(log.finished, 'the animation is still running').toBe(0);
    });

    test('a route change through the router helper runs one view transition and keeps the guards', async ({
        page,
    }) => {
        await countViewTransitions(page);
        const section = await openFx(page);

        // The initial navigation of the demo router has no old view and starts no transition.
        await expect(section.getByTestId('fx-route')).toHaveText('/home');
        expect((await vtLog(page)).calls).toBe(0);

        await section.getByTestId('fx-route-transition').click();
        await expect(section.getByTestId('fx-route')).toHaveText('/table');
        await expect(section.getByTestId('fx-route-guards')).toHaveText('2');
        expect((await vtLog(page)).calls).toBe(1);

        await section.getByTestId('fx-route-transition').click();
        await expect(section.getByTestId('fx-route')).toHaveText('/home');
        await expect(section.getByTestId('fx-route-guards')).toHaveText('3');
        expect((await vtLog(page)).calls).toBe(2);
    });
});

/** One chunk in Vite's build manifest (public/build/manifest.json). */
interface Chunk {
    file: string;
    isEntry?: boolean;
    imports?: string[];
}

test('the entry closure still holds no motion chunk with the fx code in the build', async () => {
    const m: Record<string, Chunk> = JSON.parse(
        readFileSync(fileURLToPath(new URL('../public/build/manifest.json', import.meta.url)), 'utf8'),
    );
    /** The files the browser loads with a chunk: the chunk and every chunk it imports statically. */
    const closure = (start: string): string[] => {
        const seen = new Set<string>();
        const walk = (key: string): void => {
            if (seen.has(key)) return;
            const chunk = m[key];
            if (chunk === undefined) throw new Error(`manifest has no chunk ${key}`);
            seen.add(key);
            (chunk.imports ?? []).forEach(walk);
        };
        walk(start);
        return [...seen].map((key) => m[key].file);
    };
    const motion = (files: string[]): string[] => files.filter((file) => file.startsWith('assets/motion-'));

    const entry = 'resources/js/app.ts';
    const devKit = 'resources/js/pages/DevKit.vue';
    expect(m[entry]?.isEntry).toBe(true);
    // The /dev/kit page holds the fx section (GlyphDemos.vue imports fx/motion.ts and fx/viewTransition.ts) and
    // loads motion-v from its own chunk ...
    expect(m[devKit], `${devKit} is a lazy chunk`).toBeDefined();
    expect(motion(closure(devKit))).toHaveLength(1);
    // ... while the files the browser loads before the app runs carry neither that page nor the motion chunk.
    const entryFiles = closure(entry);
    expect(entryFiles).not.toContain(m[devKit].file);
    expect(motion(entryFiles)).toEqual([]);
});
