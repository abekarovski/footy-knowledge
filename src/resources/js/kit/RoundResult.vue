<script setup lang="ts">
// The round result plate, shown in the dock when a round ends: the board's end heading (data-testid="status-head"),
// its detail text (the `detail` prop or the default slot), the round's points and the "Next: …" or "See your result"
// buttons in the `actions` slot (BaseButton). The edge carries the round's kit colour. It is a polite live region.
// In the dock it fills the box of the status line and the action row it replaces (ActionDock), the buttons at the
// bottom, so the dock keeps its height when a round ends.

withDefaults(
    defineProps<{
        head: string;
        detail?: string;
        /** The round's points; the points line shows only when given. */
        points?: number;
        max?: number;
        /** The CSS custom property of the round's kit colour, e.g. "--kit-connections". */
        kit?: string;
    }>(),
    { detail: undefined, points: undefined, max: undefined, kit: '--c-floodlight' },
);
</script>

<template>
    <div class="kit-result" data-testid="round-result" aria-live="polite" :style="{ '--result-kit': `var(${kit})` }">
        <div class="kit-result-top">
            <p class="kit-result-head t-display" data-testid="status-head">{{ head }}</p>
            <p v-if="points !== undefined" class="kit-result-points" data-testid="result-points">
                <span class="kit-result-value t-number">{{ points }}</span>
                <span v-if="max !== undefined" class="kit-result-max t-display"> of {{ max }}</span>
                <span class="kit-result-unit t-display"> points</span>
            </p>
        </div>
        <p v-if="$slots.default || detail" class="kit-result-detail"><slot>{{ detail }}</slot></p>
        <div v-if="$slots.actions" class="kit-result-actions"><slot name="actions" /></div>
    </div>
</template>

<style scoped>
@layer kit {
    .kit-result {
        position: relative;
        display: flex;
        flex-direction: column;
        gap: 6px;
        padding: 10px 14px 10px 18px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        overflow: hidden;
        background: linear-gradient(
            100deg,
            color-mix(in srgb, var(--result-kit) 16%, var(--c-night-2)) 0%,
            var(--c-night-2) 55%
        );
        color: var(--c-chalk);
    }

    /* The kit-coloured edge. */
    .kit-result::before {
        content: '';
        position: absolute;
        inset: 0 auto 0 0;
        width: 6px;
        background: var(--result-kit);
    }

    .kit-result-top {
        display: flex;
        flex-wrap: wrap;
        align-items: baseline;
        justify-content: space-between;
        gap: 4px 12px;
    }

    .kit-result-head {
        margin: 0;
        font-size: var(--fs-28);
        overflow-wrap: anywhere;
    }

    .kit-result-points {
        display: flex;
        align-items: baseline;
        margin: 0;
        white-space: pre;
    }

    .kit-result-value {
        color: var(--result-kit);
        font-size: var(--fs-28);
    }

    .kit-result-max,
    .kit-result-unit {
        color: var(--c-mute);
        font-size: var(--fs-16);
    }

    .kit-result-detail {
        margin: 0;
        color: var(--c-mute);
        font-size: var(--fs-14);
        line-height: 1.5;
        overflow-wrap: anywhere;
    }

    /* At the bottom of the plate, whatever height the dock gives it. */
    .kit-result-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-top: auto;
    }
}
</style>
