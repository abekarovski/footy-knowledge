<script setup lang="ts">
import { useEventListener } from '@vueuse/core';
import { computed, onMounted, ref } from 'vue';

// The dock under the stage. Boards place their parts here with <Teleport to="#dock-…" defer>: the tried guesses
// below 1024 px (#dock-tried, a chip row; from 1024 px they go to the side panel), the status line (#dock-status),
// the main action (#dock-action) and the answer input (#dock-input). An empty target takes no room. The chip row
// takes none either: it sits on the dock's top edge, in the stage's bottom padding and the dock's top padding, so a
// wrong guess never shrinks the stage (lead decision 23).
//
// The status and the action keep their size while a round runs: the status line reserves its height
// (--dock-status-h: StatusLine's padding, heading and two detail lines), the action row --dock-action-h (one
// BaseButton), and a round result plate that takes the place of both fills exactly that box (status, gap, action).
//
// The dock follows the visual viewport: when the on-screen keyboard covers the bottom of the layout viewport, the
// dock is lifted by that much with a transform, so the input sits above the keyboard and the stage and the board
// neither move nor resize. useWindowSize({ type: 'visual' }) of @vueuse/core has no offsetTop and does not listen to
// the visual viewport's scroll, so this listens itself. While the page is pinch-zoomed (scale above 1) the dock
// stays where it is.

const props = withDefaults(
    defineProps<{
        /** Lift the dock above the on-screen keyboard. */
        followKeyboard?: boolean;
    }>(),
    { followKeyboard: true },
);

const lift = ref(0);

function update(): void {
    const vv = window.visualViewport;
    if (!props.followKeyboard || !vv || vv.scale > 1.01) {
        lift.value = 0;
        return;
    }
    lift.value = Math.max(0, Math.round(window.innerHeight - vv.height - vv.offsetTop));
}

useEventListener(() => window.visualViewport, ['resize', 'scroll'], update, { passive: true });
useEventListener(window, 'resize', update, { passive: true });
onMounted(update);

const style = computed(() => ({ '--dock-lift': `${lift.value}px` }));
</script>

<template>
    <div class="kit-dock" data-testid="dock" :data-lifted="lift > 0 ? 'true' : undefined" :style="style">
        <div id="dock-tried" class="kit-dock-tried"></div>
        <div id="dock-status" class="kit-dock-status"></div>
        <div id="dock-action" class="kit-dock-action"></div>
        <div id="dock-input" class="kit-dock-input"></div>
        <slot />
    </div>
</template>

<style scoped>
@layer kit {
    .kit-dock {
        /* StatusLine: 8 + 8 padding, a 20 px heading, 2 px gap, two 21 px detail lines. */
        --dock-status-h: 80px;
        /* One BaseButton (52 px). */
        --dock-action-h: 52px;
        --dock-gap: 10px;

        position: relative;
        z-index: 2;
        display: grid;
        gap: var(--dock-gap);
        padding: 12px 16px max(12px, env(safe-area-inset-bottom));
        padding-left: max(16px, env(safe-area-inset-left));
        padding-right: max(16px, env(safe-area-inset-right));
        border-top: 1px solid var(--c-line);
        border-radius: var(--r-card) var(--r-card) 0 0;
        background: var(--c-night-2);
        transform: translate3d(0, calc(-1 * var(--dock-lift, 0px)), 0);
        transition: transform var(--dur-quick) var(--ease-out);
    }

    .kit-dock > :empty {
        display: none;
    }

    /* Tried guesses as one row of 20 px chips on the dock's top edge (12 px above it, in the stage's bottom padding,
       8 px into the dock's top padding), scrolling sideways rather than wrapping into more rows. */
    .kit-dock-tried {
        position: absolute;
        inset: -12px 16px auto;
        display: flex;
        gap: 6px;
        overflow-x: auto;
        scrollbar-width: none;
    }

    .kit-dock-tried > :deep(*) {
        min-height: 20px;
        padding-block: 0;
    }

    /* A grid, so the status line or the result plate stretches to the reserved height. */
    .kit-dock-status {
        display: grid;
        min-height: var(--dock-status-h);
    }

    /* The result plate stands in for the status line and the action row (the boards leave #dock-action empty then). */
    .kit-dock-status:has(> .kit-result) {
        min-height: calc(var(--dock-status-h) + var(--dock-gap) + var(--dock-action-h));
    }

    .kit-dock-action {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        min-height: var(--dock-action-h);
    }

    .kit-dock-action > :deep(*) {
        flex: 1 1 0;
        min-height: 48px;
    }

    /* No box of its own: a row input is a block of the dock, a sheet input is positioned above the dock and takes
       no room (no track, no gap), so opening it does not change the dock's height. */
    .kit-dock-input {
        display: contents;
    }

    /* From 1024 px the tried guesses sit in the side panel. */
    @media (min-width: 1024px) {
        .kit-dock-tried {
            display: none;
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .kit-dock {
            transition: none;
        }
    }
}
</style>
