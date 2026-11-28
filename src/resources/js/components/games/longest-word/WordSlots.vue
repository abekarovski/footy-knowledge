<script setup lang="ts">
import { computed, useTemplateRef } from 'vue';
import Tile from '../../../kit/Tile.vue';

// The word slots of Longest Word: the letters of the word so far, in 2 rows of 6 like the rack, above it. A filled
// slot is a button named "Remove letter X" that takes the letter back to the rack; the empty slots are plain
// outlines. A letter that no tile on the board can make (typed on a keyboard) shows as wrong, with its icon and its
// word, and the board refuses the word when it is locked in.

const props = defineProps<{
    /** The letters of the word, in order. */
    letters: readonly string[];
    /** Per letter: a tile on the board makes it. */
    onBoard: readonly boolean[];
}>();

const emit = defineEmits<{ remove: [index: number] }>();

const root = useTemplateRef<HTMLElement>('root');

const CAPACITY = 12;
const empty = computed(() => Math.max(0, CAPACITY - props.letters.length));

/** The slot's element, for the flight between rack and slot. */
function el(k: number): HTMLElement | null {
    return (root.value?.children[k] as HTMLElement | undefined) ?? null;
}

defineExpose({ el });
</script>

<template>
    <div ref="root" class="lw-slots" data-testid="word-slots" role="group" aria-label="Word slots">
        <Tile
            v-for="(c, k) in letters"
            :key="k"
            class="lw-cell lw-slot"
            :state="onBoard[k] ? 'open' : 'wrong'"
            :flip-on-reveal="false"
            :aria-label="`Remove letter ${c}`"
            wrong-text="Not on the board"
            @click="emit('remove', k)"
            >{{ c }}</Tile
        >
        <div v-for="n in empty" :key="`e${n}`" class="lw-cell lw-slot-empty" aria-hidden="true"></div>
    </div>
</template>

<style scoped>
@layer game {
    .lw-slots {
        display: grid;
        grid-template-columns: repeat(6, minmax(0, 1fr));
        gap: 6px;
    }

    .lw-cell {
        width: 100%;
        min-width: 0;
        min-height: clamp(48px, 9cqh, 64px);
        --tile-fs: clamp(24px, 6.5cqw, 32px);
    }

    /* A placed letter wears the game's colour; the rack's letters are chalk. */
    .lw-slot[data-state='open'] {
        --tile-face: var(--kit, var(--c-floodlight));
        --tile-edge: var(--kit, var(--c-floodlight));
        --tile-lip: color-mix(in srgb, var(--kit, var(--c-floodlight)) 55%, #000);
        --tile-ink: var(--c-night);
    }

    .lw-slot-empty {
        border: 2px dashed var(--c-line);
        border-radius: var(--r-tile);
        background: color-mix(in srgb, var(--c-night) 55%, transparent);
    }
}
</style>
