<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, type Component } from 'vue';
import { prefersReduced } from '../fx/motion';

// The round intro: shown over the stage the first time a round opens in a game. A wipe in the round's kit colour
// (transform only), the glyph, the game name, its rule and its maximum, for `duration` ms (900); then it emits
// `done`. Any pointerdown or keydown anywhere skips it at once (emits `done` and hides). It never takes input: it
// has pointer-events: none and listens on window without stopping the event, so the tap that skips it also reaches
// the board under it. Under reduced motion it renders nothing and emits `done` at once. Logic never waits for it.
//
// Place it in a positioned container (the stage); it covers that container. The parent removes it on `done`.
//
// Not a dialog: it takes no focus and asks nothing (and getByRole('dialog') stays the confirm's). Not a live region
// either: the round's name is the selected tab's name, the rule stays behind the info button, and the dock's status
// line is the polite live region; announcing the intro too would talk over it and could be cut off when the intro
// leaves after 900 ms. Its wrapper is role="presentation" and its texts stay in the DOM, readable while it shows.

const props = withDefaults(
    defineProps<{
        title: string;
        /** The game's rule (the description in GAMES, stores/game.ts). */
        rule: string;
        /** The round's maximum points. */
        max: number;
        /** The CSS custom property of the round's kit colour, e.g. "--kit-quickfire". */
        kit: string;
        glyph?: Component;
        /** How long it shows, in ms (--dur-show). */
        duration?: number;
    }>(),
    { glyph: undefined, duration: 900 },
);

const emit = defineEmits<{ done: [reason: 'timeout' | 'skip' | 'reduced'] }>();

const visible = ref(false);
let timer: number | undefined;
let finished = false;

function finish(reason: 'timeout' | 'skip' | 'reduced'): void {
    if (finished) return;
    finished = true;
    visible.value = false;
    window.clearTimeout(timer);
    window.removeEventListener('pointerdown', skip, true);
    window.removeEventListener('keydown', skip, true);
    emit('done', reason);
}

function skip(): void {
    finish('skip');
}

onMounted(() => {
    if (prefersReduced.value) {
        finish('reduced');
        return;
    }
    visible.value = true;
    window.addEventListener('pointerdown', skip, { capture: true, passive: true });
    window.addEventListener('keydown', skip, true);
    timer = window.setTimeout(() => finish('timeout'), props.duration);
});

onBeforeUnmount(() => {
    finished = true;
    window.clearTimeout(timer);
    window.removeEventListener('pointerdown', skip, true);
    window.removeEventListener('keydown', skip, true);
});
</script>

<template>
    <div
        v-if="visible"
        class="kit-intro"
        role="presentation"
        data-testid="round-intro"
        :style="{ '--intro-kit': `var(${kit})`, '--intro-dur': `${duration}ms` }"
    >
        <div class="kit-intro-wipe" />
        <div class="kit-intro-body">
            <span class="kit-intro-glyph"><component :is="glyph" v-if="glyph" :size="56" /></span>
            <p class="kit-intro-title t-display">{{ title }}</p>
            <p class="kit-intro-rule">{{ rule }}</p>
            <p class="kit-intro-max t-display"><span class="t-number">{{ max }}</span> points max</p>
        </div>
    </div>
</template>

<style scoped>
@layer kit {
    .kit-intro {
        position: absolute;
        inset: 0;
        z-index: 20;
        display: grid;
        place-items: center;
        overflow: hidden;
        pointer-events: none;
        animation: kit-intro-fade var(--intro-dur) linear both;
    }

    /* The kit colour sweeps in from the left, holds, and leaves to the right. */
    .kit-intro-wipe {
        position: absolute;
        inset: 0;
        background: var(--intro-kit);
        transform-origin: left center;
        animation: kit-intro-wipe var(--intro-dur) var(--ease-out) both;
    }

    .kit-intro-body {
        position: relative;
        display: grid;
        justify-items: center;
        gap: 8px;
        max-width: 32ch;
        padding: 16px;
        color: var(--c-night);
        text-align: center;
        animation: kit-intro-body var(--intro-dur) var(--ease-out) both;
    }

    .kit-intro-glyph {
        display: inline-flex;
        min-height: 56px;
    }

    .kit-intro-title {
        margin: 0;
        font-size: var(--fs-40);
    }

    .kit-intro-rule {
        margin: 0;
        font: 600 var(--fs-16) / 1.35 var(--font-text);
    }

    .kit-intro-max {
        margin: 0;
        font-size: var(--fs-20);
    }

    .kit-intro-max .t-number {
        font-size: var(--fs-28);
    }

    @keyframes kit-intro-fade {
        0% {
            opacity: 0;
        }
        8%,
        86% {
            opacity: 1;
        }
        100% {
            opacity: 0;
        }
    }

    @keyframes kit-intro-wipe {
        0% {
            transform: scaleX(0);
        }
        28%,
        100% {
            transform: scaleX(1);
        }
    }

    @keyframes kit-intro-body {
        0%,
        18% {
            opacity: 0;
            transform: translateX(-24px);
        }
        40%,
        100% {
            opacity: 1;
            transform: translateX(0);
        }
    }
}
</style>
