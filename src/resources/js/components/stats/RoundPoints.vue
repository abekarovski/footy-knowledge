<script setup lang="ts">
import type { RoundKey } from '../../types';
import { KIT, ORDER, title } from './gameKit';

// Five bars side by side, one per game in play order, each with its points as text under it ("60 / 100"). A bar is
// full at the maximum the server gave for that round.

const props = defineProps<{
    rounds: Partial<Record<RoundKey, number>>;
    max: Record<RoundKey, number>;
}>();

const score = (key: RoundKey): number => props.rounds[key] ?? 0;
const fill = (key: RoundKey): number => Math.min(1, Math.max(0, score(key) / props.max[key]));
</script>

<template>
    <ul class="rp">
        <li v-for="key in ORDER" :key="key" class="rp-bar" data-testid="round-bar" :style="{ '--kit': KIT[key].colour, '--fill': fill(key) }">
            <component :is="KIT[key].glyph" :size="20" class="rp-glyph" />
            <span class="rp-track" aria-hidden="true"><span class="rp-fill" /></span>
            <span class="sr-only">{{ title(key) }}: </span>
            <span class="rp-points" data-testid="game-points">{{ score(key) }} / {{ max[key] }}</span>
        </li>
    </ul>
</template>

<style scoped>
@layer kit {
    /* Equal columns; on a phone too narrow for that, the column of the longest text takes what it needs. */
    .rp {
        display: grid;
        grid-template-columns: repeat(5, minmax(max-content, 1fr));
        gap: 6px;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .rp-bar {
        position: relative;
        display: grid;
        gap: 6px;
        color: var(--kit);
    }

    .rp-glyph {
        justify-self: start;
    }

    /* The fill's length is a transform, never a width. */
    .rp-track {
        display: block;
        overflow: hidden;
        height: 10px;
        border-radius: 5px;
        background: color-mix(in srgb, var(--kit) 18%, var(--c-night));
    }

    .rp-fill {
        display: block;
        width: 100%;
        height: 100%;
        border-radius: 5px;
        background: var(--kit);
        transform: scaleX(var(--fill));
        transform-origin: left center;
    }

    .rp-points {
        color: var(--c-chalk);
        font-size: var(--fs-12);
        font-variant-numeric: tabular-nums;
        line-height: 1.2;
        white-space: nowrap;
    }
}
</style>
