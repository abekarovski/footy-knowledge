<script lang="ts">
/** The latin-ext faces the board sets pack texts in: the options, the question and the dock's answer. */
const LATIN_EXT_FACES = ['italic 800 1em "Barlow Condensed"', '600 1em Barlow', '400 1em Barlow'];

// Asked for as soon as the board's code arrives (Play fetches it ahead of the round): a face fetched only when a later
// question first needs a letter such as š comes in after that question shows and moves its text. A failed load is left
// to the CSS, which asks again when the letter shows.
for (const face of LATIN_EXT_FACES) void document.fonts.load(face, 'š').catch(() => undefined);
</script>

<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue';
import { useReportSubject } from '../../../kit/report';
import RoundResult from '../../../kit/RoundResult.vue';
import StatusLine from '../../../kit/StatusLine.vue';
import Tile, { type TileState } from '../../../kit/Tile.vue';
import BaseButton from '../../../ui/BaseButton.vue';
import Icon from '../../../ui/Icon.vue';
import { useGame, type TabKey } from '../../../stores/game';
import type { QuickfireView, RoundBase } from '../../../types';
import { nextLabel, nextRound } from '../registry';
import Glyph from './Glyph.vue';

// The Quickfire board: ten dots, the question card with four stacked options, and the answer pause shown as a
// draining bar on the card's lower edge. The status line, the Skip button and the round result live in the dock
// (teleported to #dock-status and #dock-action by the match shell's ActionDock). Rules, texts and timing are the
// original's: right +10, wrong -5, skipping 0; the answer stays up for PAUSE_MS, then the next question.

const props = defineProps<{ round: RoundBase<QuickfireView> }>();
const emit = defineEmits<{ next: [key: TabKey] }>();

const RIGHT = 10;
const WRONG = -5;
/** How long the answer shows before the next question (the original's pause; also the drain bar's duration). */
const PAUSE_MS = 2200;

const store = useGame();
const view = computed(() => props.round.view);
/** The question just answered, shown with its answer for PAUSE_MS (the server has already moved on). */
const showing = ref<number | null>(null);
const msg = ref('');
let timer: number | undefined;

const shown = computed(() => {
    const v = view.value;
    if (showing.value !== null) {
        const a = v.answers[showing.value];
        return { i: showing.value, question: a.question, options: a.options, chosen: a.chosen, correct: a.correct, revealed: true };
    }
    if (v.done || v.question === null || v.options === null) return null;
    return { i: v.index, question: v.question, options: v.options, chosen: null, correct: -1, revealed: false };
});

// A report is about the question on screen (its answer while it shows). Once the round is done (the last answer's
// pause over, a reload, a finished game) the form asks which question, one choice per answered question (answers[i]
// is question i + 1), the first picked. Only texts already in the view; nothing before it is revealed.
useReportSubject(() => {
    const v = view.value;
    const s = shown.value;
    const n = s ? s.i + 1 : v.count;
    const choices =
        !s && v.done
            ? v.answers.map((a, i) => ({ target: `q:${i + 1}`, about: `question ${i + 1}`, label: `Question ${i + 1}: ${a.question}` }))
            : [];
    return { round: 'quickfire', target: `q:${n}`, about: `question ${n}`, available: s !== null || v.done, choices };
});

type DotState = 'right' | 'wrong' | 'skipped' | 'empty';

/** One dot per question: what was answered so far, the rest empty. */
const dots = computed<DotState[]>(() =>
    Array.from({ length: view.value.count }, (_, i) => {
        const a = view.value.answers[i];
        if (!a) return 'empty';
        if (a.chosen === null) return 'skipped';
        return a.chosen === a.correct ? 'right' : 'wrong';
    }),
);

async function answer(option: number | null): Promise<void> {
    // A repeat tap while a request runs or the answer shows is ignored here; nothing is switched off for it.
    if (showing.value !== null || store.busy) return;
    const i = view.value.index;
    const r = await store.act('quickfire/answer', { index: i, option }, option === null ? 'skip' : `option-${option}`);
    if (!r.ok) {
        msg.value = r.message;
        return;
    }
    msg.value = '';
    showing.value = i;
    window.clearTimeout(timer);
    timer = window.setTimeout(() => (showing.value = null), PAUSE_MS);
}

onBeforeUnmount(() => window.clearTimeout(timer));

function optionState(j: number): TileState {
    const s = shown.value;
    if (!s || !s.revealed) return 'closed';
    if (j === s.correct) return 'right';
    if (j === s.chosen) return 'wrong';
    return 'disabled';
}

