<script setup lang="ts">
import { computed } from 'vue';
import ProgressRing, { type Tone } from '../ui/ProgressRing.vue';

// The ring clock of a timed round. It only displays: the board computes `remaining` from server time and passes it
// in. It shows whole seconds counting down (59.2 s left reads 60, as the old clock did with 60 minus the whole seconds
// gone), the ring empties with the time, and under 10 shown seconds it turns urgent: Red card and a pulse once a
// second (ProgressRing's, off under reduced motion). A timer role with a name and the seconds as its text; the ring
// itself is decorative (aria-hidden), so the number sits over it, outside it.

const props = withDefaults(
    defineProps<{
        /** Seconds left; fractions allowed. */
        remaining: number;
        /** The round's full time in seconds. */
        seconds?: number;
        /** The game's kit colour. */
        kit?: Tone;
        /** Diameter in px. */
        size?: number;
        /** The timer's accessible name. */
        label?: string;
    }>(),
    { seconds: 60, kit: 'floodlight', size: 88, label: 'Time left' },
);

const left = computed(() => Math.min(props.seconds, Math.max(0, props.remaining)));
const shown = computed(() => Math.ceil(left.value));
const urgent = computed(() => shown.value < 10);
</script>

<template>
    <div class="kit-timer" role="timer" :aria-label="label" :data-urgent="urgent ? 'true' : 'false'">
        <ProgressRing class="kit-timer-ring" :value="left" :max="seconds" :tone="kit" :urgent="urgent" :size="size" :thickness="10" />
        <span class="kit-timer-value t-number" :style="{ fontSize: `${Math.round(size * 0.4)}px` }">
            {{ shown }}<span class="sr-only"> seconds</span>
        </span>
    </div>
</template>

<style scoped>
@layer kit {
    .kit-timer {
        display: inline-grid;
        flex: none;
        place-items: center;
    }

    .kit-timer-ring,
    .kit-timer-value {
        grid-area: 1 / 1;
    }

    .kit-timer-value {
        position: relative;
        color: var(--c-chalk);
    }
}
</style>
