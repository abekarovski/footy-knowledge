// The one place app code gets motion from: the reduced-motion preference, the motion presets and the motion-v
// pieces the kit uses. Import it only from kit/, the game folders and the lazy /dev/kit sections, never from the
// entry (app.ts, router.ts, App.vue, AppShell, ui/, auth pages): motion-v must stay in its own lazy chunk (CLAUDE.md,
// "Frontend spikes (#13)"). Code in the entry that needs the preference reads matchMedia itself, as
// fx/viewTransition.ts does.
import { usePreferredReducedMotion } from '@vueuse/core';
import type { Transition } from 'motion-v';
import { computed } from 'vue';

export { AnimatePresence, domAnimation, LazyMotion, m, MotionConfig } from 'motion-v';
export type { Transition } from 'motion-v';

/** 'reduce' or 'no-preference', following `(prefers-reduced-motion: reduce)` live. */
export const reduced = usePreferredReducedMotion();

/** True while the player prefers reduced motion: skip confetti, shake and the round intro. */
export const prefersReduced = computed(() => reduced.value === 'reduce');

/** The motion durations of tokens.css (--dur-*) in seconds, the unit motion-v takes. */
export const durations = {
    instant: 0.09, // press
    quick: 0.16, // selection
    move: 0.26, // letter to slot, sheets, route and round changes (spring)
    reveal: 0.42, // flips, right and wrong washes, line draws
    show: 0.9, // round intro, Full Time
    fade: 0.12, // what flips and flights become under reduced motion
} as const;

/** --ease-out of tokens.css as a cubic Bézier. */
export const easeOut: [number, number, number, number] = [0.2, 0.8, 0.2, 1];

/**
 * Transitions for motion-v (`:transition="presets.move"`), mirroring the tokens. `move` is the damped spring of
 * --ease-spring: a bounce of 0.3 is a damping ratio of 0.7 in motion-dom (`bounceToDampingRatio`), settled at the
 * end of the duration. Under reduced motion use `presets.fade` in place of a flip or a flight.
 */
export const presets = {
    instant: { duration: durations.instant, ease: easeOut },
    quick: { duration: durations.quick, ease: easeOut },
    move: { type: 'spring', duration: durations.move, bounce: 0.3 },
    reveal: { duration: durations.reveal, ease: easeOut },
    show: { duration: durations.show, ease: easeOut },
    fade: { duration: durations.fade, ease: 'linear' },
} satisfies Record<string, Transition>;

/** The transition to use for a flip or a flight: the given preset, or the 120 ms fade under reduced motion. */
export function flightOrFade(preset: Transition): Transition {
    return prefersReduced.value ? presets.fade : preset;
}