const head = computed(() => {
    const s = shown.value;
    if (!s) return '';
    if (!s.revealed) return `Question ${s.i + 1} of ${view.value.count}`;
    if (s.chosen === s.correct) return `Right, +${RIGHT}`;
    return s.chosen === null ? 'Skipped' : `Wrong, ${WRONG}`;
});

const state = computed<'neutral' | 'right' | 'wrong'>(() => {
    const s = shown.value;
    if (!s || !s.revealed || s.chosen === null) return 'neutral';
    return s.chosen === s.correct ? 'right' : 'wrong';
});
</script>

<template>
    <div class="qf-board">
        <ol class="qf-dots" aria-label="Questions">
            <li
                v-for="(d, n) in dots"
                :key="n"
                class="qf-dot"
                data-testid="quickfire-dot"
                :data-state="d"
                :aria-current="shown && shown.i === n ? 'step' : undefined"
            >
                <Icon v-if="d === 'right'" name="Check" :size="12" :stroke-width="3.5" />
                <Icon v-else-if="d === 'wrong'" name="X" :size="12" :stroke-width="3.5" />
                <span class="sr-only">Question {{ n + 1 }}: {{ d === 'empty' ? 'not answered' : d }}</span>
            </li>
        </ol>

        <template v-if="shown">
            <div class="qf-card" data-testid="question">
                <small class="qf-number t-display" data-testid="question-number">Question {{ shown.i + 1 }} of {{ view.count }}</small>
                <span class="qf-text" data-testid="question-text">{{ shown.question }}</span>
                <span class="qf-track" aria-hidden="true">
                    <span
                        v-if="shown.revealed"
                        :key="`bar-${shown.i}`"
                        class="qf-drain"
                        data-testid="quickfire-drain"
                        :style="{ animationDuration: `${PAUSE_MS}ms` }"
                    ></span>
                </span>
            </div>
            <div class="qf-options" data-testid="options" role="group" aria-label="Answers">
                <Tile
                    v-for="(o, j) in shown.options"
                    :key="`${shown.i}-${j}`"
                    class="qf-option"
                    :state="optionState(j)"
                    :pending="store.pending === `option-${j}`"
                    @click="answer(j)"
                >
                    {{ o }}
                </Tile>
            </div>
        </template>
        <div v-else class="qf-over" aria-hidden="true">
            <Glyph :size="72" />
        </div>
    </div>

    <Teleport to="#dock-status" defer>
        <RoundResult v-if="!shown" :head="`${round.score} points`" kit="--kit-quickfire">
            {{ view.right }} of {{ view.count }} right.
            <template #actions>
                <BaseButton @click="emit('next', nextRound(store.game, 'quickfire'))">{{ nextLabel(store.game, 'quickfire') }}</BaseButton>
            </template>
        </RoundResult>
        <StatusLine v-else class="qf-status" :head="head" :state="state">
            <template v-if="shown.revealed">
                The answer is <b>{{ shown.options[shown.correct] }}</b
                >. {{ shown.i < view.count - 1 ? 'Next question coming up…' : 'That was the last one…' }}
            </template>
            <template v-else>{{ msg ? msg + ' ' : '' }}Pick an answer, or skip if you don’t know.</template>
        </StatusLine>
    </Teleport>
    <Teleport to="#dock-action" defer>
        <!-- Kept (disabled) while the answer shows, so the dock keeps its height until the next question. -->
        <BaseButton v-if="shown" variant="secondary" :disabled="shown.revealed" :busy="store.pending === 'skip'" @click="answer(null)">Skip</BaseButton>
    </Teleport>
</template>

