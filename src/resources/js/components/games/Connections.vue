<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useConfirm } from '../../stores/confirm';
import { useGame } from '../../stores/game';
import type { ConnectionsView, RoundBase } from '../../types';
import StatusBox from '../StatusBox.vue';

const props = defineProps<{ round: RoundBase<ConnectionsView> }>();
const emit = defineEmits<{ next: [tab: number] }>();

const LINK = ['#ffd21f', '#ff7a7f', '#6aaeff', '#c792ff', '#ff9f43', '#4dd8e8', '#ff6bd6', '#b8f15a', '#ffffff', '#f5b58c'];

const store = useGame();
const confirm = useConfirm();
const view = computed(() => props.round.view);
const sel = ref<number | null>(null);
const msg = ref('');
const flash = ref<number | null>(null);
const last = ref<number | null>(null);
const wrap = ref<HTMLElement | null>(null);
const paths = ref<{ d: string; col: string; ok: boolean; isNew: boolean; x1: number; y1: number; x2: number; y2: number }[]>([]);
let observer: ResizeObserver | null = null;

const pairCount = computed(() => view.value.left.length);
const selText = computed(() => view.value.left.find((l) => l.id === sel.value)?.text ?? '');

function pickLeft(id: number): void {
    sel.value = sel.value === id ? null : id;
    msg.value = '';
}

async function pickRight(token: string): Promise<void> {
    if (view.value.done || store.busy) return;
    if (sel.value === null) {
        msg.value = 'Pick an item on the left first.';
        return;
    }
    const i = sel.value;
    flash.value = null;
    last.value = null;
    const leftText = selText.value;
    const rightText = view.value.right.find((r) => r.id === token)?.text ?? '';
    sel.value = null;
    const r = await store.act('connections/match', { left_id: i, right_id: token });
    if (!r.ok) {
        msg.value = r.message;
        return;
    }
    const result = view.value.left.find((l) => l.id === i)?.result;
    if (result === 'ok') {
        last.value = i;
        msg.value = 'Right!';
    } else {
        flash.value = i;
        msg.value = `Wrong: ${leftText} doesn’t go with ${rightText}.`;
    }
    if (view.value.done) msg.value = '';
    await nextTick();
    draw();
}

async function finish(): Promise<void> {
    if (await confirm.ask('Finish Connections? Anything not linked counts as missed.', 'Finish')) {
        sel.value = null;
        msg.value = '';
        const r = await store.act('connections/finish');
        if (!r.ok) msg.value = r.message;
    }
}

/** Curved lines from each left item to its right match: solid for links, dashed for misses once the round is over. */
function draw(): void {
    const w = wrap.value;
    if (!w) return;
    const o = w.getBoundingClientRect();
    const out: typeof paths.value = [];
    for (const l of view.value.left) {
        const ok = l.result === 'ok';
        if (!ok && !view.value.done) continue;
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
        out.push({
            d: `M${x1} ${y1}C${mx} ${y1} ${mx} ${y2} ${x2} ${y2}`,
            col: ok ? LINK[l.id % LINK.length] : '#ffffff80',
            ok,
            isNew: ok && last.value === l.id,
            x1,
            y1,
            x2,
            y2,
        });
    }
    paths.value = out;
}

watch(view, () => nextTick(draw));
onMounted(() => {
    draw();
    if (wrap.value) {
        observer = new ResizeObserver(draw);
        observer.observe(wrap.value);
    }
});
onBeforeUnmount(() => observer?.disconnect());

const linkedCount = computed(() => props.round.score / 2);
</script>

<template>
    <StatusBox v-if="view.done" :head="`+${round.score} points`" end>
        <template #buttons>
            <button class="primary" @click="emit('next', 2)">Next: Quickfire</button>
        </template>
        {{ linkedCount }} of {{ pairCount }} linked. Dashed lines show the ones you missed.
    </StatusBox>
    <StatusBox v-else :head="`${view.remaining} left to link`">
        <template #buttons>
            <button :disabled="store.busy" @click="finish">Finish</button>
        </template>
        <template v-if="msg">{{ `${msg} ` }}</template>
        <template v-if="sel === null">Tap any item on the left, then its match on the right.</template>
        <template v-else>Now pick the match for <b>{{ selText }}</b>.</template>
    </StatusBox>

    <div class="brd">
        <p style="margin: 0 0 8px; font: 700 18px 'Barlow Condensed'; text-align: center" data-testid="connections-title">{{ view.title }}</p>
        <div ref="wrap" class="pwrap">
            <div class="pairs">
                <div class="pcol" data-testid="connections-left">
                    <template v-for="l in view.left" :key="l.id">
                        <div
                            v-if="l.result !== null || view.done"
                            class="pi pl"
                            :class="[l.result ?? 'miss', { shake: flash === l.id }]"
                            :data-li="l.id"
                            :data-testid="l.result === 'ok' ? 'connections-linked' : 'connections-missed'"
                            :style="l.result === 'ok' ? { '--c': LINK[l.id % LINK.length] } : undefined"
                        >
                            <i>{{ l.id + 1 }}</i><span>{{ l.text }}</span>
                        </div>
                        <button
                            v-else
                            class="pi pl"
                            :class="{ sel: sel === l.id }"
                            :data-li="l.id"
                            :aria-pressed="sel === l.id"
                            @click="pickLeft(l.id)"
                        >
                            <i>{{ l.id + 1 }}</i><span>{{ l.text }}</span>
                        </button>
                    </template>
                </div>
                <div class="pcol" data-testid="connections-right">
                    <template v-for="r in view.right" :key="r.id">
                        <div v-if="r.linked !== null" class="pi pr ok" :data-ri="r.id" :style="{ '--c': LINK[r.linked % LINK.length] }">
                            <span>{{ r.text }}</span>
                        </div>
                        <button
                            v-else
                            class="pi pr"
                            :class="{ miss: view.done }"
                            :data-ri="r.id"
                            :disabled="view.done"
                            @click="pickRight(r.id)"
                        >
                            <span>{{ r.text }}</span>
                        </button>
                    </template>
                </div>
            </div>
            <svg class="plines" aria-hidden="true">
                <template v-for="(p, k) in paths" :key="k">
                    <path
                        :d="p.d"
                        fill="none"
                        :stroke="p.col"
                        :stroke-width="p.ok ? 4 : 3"
                        stroke-linecap="round"
                        :stroke-dasharray="p.ok ? undefined : '5 5'"
                        :pathLength="p.isNew ? 1 : undefined"
                        :class="{ new: p.isNew }"
                    />
                    <circle :cx="p.x1" :cy="p.y1" r="4" :fill="p.col" />
                    <circle :cx="p.x2" :cy="p.y2" r="4" :fill="p.col" />
                </template>
            </svg>
        </div>
    </div>
</template>
