<script setup lang="ts">
import Icon from '../ui/Icon.vue';

// The dock's status line: the round's status heading (data-testid="status-head", the texts the boards had in their
// status box) and the detail text (the `detail` prop or the default slot). It is a polite live region.
// Right and wrong show an icon and the word next to the heading, never colour alone.
//
// Nothing in it moves or resizes while a round runs: the Right/Wrong badge has a slot of its own at the end of the
// heading row, as wide as the wider word, kept (empty, aria-hidden) when neutral; the detail always reserves `lines`
// lines (2 by default; longer text still shows in full and grows the line).

withDefaults(
    defineProps<{
        head: string;
        detail?: string;
        state?: 'neutral' | 'right' | 'wrong';
        /** The detail lines to reserve. */
        lines?: number;
    }>(),
    { detail: undefined, state: 'neutral', lines: 2 },
);
</script>

<template>
    <div class="kit-status" :data-state="state" aria-live="polite" :style="{ '--status-lines': lines }">
        <div class="kit-status-row">
            <p class="kit-status-head t-display" data-testid="status-head">{{ head }}</p>
            <span
                class="kit-status-state t-display"
                :data-testid="state === 'neutral' ? undefined : 'status-state'"
                :aria-hidden="state === 'neutral' ? 'true' : undefined"
                ><span v-if="state !== 'neutral'" class="kit-status-word"
                    ><Icon :name="state === 'right' ? 'CircleCheck' : 'CircleAlert'" :size="18" :stroke-width="2.75" />{{
                        state === 'right' ? 'Right' : 'Wrong'
                    }}</span
                ></span
            >
        </div>
        <p class="kit-status-detail"><slot>{{ detail }}</slot></p>
    </div>
</template>

<style scoped>
@layer kit {
    .kit-status {
        --status-c: var(--c-mute);

        display: grid;
        align-content: start;
        gap: 2px;
        padding: 8px 12px;
        border-left: 4px solid var(--status-c);
        border-radius: var(--r-chip);
        background: var(--c-night-2);
        color: var(--c-chalk);
    }

    .kit-status[data-state='right'] {
        --status-c: var(--c-turf);
    }

    .kit-status[data-state='wrong'] {
        --status-c: var(--c-red);
    }

    /* The heading, then the badge slot at the row's end. */
    .kit-status-row {
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto;
        align-items: center;
        gap: 10px;
    }

    .kit-status-head {
        margin: 0;
        font-size: var(--fs-20);
        overflow-wrap: anywhere;
    }

    /* The badge slot: the shown word and two hidden stand-ins (icon width + "Right", icon width + "Wrong") share one
       cell, so the slot is as wide as the wider badge whatever it shows. */
    .kit-status-state {
        display: inline-grid;
        justify-items: end;
        align-items: center;
        color: var(--status-c);
        font-size: var(--fs-16);
    }

    .kit-status-state::before,
    .kit-status-state::after {
        grid-area: 1 / 1;
        padding-left: 22px;
        visibility: hidden;
    }

    .kit-status-state::before {
        content: 'Right' / '';
    }

    .kit-status-state::after {
        content: 'Wrong' / '';
    }

    .kit-status-word {
        grid-area: 1 / 1;
        display: inline-flex;
        align-items: center;
        gap: 4px;
    }

    .kit-status-detail {
        min-height: calc(var(--status-lines, 2) * 1.5em);
        margin: 0;
        color: var(--c-mute);
        font-size: var(--fs-14);
        line-height: 1.5;
        overflow-wrap: anywhere;
    }
}
</style>
