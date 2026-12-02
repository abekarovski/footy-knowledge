<script setup lang="ts">
import { useTemplateRef } from 'vue';
import NumberRoll from '../ui/NumberRoll.vue';

// The score bug: the broadcast plate at the top of every match screen. The player's name, the total over the
// maximum (the total rolls through NumberRoll, down for minus points) and, optionally, the current round's label
// tinted in that round's kit colour. The score element's text is "<total> / <max>" (e2e support.ts outOf).
// scoreRect() gives PointsFly its target.

const props = withDefaults(
    defineProps<{
        name: string;
        total: number;
        max: number;
        /** The current round, e.g. "Quickfire: 35 of 100". */
        label?: string;
        /** The CSS custom property that tints the label, e.g. "--kit-quickfire". */
        kit?: string;
    }>(),
    { label: undefined, kit: '--c-floodlight' },
);

const score = useTemplateRef<HTMLElement>('score');

/** The score element's box in viewport coordinates, the landing point of a points flight. */
function scoreRect(): DOMRect | null {
    return score.value?.getBoundingClientRect() ?? null;
}

defineExpose({ scoreRect });
</script>

<template>
    <div class="kit-bug" :style="{ '--bug-kit': `var(${props.kit})` }">
        <div class="kit-bug-plate">
            <span class="kit-bug-name t-display" data-testid="player-name" :title="name">{{ name }}</span>
            <span ref="score" class="kit-bug-score t-number" data-testid="score"
                ><NumberRoll :value="total" class="kit-bug-total" /><span class="kit-bug-max"> / {{ max }}</span></span
            >
        </div>
        <span v-if="label" class="kit-bug-label t-display" data-testid="scorebug-label">{{ label }}</span>
    </div>
</template>

<style scoped>
@layer kit {
    .kit-bug {
        display: inline-grid;
        justify-items: start;
        gap: 4px;
        max-width: 100%;
    }

    .kit-bug-plate {
        display: flex;
        align-items: stretch;
        max-width: 100%;
        border: 1px solid var(--c-line);
        border-radius: var(--r-chip);
        overflow: hidden;
        background: var(--c-night-2);
        box-shadow: 0 4px 0 color-mix(in srgb, var(--c-night) 70%, #000);
    }

    /* A block (not flex) box, so a long name ends in an ellipsis; centred in the plate by align-self. */
    .kit-bug-name {
        align-self: center;
        min-width: 0;
        padding: 8px 12px;
        overflow: hidden;
        color: var(--c-chalk);
        font-size: var(--fs-20);
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .kit-bug-score {
        display: flex;
        align-items: baseline;
        flex: none;
        padding: 8px 12px;
        background: var(--c-night);
        border-left: 1px solid var(--c-line);
        color: var(--c-you);
        font-size: var(--fs-28);
        white-space: nowrap;
    }

    .kit-bug-max {
        color: var(--c-mute);
        font-size: var(--fs-16);
        white-space: pre;
    }

    .kit-bug-label {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        max-width: 100%;
        overflow: hidden;
        color: var(--bug-kit);
        font-size: var(--fs-14);
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .kit-bug-label::before {
        content: '';
        flex: none;
        width: 12px;
        height: 4px;
        border-radius: 2px;
        background: var(--bug-kit);
    }
}
</style>
