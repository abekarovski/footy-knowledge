<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';

// The versus intro: a full-screen card shown once when a battle starts, before the first round intro. The player's
// name slides in from the left, "VS" pops in the middle, the opponent's name slides in from the right (transform and
// opacity only), about 1.8 s in all; then it emits `done`. Any pointerdown or keydown skips it at once (emits `done`
// and hides). Under reduced motion it is one --dur-fade fade (names static, no slide, no pop) and emits `done` as it
// ends. It reads the preference itself (matchMedia) and imports no motion library.
//
// It covers the whole screen and takes the tap that skips it, so that tap never reaches the board under it. Not a
// dialog: it takes no focus; its wrapper is role="presentation" and the names stay in the DOM. The parent removes it
// on `done`. Logic never waits for it.

const props = withDefaults(defineProps<{ me: string; opponent: string; duration?: number }>(), { duration: 1800 });

const emit = defineEmits<{ done: [] }>();

/** --dur-fade of tokens.css in ms, how long the reduced-motion fade lasts. */
const FADE_MS = 120;

const visible = ref(false);
const reduced = ref(false);
let timer: number | undefined;
let finished = false;

function finish(): void {
    if (finished) return;
    finished = true;
    visible.value = false;
    window.clearTimeout(timer);
    window.removeEventListener('pointerdown', finish, true);
    window.removeEventListener('keydown', finish, true);
    emit('done');
}

onMounted(() => {
    reduced.value = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    visible.value = true;
    window.addEventListener('pointerdown', finish, { capture: true, passive: true });
    window.addEventListener('keydown', finish, true);
    timer = window.setTimeout(finish, reduced.value ? FADE_MS : props.duration);
});

onBeforeUnmount(() => {
    finished = true;
    window.clearTimeout(timer);
    window.removeEventListener('pointerdown', finish, true);
    window.removeEventListener('keydown', finish, true);
});
</script>

<template>
    <div
        v-if="visible"
        class="kit-vs"
        role="presentation"
        data-testid="versus-intro"
        :style="{ '--vs-dur': `${duration}ms` }"
    >
        <div class="kit-vs-body">
            <p class="kit-vs-name kit-vs-me t-display" :title="me">{{ me }}</p>
            <p class="kit-vs-mark t-display">VS</p>
            <p class="kit-vs-name kit-vs-opp t-display" :title="opponent">{{ opponent }}</p>
        </div>
    </div>
</template>

<style scoped>
@layer kit {
    .kit-vs {
        position: fixed;
        inset: 0;
        z-index: 70;
        display: grid;
        place-items: center;
        padding: 16px;
        background: var(--c-night);
        animation: kit-vs-fade var(--vs-dur) linear both;
    }

    .kit-vs-body {
        display: grid;
        justify-items: center;
        gap: 8px;
        width: min(100%, 640px);
        text-align: center;
    }

    .kit-vs-name {
        max-width: 100%;
        margin: 0;
        overflow: hidden;
        color: var(--c-chalk);
        font-size: var(--fs-40);
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .kit-vs-me {
        color: var(--c-you);
        animation: kit-vs-me var(--vs-dur) var(--ease-out) both;
    }

    .kit-vs-opp {
        color: var(--c-floodlight);
        animation: kit-vs-opp var(--vs-dur) var(--ease-out) both;
    }

    .kit-vs-mark {
        margin: 0;
        color: var(--c-mute);
        font-size: var(--fs-64);
        animation: kit-vs-mark var(--vs-dur) var(--ease-spring) both;
    }

    @keyframes kit-vs-fade {
        0% {
            opacity: 0;
        }
        6%,
        90% {
            opacity: 1;
        }
        100% {
            opacity: 0;
        }
    }

    @keyframes kit-vs-me {
        0%,
        4% {
            opacity: 0;
            transform: translateX(-48px);
        }
        24%,
        100% {
            opacity: 1;
            transform: translateX(0);
        }
    }

    @keyframes kit-vs-mark {
        0%,
        24% {
            opacity: 0;
            transform: scale(0.4);
        }
        42%,
        100% {
            opacity: 1;
            transform: scale(1);
        }
    }

    @keyframes kit-vs-opp {
        0%,
        40% {
            opacity: 0;
            transform: translateX(48px);
        }
        60%,
        100% {
            opacity: 1;
            transform: translateX(0);
        }
    }

    @keyframes kit-vs-reduced {
        from {
            opacity: 0;
        }
        to {
            opacity: 1;
        }
    }

    /* Reduced motion: no slide, no pop; the card fades in once and is done. */
    @media (prefers-reduced-motion: reduce) {
        .kit-vs {
            animation: kit-vs-reduced var(--dur-fade) linear both;
        }

        .kit-vs-me,
        .kit-vs-opp,
        .kit-vs-mark {
            animation: none;
        }
    }
}
</style>
