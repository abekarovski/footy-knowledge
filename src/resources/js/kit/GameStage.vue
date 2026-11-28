<script setup lang="ts">
import { computed } from 'vue';
import { TONE_VAR, type Tone } from '../ui/ProgressRing.vue';

// The stage of the match screen: the board and nothing else, on the dimmed floodlit pitch. The stage is a named size
// container (`stage`), so a board sizes itself with container queries and cqw/cqh units; the board wrapper is an
// inline-size container (`board`) for its own width. The board is capped at 520 px from 480 px wide and at 560 px
// from 768 px, centred. Below 640 px of height (a short or landscape phone) or with `scroll`, the board keeps its
// natural height and scrolls inside the stage, so the HUD and the dock stay. `--kit` carries the game's colour to
// everything inside.

const props = withDefaults(
    defineProps<{
        /** The game's kit colour, set as --kit for the board. */
        kit?: Tone;
        /** Scroll the board inside the stage whatever the height (otherwise only below 640 px of height). */
        scroll?: boolean;
    }>(),
    { kit: 'floodlight', scroll: false },
);

const style = computed(() => ({ '--kit': TONE_VAR[props.kit] }));
</script>

<template>
    <div class="kit-stage-wrap floodlit-dim" :style="style">
        <div class="kit-stage" data-testid="stage" :data-scroll="scroll ? 'true' : undefined">
            <div class="kit-board" data-testid="board">
                <slot />
            </div>
        </div>
    </div>
</template>

<style scoped>
@layer kit {
    .kit-stage-wrap {
        display: grid;
        grid-template: minmax(0, 1fr) / minmax(0, 1fr);
        height: 100%;
        min-height: 0;
        min-width: 0;
    }

    .kit-stage {
        container: stage / size;
        position: relative;
        overflow: hidden;
        padding: 12px 16px;
        overscroll-behavior: contain;
    }

    .kit-board {
        container: board / inline-size;
        position: relative;
        width: 100%;
        height: 100%;
        margin-inline: auto;
    }

    @media (min-width: 480px) {
        .kit-board {
            max-width: 520px;
        }
    }

    @media (min-width: 768px) {
        .kit-board {
            max-width: 560px;
        }
    }

    .kit-stage[data-scroll='true'] {
        overflow-y: auto;
    }

    .kit-stage[data-scroll='true'] .kit-board {
        height: auto;
        min-height: 100%;
    }

    @media (max-height: 639.98px) {
        .kit-stage {
            overflow-y: auto;
        }

        .kit-board {
            height: auto;
            min-height: 100%;
        }
    }
}
</style>
