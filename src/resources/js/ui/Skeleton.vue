<script setup lang="ts">
import { computed } from 'vue';

// A placeholder while content loads. Every part is hidden from assistive tech: the region that loads carries
// aria-busy. Attributes (data-testid) land on the root. The shimmer is a light band moved by transform; under
// prefers-reduced-motion it does not move.

const props = withDefaults(
    defineProps<{
        shape?: 'line' | 'block' | 'circle';
        /** Number of text lines for `line`; the last one is shorter. */
        lines?: number;
        /** CSS width (line, block); the diameter for circle. */
        width?: string;
        /** CSS height (block). */
        height?: string;
    }>(),
    { shape: 'line', lines: 1, width: undefined, height: undefined },
);

const parts = computed(() => (props.shape === 'line' ? Math.max(1, props.lines) : 1));

const style = computed(() => {
    if (props.shape === 'circle') {
        const d = props.width ?? '48px';
        return { width: d, height: d };
    }
    if (props.shape === 'block') return { width: props.width ?? '100%', height: props.height ?? '96px' };
    return { width: props.width ?? '100%' };
});
</script>

<template>
    <div class="ui-skel" :data-shape="shape" :style="style" aria-hidden="true">
        <span v-for="i in parts" :key="i" class="ui-skel-part" />
    </div>
</template>

<style scoped>
@layer kit {
    .ui-skel {
        display: grid;
        gap: 10px;
    }

    .ui-skel-part {
        position: relative;
        display: block;
        overflow: hidden;
        height: 14px;
        border-radius: 7px;
        background: var(--c-night-2);
        box-shadow: inset 0 0 0 1px var(--c-line);
    }

    .ui-skel[data-shape='line'] .ui-skel-part:last-child:not(:first-child) {
        width: 60%;
    }

    .ui-skel[data-shape='block'] .ui-skel-part {
        height: 100%;
        border-radius: var(--r-tile);
    }

    .ui-skel[data-shape='circle'] .ui-skel-part {
        height: 100%;
        border-radius: 50%;
    }

    .ui-skel-part::after {
        content: '';
        position: absolute;
        inset: 0;
        background: linear-gradient(
            100deg,
            transparent 20%,
            color-mix(in srgb, var(--c-chalk) 9%, transparent) 50%,
            transparent 80%
        );
        transform: translateX(-100%);
        animation: ui-skel-shimmer 1.4s var(--ease-out) infinite;
    }

    @keyframes ui-skel-shimmer {
        to {
            transform: translateX(100%);
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .ui-skel-part::after {
            animation: none;
            opacity: 0;
        }
    }
}
</style>