<style scoped>
@layer game {
    .qf-board {
        display: flex;
        flex-direction: column;
        gap: clamp(6px, 2cqh, 12px);
        width: 100%;
        /* The stage is a size container: fill its height, and grow past it (the stage's scroller scrolls) when it is
           short. */
        min-height: 100cqh;
    }

    /* Ten dots across the board; empty, right, wrong and skipped each have their own mark besides the colour. */
    .qf-dots {
        display: flex;
        flex: none;
        gap: 4px;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .qf-dot {
        display: grid;
        flex: 1 1 0;
        place-items: center;
        max-width: 32px;
        aspect-ratio: 1;
        border: 2px solid var(--c-line);
        border-radius: 50%;
        background: var(--c-night-2);
        color: var(--c-night);
    }

    .qf-dot[aria-current='step'] {
        border-color: var(--kit);
    }

    .qf-dot[data-state='right'] {
        border-color: var(--c-turf);
        background: var(--c-turf);
    }

    .qf-dot[data-state='wrong'] {
        border-color: var(--c-red);
        background: var(--c-red);
    }

    /* Skipped: a dash, not an empty ring. */
    .qf-dot[data-state='skipped'] {
        border-color: var(--c-mute);
        background: var(--c-mute);
    }

    .qf-dot[data-state='skipped']::after {
        content: '';
        width: 50%;
        height: 3px;
        border-radius: 2px;
        background: var(--c-night);
    }

    /* The question: a chalk card on a kit-coloured lip, the drain bar along its lower edge. */
    .qf-card {
        position: relative;
        display: grid;
        flex: none;
        gap: 2px;
        padding: 10px 14px 14px;
        border-radius: var(--r-card);
        overflow: hidden;
        background: var(--c-chalk);
        box-shadow: 0 4px 0 color-mix(in srgb, var(--kit) 70%, #000);
        color: var(--c-night);
    }

    .qf-number {
        display: block;
        color: color-mix(in srgb, var(--c-night) 65%, var(--c-chalk));
        font-size: var(--fs-14);
    }

    /* Four lines reserved: the longest pack questions take four on a phone (e2e/layout.spec.ts asks them), so the card,
       and the options under it, keep their place from one question to the next. */
    .qf-text {
        min-height: calc(4 * 1.2em);
        font-size: clamp(var(--fs-16), 5cqw, var(--fs-22));
        font-weight: 600;
        line-height: 1.2;
        overflow-wrap: anywhere;
    }

    .qf-track {
        position: absolute;
        right: 0;
        bottom: 0;
        left: 0;
        height: 6px;
        background: color-mix(in srgb, var(--c-night) 14%, var(--c-chalk));
    }

    /* The answer pause as a bar that empties over PAUSE_MS: scaleX only, from the left edge. */
    .qf-drain {
        display: block;
        width: 100%;
        height: 100%;
        background: var(--kit);
        transform-origin: 0 50%;
        animation: qf-drain 2200ms linear forwards;
    }

    @keyframes qf-drain {
        to {
            transform: scaleX(0);
        }
    }

    /* The options share the height left under the card. No min-height: 0 here: the block is never lower than its four
       48 px tiles, so on a short screen the board grows with them instead of letting them spill out under the dock. */
    .qf-options {
        display: flex;
        flex: 1 1 0;
        flex-direction: column;
        gap: clamp(6px, 1.6cqh, 10px);
    }

    .qf-option {
        --tile-fs: var(--fs-20);

        flex: 1 1 0;
        min-height: 48px;
        max-height: 84px;
    }

    .qf-over {
        display: grid;
        flex: 1;
        place-items: center;
        color: var(--kit);
    }

    /* On a wide board (a tablet, the match at 1280 px) three lines hold every question. */
    @container board (min-width: 552px) {
        .qf-text {
            min-height: calc(3 * 1.2em);
        }
    }

    /* A board under 320 px (the match at 1024 px, between the rail and the side panel): four lines at 14 px. */
    @container board (max-width: 319.98px) {
        .qf-text {
            font-size: var(--fs-14);
        }
    }

    /* A short and narrow stage (a 360x640 phone): an option of two lines still fits its 48 px tile. */
    @container stage (max-height: 479.98px) and (max-width: 479.98px) {
        .qf-option {
            --tile-fs: var(--fs-16);
        }

        .qf-option :deep(.kit-tile-card) {
            padding-block: 2px;
        }
    }

    /* Shorter still: smaller dots, card padding and question text make room for the four lines. */
    @container stage (max-height: 429.98px) {
        .qf-board {
            gap: 6px;
        }

        .qf-dot {
            max-width: 16px;
        }

        .qf-card {
            gap: 0;
            padding: 6px 14px 8px;
        }

        .qf-text {
            font-size: var(--fs-14);
        }
    }

    @container stage (max-height: 429.98px) and (min-width: 480px) {
        .qf-text {
            font-size: var(--fs-16);
        }
    }

    /* The narrowest docks (a phone under 360 px, the match from 1024 px up to 1048 px): the longest answers stay within
       the status line's two reserved lines, so the dock keeps its height. */
    @media (max-width: 359.98px), (min-width: 1024px) and (max-width: 1047.98px) {
        .qf-status :deep(.kit-status-detail) {
            font-size: var(--fs-12);
        }
    }
}
</style>
