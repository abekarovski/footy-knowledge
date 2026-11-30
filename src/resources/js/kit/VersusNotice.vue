<script setup lang="ts">
import { computed } from 'vue';
import { useTicker } from '../composables/ticker';

// The versus notice: the one line a battle shows while a clock runs for the opponent, in MatchShell's banner place
// (the 14 px line under the HUD below 1024 px, the banner area from 1024 px). It brings no box of its own: put it on
// the banner element (`<VersusNotice class="hud-banner" …>`), which gives the plate, size and position.
//
//   kind "deadline", role "waiting" (the player who reached Full Time; `name` is the other player):
//       "Waiting for <name>: 1:58"
//   kind "deadline", role "playing" (`name` is the player who reached Full Time):
//       "<name> reached Full Time. 1:58 to finish."
//   kind "away" (`name` is the disconnected opponent): "<name> disconnected 0:27"
//
// The time is `untilMs - (Date.now() + offset)` in whole seconds rounded up, as m:ss, never below 0:00; `offset` is
// the server clock minus the browser clock in ms. `frozenAt` (the dev kit only) shows it as if the browser clock
// stood at that time and stops it. The time is aria-hidden so the status region does not read out every second.

const props = withDefaults(
    defineProps<{
        kind: 'away' | 'deadline';
        /** Used for `deadline`; `away` ignores it. */
        role?: 'waiting' | 'playing';
        name: string;
        /** When the clock runs out, server time in ms. */
        untilMs: number;
        /** Server clock minus browser clock, in ms. */
        offset: number;
        frozenAt?: number;
    }>(),
    { role: 'waiting', frozenAt: undefined },
);

const now = useTicker(1000);

const time = computed(() => {
    const at = props.frozenAt ?? now.value;
    const seconds = Math.max(0, Math.ceil((props.untilMs - (at + props.offset)) / 1000));
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
});
</script>

<template>
    <p class="kit-notice" role="status" data-testid="versus-notice" :data-kind="kind">
        <template v-if="kind === 'away'">{{ name }} disconnected </template>
        <template v-else-if="role === 'waiting'">Waiting for {{ name }}: </template>
        <template v-else>{{ name }} reached Full Time. </template>
        <span class="kit-notice-time" data-testid="versus-notice-time" aria-hidden="true">{{ time }}</span>
        <template v-if="kind === 'deadline' && role === 'playing'"> to finish.</template>
    </p>
</template>

<style scoped>
@layer kit {
    .kit-notice {
        margin: 0;
        color: var(--c-chalk);
        animation: kit-notice-in var(--dur-quick) var(--ease-out) both;
    }

    .kit-notice-time {
        color: var(--c-floodlight);
        font-variant-numeric: tabular-nums;
    }

    .kit-notice[data-kind='away'] .kit-notice-time {
        color: var(--c-red);
    }

    @keyframes kit-notice-in {
        from {
            opacity: 0;
        }
        to {
            opacity: 1;
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .kit-notice {
            animation-duration: var(--dur-fade);
        }
    }
}
</style>
