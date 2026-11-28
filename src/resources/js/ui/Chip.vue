<script setup lang="ts">
import { computed } from 'vue';
import Icon from './Icon.vue';
import { TONE_VAR, type Tone } from './ProgressRing.vue';

// A small label: neutral, the player's (You), right (Check icon), wrong (X icon) or in a colour (a game's kit).
// Right and wrong name themselves with an icon that has an accessible name, never with colour alone. `struck`
// crosses out a tried guess.

const props = withDefaults(
    defineProps<{
        variant?: 'neutral' | 'you' | 'right' | 'wrong' | 'tone';
        /** The colour of the `tone` variant. */
        tone?: Tone;
        struck?: boolean;
    }>(),
    { variant: 'neutral', tone: 'floodlight', struck: false },
);

const colour = computed(() => {
    switch (props.variant) {
        case 'you':
            return 'var(--c-you)';
        case 'right':
            return 'var(--c-turf)';
        case 'wrong':
            return 'var(--c-red)';
        case 'tone':
            return TONE_VAR[props.tone];
        default:
            return 'var(--c-mute)';
    }
});
</script>

<template>
    <span class="ui-chip" :data-variant="variant" :class="{ 'ui-chip--struck': struck }" :style="{ '--chip-c': colour }">
        <Icon v-if="variant === 'right'" name="Check" :size="16" :stroke-width="3" label="Right" />
        <Icon v-else-if="variant === 'wrong'" name="X" :size="16" :stroke-width="3" label="Wrong" />
        <span class="ui-chip-text"><slot /></span>
    </span>
</template>

<style scoped>
@layer kit {
    .ui-chip {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        min-height: 28px;
        max-width: 100%;
        padding: 3px 10px;
        border: 1px solid color-mix(in srgb, var(--chip-c) 60%, transparent);
        border-radius: var(--r-chip);
        background: color-mix(in srgb, var(--chip-c) 16%, var(--c-night-2));
        color: var(--c-chalk);
        font: 600 var(--fs-14) / 1.2 var(--font-text);
        white-space: nowrap;
    }

    .ui-chip :deep(.ui-icon) {
        color: var(--chip-c);
    }

    .ui-chip-text {
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .ui-chip--struck {
        color: var(--c-mute);
        text-decoration: line-through;
        text-decoration-thickness: 2px;
    }
}
</style>
