<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import Tile, { type TileState } from '../../../kit/Tile.vue';
import { useReportSubject } from '../../../kit/report';
import RoundResult from '../../../kit/RoundResult.vue';
import { push } from '../../../composables/toasts';
import { useConfirm } from '../../../stores/confirm';
import { useGame, type TabKey } from '../../../stores/game';
import type { ConnectionsView, RoundBase } from '../../../types';
import BaseButton from '../../../ui/BaseButton.vue';
import RoundClock from '../RoundClock.vue';
import { nextLabel, nextRound } from '../registry';

// The Connections board: two columns of eight (ten in a round from before #86), the left items on the left and their
// matches on the right. Pick an item on the left, then its match on the right (one try per item, 2 points a link). A
// right pick draws a line in the pair's colour from the left item to the right one; a wrong pick shakes the left item
// and marks it missed; when the round ends the lines of the missed pairs are drawn dashed. Only the board is in the
// stage: the result plate, Finish and "Next: …" are teleported into the dock.
//
// Once the round is done the right column is rendered in the left column's order, so every line is horizontal. When the
// round ends while the board is open the right tiles slide to their rows with the lines following, then the missed
// lines draw in; under reduced motion nothing slides and the board fades instead.
//
// The lines are SVG paths measured from the tiles' boxes. A line is revealed by a mask: a rectangle that grows from
// the left edge with transform scaleX only (no stroke-dashoffset). Under reduced motion the line fades in instead.

const props = defineProps<{ round: RoundBase<ConnectionsView> }>();
const emit = defineEmits<{ next: [key: TabKey] }>();

/** The pair colours: a linked pair takes LINK[left id % 10], on the tiles and on the line. None is a red. */
const LINK = ['#ffd21f', '#34d363', '#6aaeff', '#c792ff', '#ff9f43', '#4dd8e8', '#ff6bd6', '#b8f15a', '#ffffff', '#f5b58c'];
const MISSED_LINE = '#ffffff80';
const REDUCED = '(prefers-reduced-motion: reduce)';
/** The longest the slide may take before it is ended without its animation event. */
const SLIDE_GUARD_MS = 1500;

interface Line {
    key: string;
    left: number;
    ok: boolean;
    d: string;
    color: string;
    x1: number;
    y1: number;
    x2: number;
    y2: number;
    /** The line has been added since the board opened and is still drawing in. */
    fresh: boolean;
    mask: string;
}

const store = useGame();
const confirm = useConfirm();
const uid = useId().replace(/[^a-zA-Z0-9_-]/g, '');
const view = computed(() => props.round.view);

useReportSubject(() => ({ round: 'connections', target: 'round', about: 'this round' }));

const sel = ref<number | null>(null);
const wrap = ref<HTMLElement | null>(null);
const lines = ref<Line[]>([]);
/** Keys of the lines still drawing in. */
const fresh = ref(new Set<string>());
/** While the right tiles slide: right token => old row minus new row, for the tiles that change rows. */
const shift = ref<Record<string, number>>({});
const sliding = ref(false);
/** The order changed without a slide (reduced motion): the board fades in. */
const swapped = ref(false);
let frame = 0;
let observer: ResizeObserver | null = null;

const pairCount = computed(() => view.value.left.length);
const linkedCount = computed(() => props.round.score / 2);
const color = (id: number): string => LINK[id % LINK.length];

/** The right column as shown: once the round is done, row n holds the match of row n on the left. */
const rightItems = computed<ConnectionsView['right']>(() => {
    const { done, solution, left, right } = view.value;
    if (!done || !solution) return right;
    const byToken = new Map(right.map((r) => [r.id, r]));
    const rows = left.map((l) => byToken.get(solution[String(l.id)]));
    return rows.every((r) => r !== undefined) && new Set(rows).size === right.length ? (rows as ConnectionsView['right']) : right;
});

function pickLeft(id: number): void {
    sel.value = sel.value === id ? null : id;
}

async function pickRight(token: string): Promise<void> {
    if (view.value.done || store.busy) return;
    if (sel.value === null) {
        push('Pick an item on the left first.', 'info');
        return;
    }
    const i = sel.value;
    const r = await store.act('connections/match', { left_id: i, right_id: token }, `right-${token}`);
    // The player may already have picked the next left item while the server checked this one.
    if (sel.value === i) sel.value = null;
    if (!r.ok) return;
    if (view.value.left.find((l) => l.id === i)?.result === 'ok') fresh.value.add(`ok-${i}`);
    await nextTick();
    draw();
}

