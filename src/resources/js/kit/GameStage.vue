<script setup lang="ts">
import { computed } from 'vue';
import { TONE_VAR, type Tone } from '../ui/ProgressRing.vue';

// The stage of the match screen, on the dimmed floodlit pitch: one scroller (data-testid="stage-scroll") that holds the
// stage (data-testid="stage", the board and nothing else) and, in the `dock` slot, the dock under it in normal flow.
// Nothing is positioned over the board; a board that is taller than the room pushes the dock down and the scroller
// scrolls.
//
// The scroller is the named size container (`stage`), so a board sizes itself with container queries and cqw/cqh units,
// and its bottom padding reserves the dock's height (--dock-reserve, from `reserve`): the content box is the room above
// the dock, and the dock sits in the reserved padding through its negative bottom margin. With a board that fits,
// nothing scrolls. The board wrapper is an inline-size container (`board`) for its own width and at least as tall as
// the stage; it keeps its natural height when that is more. It is capped at 520 px from 480 px wide and at 560 px from
// 768 px, centred. `--kit` carries the game's colour to everything inside.

const props = withDefaults(
    defineProps<{
        /** The game's kit colour, set as --kit for the board. */
        kit?: Tone;
        /** Show the dock (the `dock` slot, which stays mounted while hidden) and keep its room under the board. */
        dock?: boolean;
        /** The dock's height in px (ActionDock's `reserve`); null until it is measured, the stylesheet's guess then. */
        reserve?: number | null;
    }>(),
    { kit: 'floodlight', dock: false, reserve: null },
);

const style = computed(() => ({
    '--kit': TONE_VAR[props.kit],
    '--dock-reserve': props.dock && props.reserve !== null ? `${props.reserve}px` : undefined,
}));
</script>

<template>
    <div class="kit-stage-wrap floodlit-dim" data-testid="stage-scroll" :data-dock="dock ? 'true' : undefined" :style="style">
        <div class="kit-stage" data-testid="stage">
            <div class="kit-board" data-testid="board">
                <slot />
            </div>
        </div>
        <div v-if="$slots.dock" v-show="dock" class="kit-stage-dock">
            <slot name="dock" />
        </div>
    </div>
</template>

<style scoped>
@layer kit {
    .kit-stage-wrap {
        --dock-reserve: 0px;

        display: flex;
        flex-direction: column;
        box-sizing: border-box;
        height: 100%;
        min-height: 0;
        padding: 12px 16px calc(12px + var(--dock-reserve));
        overflow-y: auto;
        overscroll-behavior: contain;
        container: stage / size;
    }

    /* Until the dock is measured: its padding, border, status, gap and action (the values of ActionDock.vue). */
    .kit-stage-wrap[data-dock] {
        --dock-reserve: calc(12px + 1px + 80px + 10px + 52px + max(12px, env(safe-area-inset-bottom)));
    }

    /* The floodlight (base.css) covers the scroller's whole box and stays there while the content scrolls: both layers
       are sticky, come first and take no room (their margins cancel their height and the padding). */
    .kit-stage-wrap::before,
    .kit-stage-wrap::after {
        position: sticky;
        inset: -12px auto auto;
        order: -1;
        flex: none;
        height: calc(100cqh + 24px + var(--dock-reserve));
        margin: -12px -16px calc(-100cqh - 12px - var(--dock-reserve));
    }

    .kit-stage {
        position: relative;
        flex: none;
        min-height: 100%;
    }

    .kit-board {
        container: board / inline-size;
        position: relative;
        width: 100%;
        min-height: 100cqh;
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

    /* The full width of the scroller, 12 px under the stage; the bottom margin takes it into the reserved padding. The
       12 px are padding, not a top margin: with a dock as high as the reserve the margin box is then empty at the end of
       the stage, and the scroller has nothing to scroll (Chromium measures a negative margin box from its top, as 0). */
    .kit-stage-dock {
        display: flow-root;
        flex: none;
        padding-top: 12px;
        margin: 0 -16px calc(-12px - var(--dock-reserve));
    }
}
</style>
