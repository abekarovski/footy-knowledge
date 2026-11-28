<script setup lang="ts">
import { computed, useTemplateRef } from 'vue';
import Tile, { type TileState } from '../../../kit/Tile.vue';

// The rack of Longest Word: the 12 letters in 2 rows of 6 at the bottom of the stage.
//   pick    the first tile spins, the rest are closed ("?"): the letters are not stopped yet.
//   reveal  after Stop the letters turn over one every 250 ms (the board counts from server time); the next one spins.
//   play    12 buttons named "Letter X". A tile whose letter is in the word stays as a disabled, empty socket.
//   done    the 12 letters as plain tiles.
// The board owns the state; this only draws it and reports the tile that was tapped.

const props = defineProps<{
    letters: readonly string[];
    phase: 'pick' | 'reveal' | 'play' | 'done';
    /** Letters landed so far (reveal). */
    got: number;
    /** Indexes of the tiles whose letter is in the word. */
    used: ReadonlySet<number>;
    /** The letter on the spinning tile. */
    spin: string;
}>();

const emit = defineEmits<{ tap: [index: number] }>();

const root = useTemplateRef<HTMLElement>('root');

const COUNT = 12;
const cells = computed(() => Array.from({ length: COUNT }, (_, i) => i));
const playing = computed(() => props.phase === 'play');

function state(i: number): TileState {
    switch (props.phase) {
        case 'play':
            return props.used.has(i) ? 'disabled' : 'open';
        case 'done':
            return 'open';
        default:
            return i < props.got ? 'open' : 'closed';
    }
}

function text(i: number): string {
    switch (props.phase) {
        case 'play':
            return props.used.has(i) ? '' : (props.letters[i] ?? '');
        case 'done':
            return props.letters[i] ?? '';
        default:
            if (i < props.got) return props.letters[i] ?? '';
            return i === props.got ? props.spin : '?';
    }
}

/** The tile's element, for the flight between rack and slot. */
function el(i: number): HTMLElement | null {
    return (root.value?.children[i] as HTMLElement | undefined) ?? null;
}

defineExpose({ el });
</script>

<template>
    <div
        ref="root"
        class="lw-rack"
        data-testid="rack"
        :data-phase="phase"
        :role="phase === 'pick' || phase === 'reveal' ? undefined : 'group'"
        :aria-label="phase === 'pick' || phase === 'reveal' ? undefined : 'Letters'"
        :aria-hidden="phase === 'pick' || phase === 'reveal' ? 'true' : undefined"
    >
        <Tile
            v-for="i in cells"
            :key="i"
            class="lw-cell lw-tile"
            :class="{ 'lw-tile--spin': phase !== 'done' && phase !== 'play' && i === got }"
            data-testid="rack-tile"
            :static="!playing"
            :state="state(i)"
            :flip-on-reveal="!playing"
            :aria-label="playing ? `Letter ${letters[i]}` : undefined"
            @click="emit('tap', i)"
            >{{ text(i) }}</Tile
        >
    </div>
</template>

<style scoped>
@layer game {
    .lw-rack {
        display: grid;
        grid-template-columns: repeat(6, minmax(0, 1fr));
        gap: 6px;
    }

    /* The tiles share the width (down to 43 px at 320 px wide) and grow with the stage's height. */
    .lw-cell {
        width: 100%;
        min-width: 0;
        min-height: clamp(48px, 9cqh, 64px);
        --tile-fs: clamp(24px, 6.5cqw, 32px);
    }

    /* A tile that is not turned over yet, or the one that spins, is dimmer than a letter. */
    .lw-tile[data-state='closed'] {
        color: var(--c-mute);
    }

    .lw-tile--spin[data-state='closed'] {
        color: var(--kit, var(--c-floodlight));
    }
}
</style>