async function finish(): Promise<void> {
    if (await confirm.ask('Finish Connections? Anything not linked counts as missed.', 'Finish')) {
        sel.value = null;
        await store.act('connections/finish', {}, 'finish');
    }
}

/** Curved lines from each left item to its right match: solid for links, dashed for misses once the round is over. */
function draw(): void {
    const w = wrap.value;
    if (!w) return;
    const o = w.getBoundingClientRect();
    const out: Line[] = [];
    for (const l of view.value.left) {
        const ok = l.result === 'ok';
        // A missed line appears only once the tiles are in their rows.
        if (!ok && (!view.value.done || sliding.value)) continue;
        const token = ok ? view.value.right.find((r) => r.linked === l.id)?.id : view.value.solution?.[String(l.id)];
        const a = w.querySelector(`[data-li="${l.id}"]`);
        const b = token ? w.querySelector(`[data-ri="${token}"]`) : null;
        if (!a || !b) continue;
        const A = a.getBoundingClientRect();
        const B = b.getBoundingClientRect();
        const x1 = A.right - o.left;
        const y1 = A.top + A.height / 2 - o.top;
        const x2 = B.left - o.left;
        const y2 = B.top + B.height / 2 - o.top;
        const mx = (x1 + x2) / 2;
        const key = `${ok ? 'ok' : 'miss'}-${l.id}`;
        out.push({
            key,
            left: l.id,
            ok,
            d: `M${x1} ${y1}C${mx} ${y1} ${mx} ${y2} ${x2} ${y2}`,
            color: ok ? color(l.id) : MISSED_LINE,
            x1,
            y1,
            x2,
            y2,
            fresh: fresh.value.has(key),
            mask: `cn-${uid}-${key}`,
        });
    }
    lines.value = out;
}

function settle(key: string): void {
    if (fresh.value.delete(key)) draw();
}

function revealMissed(): void {
    for (const l of view.value.left) if (l.result !== 'ok') fresh.value.add(`miss-${l.id}`);
}

/** Redraws the lines every frame while the right tiles slide, so they follow them. */
function track(): void {
    const start = performance.now();
    const step = (): void => {
        if (!sliding.value) return;
        if (performance.now() - start > SLIDE_GUARD_MS) {
            endSlide();
            return;
        }
        draw();
        frame = requestAnimationFrame(step);
    };
    frame = requestAnimationFrame(step);
}

function endSlide(): void {
    if (!sliding.value) return;
    sliding.value = false;
    cancelAnimationFrame(frame);
    shift.value = {};
    revealMissed();
    draw();
}

function onSlideEnd(e: AnimationEvent): void {
    if ((e.target as HTMLElement).classList.contains('cn-item--slide')) endSlide();
}

// When the round ends while the board is open, the right tiles slide to their rows and then the missed lines draw in.
// A board opened on a finished round (a reload, a tab switch) shows the end state at once.
watch(
    () => view.value.done,
    (now, before) => {
        if (!now || before) return;
        if (window.matchMedia(REDUCED).matches) {
            swapped.value = true;
            revealMissed();
            return;
        }
        const moves: Record<string, number> = {};
        view.value.left.forEach((l, row) => {
            const token = view.value.solution?.[String(l.id)];
            const from = view.value.right.findIndex((r) => r.id === token);
            if (token !== undefined && from !== -1 && from !== row) moves[token] = from - row;
        });
        if (Object.keys(moves).length === 0) {
            revealMissed();
            return;
        }
        shift.value = moves;
        sliding.value = true;
        track();
    },
);
watch(view, () => nextTick(draw));
onMounted(() => {
    draw();
    if (wrap.value) {
        observer = new ResizeObserver(draw);
        observer.observe(wrap.value);
    }
});
onBeforeUnmount(() => {
    observer?.disconnect();
    cancelAnimationFrame(frame);
});

function leftState(l: ConnectionsView['left'][number]): TileState {
    if (l.result === 'ok') return 'right';
    if (l.result === 'miss') return view.value.done ? 'missed' : 'wrong';
    if (view.value.done) return 'missed';
    return sel.value === l.id ? 'selected' : 'closed';
}

