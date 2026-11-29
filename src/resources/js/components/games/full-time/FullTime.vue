<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useAuth } from '../../../stores/auth';
import { useGame } from '../../../stores/game';
import type { Game, RoundKey } from '../../../types';
import BaseButton from '../../../ui/BaseButton.vue';
import NumberRoll from '../../../ui/NumberRoll.vue';
import { registry, roundOrder } from '../registry';

// Full Time: the player's name and final score, one bar per round in its kit colour and the Play again button. Right
// after a game finishes (`animate`) a short sequence plays: the total rolls up and the bars fill one after the other
// in play order. Any tap or key jumps to the end state, and the button is there and enabled from the first frame.
// A finished game that just loads, and reduced motion, show the end state at once. With a total above 0 that is
// equal to or above the player's previous best (or the first game, `previousBest` null) confetti plays; never when
// the previous best is 'unknown' (not read yet, or the read failed). It is loaded only then, as its own chunk, and
// never with a game that merely loads. It stops, canvas and all, when Play
// again is tapped or Full Time goes away, so it never falls over the next game.
// The same data stays in a hidden table for assistive tech.

const props = defineProps<{
    game: Game;
    /**
     * The best total of the player's finished plays of the same kind before this one (/api/me/stats for a match,
     * /api/single-games/{key} for a single play), null with none, 'unknown' when not read.
     */
    previousBest: number | null | 'unknown';
    /** True only right after the game finished: the sequence and the confetti run. False when a finished game loads. */
    animate: boolean;
}>();

const auth = useAuth();
const store = useGame();

const STAGGER_MS = 160; // between the start of one bar and the next
const BAR_MS = 420; // one bar (--dur-reveal)
const ROLL_MS = 900; // the total (--dur-show)

const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/** The sequence runs (true) until it ends or a tap skips it; then the end state shows. */
const running = ref(props.animate && !reduced);
/** Bars show their filled state: false at first while the sequence runs, so they transition to it. */
const filled = ref(!running.value);
/** The total the roll shows: 0 at first while the sequence runs. */
const shown = ref(running.value ? 0 : props.game.total);
/** Changes when a skip jumps the roll, so the number is put back as a fresh one at the final value (no roll). */
const jumped = ref(0);

const rows = computed(() =>
    // A match has five bars, a single play one: the rounds the play has.
    roundOrder(props.game)
        .filter((key): key is RoundKey => key !== 'end')
        .flatMap((key) => {
            const round = props.game.rounds[key];
            if (!round) return [];
            const meta = registry[key];
            return [
                {
                    key,
                    title: meta.title,
                    kit: meta.kit,
                    points: round.score,
                    max: round.max,
                    // A minus score or a game without a maximum fills nothing; never past full.
                    share: round.max > 0 ? Math.min(1, Math.max(0, round.score / round.max)) : 0,
                },
            ];
        }),
);

const heading = computed(() => (auth.user?.name ? `${auth.user.name}, your` : 'Your'));

let timers: number[] = [];

function later(fn: () => void, ms: number): void {
    timers.push(window.setTimeout(fn, ms));
}

function onTap(): void {
    end();
}

/** Jumps the sequence to its end state. Never stops the event: the button under the tap still gets it. */
function end(): void {
    if (!running.value) return;
    timers.forEach((t) => window.clearTimeout(t));
    timers = [];
    running.value = false;
    filled.value = true;
    shown.value = props.game.total;
    jumped.value++;
    stopListening();
}

function listen(): void {
    window.addEventListener('pointerdown', onTap, true);
    window.addEventListener('keydown', onTap, true);
}

function stopListening(): void {
    window.removeEventListener('pointerdown', onTap, true);
    window.removeEventListener('keydown', onTap, true);
}

/** Confetti for a personal best: equal to or above the previous best, or the first game; a total of 0 or an unknown best never. */
const celebrates = computed(
    () =>
        props.animate &&
        !reduced &&
        props.game.total > 0 &&
        props.previousBest !== 'unknown' &&
        (props.previousBest === null || props.game.total >= props.previousBest),
);

/** The confetti module once the burst played (a dynamic import: canvas-confetti is its own chunk). */
let confetti: Promise<typeof import('../../../fx/confetti')> | null = null;

function stopConfetti(): void {
    void confetti?.then(({ stop }) => stop());
}

function playAgain(): void {
    stopConfetti();
    void store.start();
}

