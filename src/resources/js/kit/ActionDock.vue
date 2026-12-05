<script setup lang="ts">
import { useEventListener, useResizeObserver } from '@vueuse/core';
import { computed, nextTick, onMounted, ref, useTemplateRef, watch } from 'vue';

// The dock under the board, in the flow of the stage's scroller (GameStage's `dock` slot): it is no fixed footer and
// nothing in it lies over the board. Boards place their parts here with <Teleport to="#dock-…" defer>: the status line
// (#dock-status), the main action (#dock-action), the answer input (#dock-input) and, below 1024 px, the tried guesses
// (#dock-tried, a chip row, the dock's last row; from 1024 px they go to the side panel). An empty target takes no
// room.
//
// The status and the action keep their size while a round runs: the status line reserves its height
// (--dock-status-h: StatusLine's padding, heading and two detail lines), the action row --dock-action-h (one
// BaseButton), and a round result plate that takes the place of both fills exactly that box (status, gap, action).
//
// `reserve` is the height the stage keeps free under the board for the dock, in px (GameStage's `reserve`): the dock
// with its bottom margin, but without the keyboard room, the tried row and an answer sheet, so none of those three
// resizes the board; they only make the scroller scroll further. A hidden dock reserves nothing.
//
// The dock follows the visual viewport: when the on-screen keyboard covers the bottom of the layout viewport, the
// dock's bottom padding grows by that much (--dock-lift) and the focused input is scrolled into view above the
// keyboard; the board does not resize. useWindowSize({ type: 'visual' }) of @vueuse/core has no offsetTop and does not
// listen to the visual viewport's scroll, so this listens itself. While the page is pinch-zoomed (scale above 1) the
// dock gets no keyboard room.

const props = withDefaults(
    defineProps<{
        /** Make room under the dock for the on-screen keyboard. */
        followKeyboard?: boolean;
    }>(),
    { followKeyboard: true },
);

const emit = defineEmits<{ reserve: [px: number] }>();

const root = useTemplateRef<HTMLDivElement>('root');
const lift = ref(0);
let reserved: number | null = null;

/** Keeps a focused control of the dock in view after the keyboard, the window or the reserve changed. */
async function reveal(): Promise<void> {
    await nextTick();
    const active = document.activeElement;
    if (active instanceof HTMLElement && root.value?.contains(active)) active.scrollIntoView({ block: 'nearest' });
}

function measure(): void {
    const dock = root.value;
    if (!dock) return;
    let px = 0;
    if (dock.offsetHeight > 0) {
        const style = getComputedStyle(dock);
        const gap = parseFloat(style.rowGap) || 0;
        // The rows the board does not make room for; one that is not displayed takes neither height nor gap.
        let extra = 0;
        for (const part of dock.querySelectorAll<HTMLElement>('#dock-tried, .kit-answer--sheet')) {
            if (part.offsetHeight > 0) extra += part.offsetHeight + gap;
        }
        px = Math.max(0, dock.offsetHeight + (parseFloat(style.marginBottom) || 0) - lift.value - extra);
    }
    if (px === reserved) return;
    reserved = px;
    emit('reserve', px);
    void reveal();
}

function update(): void {
    const vv = window.visualViewport;
    if (!props.followKeyboard || !vv || vv.scale > 1.01) {
        lift.value = 0;
    } else {
        lift.value = Math.max(0, Math.round(window.innerHeight - vv.height - vv.offsetTop));
    }
    // After the render, so the dock's height already holds the new lift.
    void nextTick(measure);
}

useEventListener(() => window.visualViewport, ['resize', 'scroll'], update, { passive: true });
useEventListener(
    window,
    'resize',
    () => {
        update();
        void reveal();
    },
    { passive: true },
);
useResizeObserver(root, measure, { box: 'border-box' });
watch(lift, () => void reveal());
onMounted(update);

const style = computed(() => ({ '--dock-lift': `${lift.value}px` }));
</script>

<template>
    <div ref="root" class="kit-dock" data-testid="dock" :data-lifted="lift > 0 ? 'true' : undefined" :style="style">
        <div id="dock-status" class="kit-dock-status"></div>
        <div id="dock-action" class="kit-dock-action"></div>
        <div id="dock-input" class="kit-dock-input"></div>
        <div id="dock-tried" class="kit-dock-tried"></div>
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
        display: grid;
        align-content: start;
        gap: var(--dock-gap);
        padding: 12px max(16px, env(safe-area-inset-right)) calc(max(12px, env(safe-area-inset-bottom)) + var(--dock-lift, 0px))
            max(16px, env(safe-area-inset-left));
        border-top: 1px solid var(--c-line);
        border-radius: var(--r-card) var(--r-card) 0 0;
        background: var(--c-night-2);
    }

    .kit-dock > :empty {
        display: none;
    }

    /* A focused input scrolls into view above the keyboard, with a little air under it. */
    .kit-dock :deep(input) {
        scroll-margin-bottom: calc(var(--dock-lift, 0px) + 12px);
    }

    /* Tried guesses as one row of 20 px chips, the dock's last row, scrolling sideways rather than wrapping into more
       rows. */
    .kit-dock-tried {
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

    /* No box of its own: the input, a row or a sheet, is a block of the dock. */
    .kit-dock-input {
        display: contents;
    }

    /* From 1024 px the tried guesses sit in the side panel. */
    @media (min-width: 1024px) {
        .kit-dock-tried {
            display: none;
        }
    }
}
</style>