function rightState(r: ConnectionsView['right'][number]): TileState {
    if (r.linked !== null) return 'right';
    return view.value.done ? 'disabled' : 'closed';
}

/** A linked tile wears its pair's colour. */
function pairStyle(id: number): Record<string, string> {
    const c = color(id);
    return { '--tile-face': c, '--tile-edge': c, '--tile-lip': `color-mix(in srgb, ${c} 50%, #000)` };
}

function rightStyle(r: ConnectionsView['right'][number]): Record<string, string> | undefined {
    const from = shift.value[r.id];
    if (r.linked === null && from === undefined) return undefined;
    return {
        ...(r.linked !== null ? pairStyle(r.linked) : {}),
        ...(from !== undefined ? { '--cn-from': String(from) } : {}),
    };
}

function leftTestId(l: ConnectionsView['left'][number]): string | undefined {
    if (l.result === 'ok') return 'connections-linked';
    return l.result === 'miss' || view.value.done ? 'connections-missed' : undefined;
}
</script>

<template>
    <RoundClock :round="round" path="connections" kit="connections" />
    <div class="cn" :class="{ 'cn--long': pairCount > 8 }" :style="{ '--cn-rows': pairCount }">
        <p class="cn-title t-display" data-testid="connections-title">{{ view.title }}</p>
        <div ref="wrap" class="cn-wrap" :class="{ 'cn-wrap--swap': swapped }">
            <div class="cn-cols">
                <div class="cn-col cn-col--left" data-testid="connections-left">
                    <Tile
                        v-for="l in view.left"
                        :key="l.id"
                        class="cn-item"
                        :state="leftState(l)"
                        :static="l.result !== null || view.done"
                        :toggle="l.result === null && !view.done"
                        right-text="Linked"
                        missed-text="Missed"
                        :data-li="l.id"
                        :data-testid="leftTestId(l)"
                        :style="l.result === 'ok' ? pairStyle(l.id) : undefined"
                        @click="pickLeft(l.id)"
                    >
                        <i class="cn-num" aria-hidden="true">{{ l.id + 1 }}</i><span class="cn-text">{{ l.text }}</span>
                    </Tile>
                </div>
                <div class="cn-col cn-col--right" data-testid="connections-right" @animationend="onSlideEnd" @animationcancel="onSlideEnd">
                    <Tile
                        v-for="r in rightItems"
                        :key="r.id"
                        class="cn-item"
                        :class="{ 'cn-item--slide': shift[r.id] !== undefined }"
                        :state="rightState(r)"
                        :static="r.linked !== null"
                        :pending="store.pending === `right-${r.id}`"
                        right-text="Linked"
                        :data-ri="r.id"
                        :style="rightStyle(r)"
                        @click="pickRight(r.id)"
                    >
                        <span class="cn-text cn-text--right">{{ r.text }}</span>
                    </Tile>
                </div>
            </div>
            <svg class="cn-lines" aria-hidden="true" focusable="false">
                <defs>
                    <mask v-for="p in lines" :id="p.mask" :key="p.key" maskUnits="userSpaceOnUse" x="0" y="0" width="100%" height="100%">
                        <rect
                            class="cn-reveal"
                            :class="{ 'cn-reveal--draw': p.fresh }"
                            :x="p.x1 - 6"
                            y="0"
                            :width="p.x2 - p.x1 + 12"
                            height="100%"
                            fill="#fff"
                            @animationend="settle(p.key)"
                            @animationcancel="settle(p.key)"
                        />
                    </mask>
                </defs>
                <g
                    v-for="p in lines"
                    :key="p.key"
                    class="cn-line-group"
                    :class="{ 'cn-line-group--fade': p.fresh }"
                    :mask="`url(#${p.mask})`"
                    @animationend="settle(p.key)"
                    @animationcancel="settle(p.key)"
                >
                    <path
                        class="cn-line"
                        data-testid="connections-line"
                        :data-kind="p.ok ? 'linked' : 'missed'"
                        :data-left="p.left"
                        :d="p.d"
                        fill="none"
                        :stroke="p.color"
                        :stroke-width="p.ok ? 4 : 3"
                        stroke-linecap="round"
                        :stroke-dasharray="p.ok ? undefined : '5 5'"
                    />
                    <circle :cx="p.x1" :cy="p.y1" r="4" :fill="p.color" />
                    <circle :cx="p.x2" :cy="p.y2" r="4" :fill="p.color" />
                </g>
            </svg>
        </div>
    </div>

    <Teleport v-if="view.done" to="#dock-status" defer>
        <RoundResult :head="`+${round.score} points`" kit="--kit-connections">
            <template v-if="view.timed_out">Time is up. </template>{{ linkedCount }} of {{ pairCount }} linked. Dashed lines show the ones you missed.
            <template #actions>
                <BaseButton block @click="emit('next', nextRound(store.game, 'connections'))">{{ nextLabel(store.game, 'connections') }}</BaseButton>
            </template>
        </RoundResult>
    </Teleport>
    <Teleport v-if="!view.done" to="#dock-action" defer>
        <BaseButton variant="secondary" :disabled="store.busy" :busy="store.pending === 'finish'" @click="finish">Finish</BaseButton>
    </Teleport>
