<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useTicker } from '../../composables/ticker';
import TimerRing from '../../kit/TimerRing.vue';
import { useGame, type ClockPath } from '../../stores/game';
import type { RoundBase, RoundClockView } from '../../types';
import type { Tone } from '../../ui/ProgressRing.vue';

// The countdown of Connections, Quickfire, Step by Step and Associations, one component for the four boards. The clock is
// the server's (`play_ends_at`, server epoch ms): this component asks for it to start when the board is first shown (not
// while an intro covers it), shows the seconds left in a ring in the dock's action row, and when the time is up reads
// the game again, so the server closes the round. It never marks a round closed itself. Longest Word keeps its own ring.

const props = defineProps<{
    round: RoundBase<RoundClockView>;
    path: ClockPath;
    kit: Tone;
}>();

const store = useGame();
const tick = useTicker();

const open = computed(() => !props.round.completed && !store.finished);
const ends = computed(() => props.round.view.play_ends_at ?? null);
/** A stubbed fixture without the keys shows a still 60. */
const seconds = computed(() => props.round.view.seconds ?? 60);
const remaining = computed(() => {
    void tick.value;
    return ends.value === null ? seconds.value : Math.max(0, (ends.value - store.serverNow()) / 1000);
});

// Start: when the round is open, has no clock yet and nothing covers the board, one request at a time. An answer the
// store dropped (a move was in flight or answered meanwhile) is asked for again: at once when no move is running, else
// when that move's game update brings the watch back (the game object changes with every update).
let asking = false;

async function ask(): Promise<void> {
    asking = true;
    try {
        while ((await store.startRound(props.path)) === 'dropped' && !store.busy && open.value && ends.value === null && !store.covered) {
            // another try: each one was dropped only because a move happened meanwhile
        }
    } finally {
        asking = false;
    }
}

watch(
    () => (open.value && ends.value === null && !store.covered ? store.game : null),
    (game) => {
        if (game && !asking) void ask();
    },
    { immediate: true },
);

// Close: at zero the game is read again (the server closes the round on that read), once a second until the round is
// completed. Errors are swallowed: the next beat tries again.
const over = computed(() => open.value && ends.value !== null && remaining.value <= 0);
let timer: number | undefined;

function stop(): void {
    window.clearInterval(timer);
    timer = undefined;
}

async function close(): Promise<void> {
    if (store.busy) return;
    try {
        await store.reload();
    } catch {
        // the next beat reads again
    }
}

watch(
    over,
    (now) => {
        stop();
        if (!now) return;
        void close();
        timer = window.setInterval(() => void close(), 1000);
    },
    { immediate: true },
);
onBeforeUnmount(stop);
</script>

<template>
    <Teleport v-if="open" to="#dock-action" defer>
        <TimerRing :remaining="remaining" :seconds="seconds" :kit="kit" :size="48" data-testid="round-clock" />
    </Teleport>
</template>
