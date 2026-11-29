// The Full Time burst. canvas-confetti loads only here, on the first call (its own chunk).

/** canvas-confetti's default export; reset() is left out of the declaration in env.d.ts. */
type Confetti = typeof import('canvas-confetti').default & { reset(): void };

/** Floodlight, Turf, You, pink and violet: the tokens.css colours. */
const COLORS = ['#ffd21f', '#19d97b', '#4d94ff', '#ff5ca8', '#a78bff'];

let loaded: Confetti | null = null;
/** Counts bursts and stops, so a burst whose chunk is still loading when stop() runs never starts. */
let run = 0;

/** Two bursts from the lower corners. Resolves when the confetti has settled or was stopped; never throws. */
export async function burst(): Promise<void> {
    const mine = ++run;
    try {
        const { default: confetti } = await import('canvas-confetti');
        loaded = confetti as Confetti;
        if (mine !== run) return;
        const shot = { particleCount: 70, spread: 70, colors: COLORS, disableForReducedMotion: true };
        await Promise.all([confetti({ ...shot, origin: { x: 0.2, y: 0.75 } }), confetti({ ...shot, origin: { x: 0.8, y: 0.75 } })]);
    } catch {
        // No canvas, or the chunk did not load: the score screen works without it.
    }
}

/** Ends a running burst at once and removes its canvas (canvas-confetti's reset); a burst still loading never starts. */
export function stop(): void {
    run++;
    try {
        loaded?.reset();
    } catch {
        // Nothing to stop.
    }
}
