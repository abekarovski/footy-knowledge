// Vibration feedback through navigator.vibrate, where the browser has it. A no-op everywhere else; never throws.

export type HapticName = 'right' | 'wrong' | 'round' | 'final';

/** Vibrate/pause lengths in ms. */
const PATTERNS: Record<HapticName, number[]> = {
    right: [20],
    wrong: [40, 60, 40],
    round: [30, 50, 30, 50, 60],
    final: [60, 60, 60, 60, 60, 60, 200],
};

export function vibrate(pattern: HapticName | number | number[]): void {
    if (typeof navigator === 'undefined' || !('vibrate' in navigator)) return;
    try {
        navigator.vibrate(typeof pattern === 'string' ? PATTERNS[pattern] : pattern);
    } catch {
        // A browser can refuse (no user activation yet); a missed buzz is not an error.
    }
}