</template>

<style scoped>
@layer game {
    /* The board is as tall as the stage (100cqh of the stage container) and eight rows of at least 48 px share that
       height (lead decision 23: tight gaps first); where they do not fit, the board grows and the stage scrolls (only
       on screens 640 px high or less). */
    .cn {
        --cn-gap: 4px;

        display: flex;
        flex-direction: column;
        gap: 6px;
        min-height: 100cqh;
    }

    .cn-title {
        margin: 0;
        font-size: var(--fs-20);
        text-align: center;
        text-wrap: balance;
    }

    .cn-wrap {
        position: relative;
        display: flex;
        flex: 1 1 auto;
    }

    .cn-cols {
        display: grid;
        flex: 1;
        grid-template-columns: minmax(0, 1fr) clamp(28px, 12cqw, 64px) minmax(0, 1fr);
    }

    .cn-col {
        display: grid;
        grid-template-rows: repeat(var(--cn-rows, 8), minmax(48px, 1fr));
        gap: var(--cn-gap);
    }

    .cn-col--left {
        grid-column: 1;
    }

    .cn-col--right {
        grid-column: 3;
    }

    .cn-item {
        --tile-fs: var(--fs-14);

        min-height: 48px;
    }

    /* A round of ten from before #86 keeps rows of 44 px, so it fits as it did. */
    .cn--long .cn-col {
        grid-template-rows: repeat(var(--cn-rows), minmax(44px, 1fr));
    }

    .cn--long .cn-item {
        min-height: 44px;
    }

    /* Two lines of a name fit a 48 px row. */
    .cn-item :deep(.kit-tile-card) {
        padding: 2px 8px;
    }

    .cn-num {
        display: inline-grid;
        flex: none;
        place-items: center;
        min-width: 20px;
        height: 20px;
        border-radius: 999px;
        background: color-mix(in srgb, currentColor 18%, transparent);
        font: italic 800 12px / 1 var(--font-display);
    }

    .cn-text {
        flex: 1;
        text-align: left;
    }

    .cn-text--right {
        text-align: center;
    }

    /* The lines sit over the columns and never take a tap. */
    .cn-lines {
        position: absolute;
        inset: 0;
        width: 100%;
        height: 100%;
        overflow: visible;
        pointer-events: none;
    }

    /* The mask grows from its left edge: transform only. */
    .cn-reveal {
        transform-box: fill-box;
        transform-origin: 0 50%;
    }

    .cn-reveal--draw {
        animation: connections-draw var(--dur-reveal) var(--ease-out) both;
    }

    @keyframes connections-draw {
        from {
            transform: scaleX(0);
        }
    }

    /* A right tile slides from its old row to its new one: rows are equally high, so a row is a tile and a gap. */
    .cn-item--slide {
        animation: connections-slide var(--dur-show) var(--ease-out);
    }

    @keyframes connections-slide {
        from {
            transform: translateY(calc(var(--cn-from) * (100% + var(--cn-gap))));
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .cn-item--slide {
            animation: none;
        }

        .cn-wrap--swap {
            animation: fx-fade var(--dur-fade) linear both;
        }

        .cn-reveal--draw {
            animation: none;
        }

        .cn-line-group--fade {
            animation: fx-fade var(--dur-fade) linear both;
        }
    }
}
</style>