onMounted(() => {
    if (running.value) {
        listen();
        // Bars and total start on the next frame, so the browser has painted their empty state first.
        requestAnimationFrame(() => {
            if (!running.value) return;
            filled.value = true;
            shown.value = props.game.total;
        });
        later(end, Math.max(ROLL_MS, (rows.value.length - 1) * STAGGER_MS + BAR_MS) + 50);
    }
    if (celebrates.value) {
        confetti = import('../../../fx/confetti');
        void confetti.then(({ burst }) => burst());
    }
});

onBeforeUnmount(() => {
    timers.forEach((t) => window.clearTimeout(t));
    stopListening();
    stopConfetti();
});
</script>

<template>
    <section class="ft floodlit" :class="{ 'ft--running': running }" aria-labelledby="ft-heading">
        <h2 id="ft-heading" class="ft-title t-display">{{ heading }} final score</h2>

        <p class="ft-score t-number" data-testid="final-score">
            <NumberRoll :key="jumped" :value="shown" :duration="ROLL_MS" /><span class="ft-max"> / {{ game.max }}</span>
        </p>

        <ol class="ft-bars" aria-hidden="true">
            <li v-for="(r, i) in rows" :key="r.key" class="ft-row" :style="{ '--kit': `var(${r.kit})`, '--i': i, '--share': r.share }">
                <span class="ft-name t-display">{{ r.title }}</span>
                <span class="ft-track"><span class="ft-bar" :class="{ 'ft-bar--on': filled }" data-testid="round-bar" /></span>
                <span class="ft-points t-number">{{ r.points }}<span class="ft-of"> / {{ r.max }}</span></span>
            </li>
        </ol>

        <table class="sr-only">
            <thead>
                <tr><th>Game</th><th>Points</th><th>Max</th></tr>
            </thead>
            <tbody>
                <tr v-for="r in rows" :key="r.key">
                    <td>{{ r.title }}</td><td>{{ r.points }}</td><td>{{ r.max }}</td>
                </tr>
                <tr><td>Total</td><td>{{ game.total }}</td><td>{{ game.max }}</td></tr>
            </tbody>
        </table>

        <BaseButton class="ft-again" size="lg" block :disabled="store.loading" @click="playAgain">Play again with new letters</BaseButton>
    </section>
</template>

<style scoped>
@layer game {
    .ft {
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 20px;
        min-height: 100%;
        padding: 28px 16px 32px;
        text-align: center;
    }

    .ft > :not(.sr-only) {
        width: 100%;
        max-width: 520px;
        min-width: 0;
    }

    .ft-title {
        margin: 0;
        font-size: var(--fs-28);
        line-height: 1.1;
        overflow-wrap: anywhere;
    }

    .ft-score {
        margin: 0;
        color: var(--c-floodlight);
        font-size: var(--fs-64);
        text-shadow: 0 0 28px color-mix(in srgb, var(--c-floodlight) 45%, transparent);
    }

    .ft-max {
        color: var(--c-mute);
        font-size: var(--fs-28);
        text-shadow: none;
        white-space: pre;
    }

    .ft-bars {
        display: grid;
        gap: 10px;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .ft-row {
        display: grid;
        grid-template-columns: minmax(84px, 112px) minmax(0, 1fr) minmax(52px, auto);
        align-items: center;
        gap: 10px;
        min-height: 36px;
    }

    .ft-name {
        overflow: hidden;
        font-size: var(--fs-16);
        text-align: left;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .ft-track {
        display: block;
        height: 14px;
        overflow: hidden;
        border-radius: 7px;
        background: color-mix(in srgb, var(--c-chalk) 10%, transparent);
    }

    /* The bar is full width and scaled from its left edge; the end state is the share of the maximum. */
    .ft-bar {
        display: block;
        width: 100%;
        height: 100%;
        border-radius: 7px;
        background: var(--kit);
        transform: scaleX(0);
        transform-origin: left center;
    }

    .ft-bar--on {
        transform: scaleX(var(--share));
    }

    .ft--running .ft-bar {
        transition: transform var(--dur-reveal) var(--ease-out) calc(var(--i) * 160ms);
    }

    .ft-points {
        font-size: var(--fs-20);
        text-align: right;
        white-space: nowrap;
    }

    .ft-of {
        color: var(--c-mute);
        font-size: var(--fs-14);
        white-space: pre;
    }
}
</style>
