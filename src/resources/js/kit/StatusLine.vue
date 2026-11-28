<script setup lang="ts">
import Icon from '../ui/Icon.vue';

// The dock's status line: the round's status heading (data-testid="status-head", the texts the boards had in their
// status box) and an optional detail line (the `detail` prop or the default slot). It is a polite live region.
// Right and wrong show an icon and the word next to the heading, never colour alone.

withDefaults(
    defineProps<{
        head: string;
        detail?: string;
        state?: 'neutral' | 'right' | 'wrong';
    }>(),
    { detail: undefined, state: 'neutral' },
);
</script>

<template>
    <div class="kit-status" :data-state="state" aria-live="polite">
        <div class="kit-status-row">
            <span v-if="state !== 'neutral'" class="kit-status-state t-display" data-testid="status-state"
                ><Icon :name="state === 'right' ? 'CircleCheck' : 'CircleAlert'" :size="18" :stroke-width="2.75" />{{
                    state === 'right' ? 'Right' : 'Wrong'
                }}</span
            >
            <p class="kit-status-head t-display" data-testid="status-head">{{ head }}</p>
        </div>
        <p v-if="$slots.default || detail" class="kit-status-detail"><slot>{{ detail }}</slot></p>
    </div>
</template>

<style scoped>
@layer kit {
    .kit-status {
        --status-c: var(--c-mute);

        display: grid;
        gap: 2px;
        min-width: 0;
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

    .kit-status-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 4px 10px;
        min-width: 0;
    }

    .kit-status-state {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        flex: none;
        color: var(--status-c);
        font-size: var(--fs-16);
    }

    .kit-status-head {
        min-width: 0;
        margin: 0;
        font-size: var(--fs-20);
        overflow-wrap: anywhere;
    }

    .kit-status-detail {
        margin: 0;
        color: var(--c-mute);
        font-size: var(--fs-14);
        overflow-wrap: anywhere;
    }
}
</style>
