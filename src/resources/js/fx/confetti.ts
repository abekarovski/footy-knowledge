// The Full Time burst. canvas-confetti loads only here, on the first call (its own chunk).

/** Floodlight, Turf, You, pink and violet: the tokens.css colours. */
const COLORS = ['#ffd21f', '#19d97b', '#4d94ff', '#ff5ca8', '#a78bff'];

/** Two bursts from the lower corners. Resolves when the confetti has settled; never throws. */
export async function burst(): Promise<void> {
    try {
        const { default: confetti } = await import('canvas-confetti');
        const shot = { particleCount: 70, spread: 70, colors: COLORS, disableForReducedMotion: true };
        await Promise.all([confetti({ ...shot, origin: { x: 0.2, y: 0.75 } }), confetti({ ...shot, origin: { x: 0.8, y: 0.75 } })]);
    } catch {
        // No canvas, or the chunk did not load: the score screen works without it.
    }
}
