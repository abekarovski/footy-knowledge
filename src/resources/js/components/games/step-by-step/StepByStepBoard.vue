<script setup lang="ts">
import { useWindowSize } from '@vueuse/core';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import AnswerSheet from '../../../kit/AnswerSheet.vue';
import { useReportSubject } from '../../../kit/report';
import RoundResult from '../../../kit/RoundResult.vue';
import StatusLine from '../../../kit/StatusLine.vue';
import { useGame, type TabKey } from '../../../stores/game';
import type { RoundBase, StepsView } from '../../../types';
import BaseButton from '../../../ui/BaseButton.vue';
import Chip from '../../../ui/Chip.vue';
import Icon from '../../../ui/Icon.vue';
import NumberRoll from '../../../ui/NumberRoll.vue';
import { nextLabel, nextRound } from '../registry';

// Step by Step: the stage holds the ladder of seven clue cards and the worth counter; everything the player types or
// taps sits in the dock (the status line or the result plate, "Next step" / "Give up", the "Your guess" input). Tried
// guesses are chips in the side panel from 1024 px and in the dock's chip row below. Rules and texts are the old
// board's: one guess per step, 20 points on step 1 down to 8 on step 7, Give up only on the last step.

const props = defineProps<{ round: RoundBase<StepsView> }>();
const emit = defineEmits<{ next: [key: TabKey] }>();

const store = useGame();
const view = computed(() => props.round.view);

useReportSubject(() => ({ round: 'steps', target: 'round', about: 'this round' }));

const { width } = useWindowSize();
const wide = computed(() => width.value >= 1024);

const msg = ref('');
/** The note in `msg` is a wrong guess (the status line then says Wrong), not a refused move. */
const wrongNote = ref(false);
const guess = ref('');
/** The card of the step just opened: it comes in with an animation (not on load or reload). */
const fresh = ref(-1);
const ladder = ref<HTMLElement | null>(null);

const guessing = computed(() => store.pending === 'guess');

async function next(): Promise<void> {
    if (store.pending !== null) return;
    const r = await store.act('steps/next', {}, 'next');
    msg.value = r.ok ? '' : r.message;
    wrongNote.value = false;
    fresh.value = r.ok ? view.value.step - 1 : -1;
}

async function giveUp(): Promise<void> {
    if (store.pending !== null) return;
    const r = await store.act('steps/give-up', {}, 'give-up');
    msg.value = r.ok ? '' : r.message;
    wrongNote.value = false;
}

async function submit(value: string): Promise<void> {
    const text = value.trim().slice(0, 40);
    if (!text || store.pending !== null) return;
    fresh.value = -1;
    const before = view.value.tried.length;
    const r = await store.act('steps/guess', { guess: value }, 'guess');
    if (!r.ok) {
        msg.value = r.message;
        wrongNote.value = false;
        return;
    }
    guess.value = '';
    const v = view.value;
    const wrong = v.tried.length > before && !v.done;
    msg.value = wrong ? `“${v.tried[v.tried.length - 1]}” is wrong.` : '';
    wrongNote.value = wrong;
}

type CardState = 'open' | 'current' | 'locked' | 'right';

function cardState(i: number): CardState {
    const v = view.value;
    if (v.done) return v.win && i === v.step - 1 ? 'right' : 'open';
    if (i === v.step - 1) return 'current';
    return i < v.clues.length ? 'open' : 'locked';
}

/** Brings the card of the current step into view when the board is taller than the room (a short screen): the stage's
 *  scroller, which holds the board and the dock, scrolls. */
async function showCurrent(): Promise<void> {
    await nextTick();
    const scroller = ladder.value?.closest<HTMLElement>('[data-testid="stage-scroll"]');
    const card = ladder.value?.querySelector<HTMLElement>('[data-state="current"], [data-state="right"]');
    if (!scroller || !card) return;
    const c = card.getBoundingClientRect();
    const s = scroller.getBoundingClientRect();
    if (c.bottom > s.bottom) scroller.scrollBy({ top: c.bottom - s.bottom + 8 });
    else if (c.top < s.top) scroller.scrollBy({ top: c.top - s.top - 8 });
}

onMounted(showCurrent);
// Only when a step opens or the round ends (each source compared on its own): after a wrong guess, which changes
// neither, the scroller stays where it is, so the dock under the board, with the "is wrong" line, stays in view.
watch([() => view.value.step, () => view.value.done], showCurrent);

const head = computed(() => (view.value.win ? `+${view.value.points} points` : 'Not solved'));
</script>

<template>
    <div class="steps-board">
        <header v-if="!view.done" class="steps-head">
            <p class="steps-count t-display">Step {{ view.step }} of {{ view.steps }}</p>
            <p class="steps-worth-box">
                <span class="steps-worth-label t-display">Worth now</span>
                <NumberRoll class="steps-worth" data-testid="steps-worth" :value="view.worth" />
            </p>
        </header>

        <ol ref="ladder" class="steps-ladder" data-testid="steps-ladder">
            <template v-for="(points, i) in view.step_points" :key="i">
                <li
                    v-if="i < view.clues.length"
                    class="steps-card"
                    :class="{ 'steps-card--in': i === fresh }"
                    :data-state="cardState(i)"
                    :aria-current="cardState(i) === 'current' ? 'step' : undefined"
                    data-testid="step-card"
                >
                    <b class="steps-points t-number">{{ points }}</b>
                    <span class="steps-clue" data-testid="clue">{{ view.clues[i] }}</span>
                    <Icon v-if="cardState(i) === 'right'" class="steps-mark" name="Check" :size="22" :stroke-width="3" label="Solved here" />
                </li>
                <li v-else class="steps-card" data-state="locked" data-testid="step-card">
                    <b class="steps-points t-number">{{ points }}</b>
                    <span class="steps-clue">Step {{ i + 1 }}</span>
                </li>
            </template>
        </ol>

        <div class="steps-answer" :data-state="view.done ? (view.win ? 'right' : 'wrong') : 'open'">
            <span class="steps-answer-label t-display">The answer</span>
            <span
                v-if="view.done"
                class="steps-answer-value t-display"
                :class="{ 'fx-pop': view.win }"
                data-testid="steps-answer"
                >{{ view.answer }}</span
            >
            <span v-else class="steps-answer-value t-display" aria-hidden="true">?</span>
        </div>
    </div>

    <Teleport to="#dock-status" defer>
        <RoundResult v-if="view.done" :head="head" kit="--kit-steps">
            {{ view.win ? `Solved on step ${view.step}.` : 'No points this round.' }}
            <template #actions>
                <BaseButton @click="emit('next', nextRound(store.game, 'steps'))">{{ nextLabel(store.game, 'steps') }}</BaseButton>
            </template>
        </RoundResult>
        <StatusLine v-else :head="`Step ${view.step} · worth ${view.worth}`" :state="wrongNote ? 'wrong' : 'neutral'">
            {{ msg ? msg + ' ' : '' }}{{ view.guessed_this_step ? 'You’ve guessed on this step. Open the next one.' : 'Guess, or open the next step.' }}
        </StatusLine>
    </Teleport>

    <Teleport to="#dock-action" defer>
        <template v-if="!view.done">
            <BaseButton v-if="view.step < view.steps" :busy="store.pending === 'next'" @click="next">Next step</BaseButton>
            <BaseButton v-else variant="secondary" :busy="store.pending === 'give-up'" @click="giveUp">Give up</BaseButton>
        </template>
    </Teleport>

    <Teleport to="#dock-input" defer>
        <AnswerSheet
            v-if="!view.done && !view.guessed_this_step"
            v-model="guess"
            label="Your guess"
            submit-label="Guess"
            :busy="guessing"
            :autofocus="false"
            @submit="submit"
        />
    </Teleport>

    <Teleport :to="wide ? '#side-tried' : '#dock-tried'" defer>
        <Chip v-for="(t, k) in view.tried" :key="k" variant="wrong" struck data-testid="tried">{{ t }}</Chip>
    </Teleport>
</template>

<style scoped>
@layer game {
    .steps-board {
        display: flex;
        flex-direction: column;
        gap: 6px;
        /* At least the stage's height (the stage's content box is the query container), so the cards share it; taller
           than the stage, the stage's scroller scrolls. */
        min-height: 100cqh;
    }

    .steps-head {
        display: flex;
        flex: none;
        align-items: flex-end;
        justify-content: space-between;
        gap: 12px;
    }

    .steps-count {
        margin: 0;
        color: var(--c-mute);
        font-size: var(--fs-20);
    }

    .steps-worth-box {
        display: flex;
        align-items: flex-end;
        gap: 8px;
        margin: 0;
    }

    .steps-worth-label {
        color: var(--c-mute);
        font-size: var(--fs-16);
    }

    .steps-worth {
        color: var(--kit);
        font-size: var(--fs-40);
    }

    /* Seven cards share the height left by the head and the answer slot. Lead decision 23: tight gaps, and the cards
       go down to 44 px where 48 do not fit; below that the stage's scroller scrolls (only on screens 640 px high or
       less). Each row is as tall as its own clue needs (two lines fit in 44 px, a third makes only that card taller),
       and what is left over is shared out. */
    .steps-ladder {
        display: grid;
        flex: 1 1 auto;
        grid-auto-rows: minmax(44px, auto);
        gap: 4px;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .steps-card {
        --card-edge: var(--c-line);
        --card-face: var(--c-night-2);
        --card-ink: var(--c-chalk);

        display: flex;
        align-items: center;
        gap: 12px;
        padding: 0 12px;
        border: 2px solid var(--card-edge);
        border-radius: var(--r-tile);
        background: var(--card-face);
        color: var(--card-ink);
    }

    .steps-card[data-state='open'] {
        --card-edge: color-mix(in srgb, var(--kit) 45%, var(--c-line));
    }

    .steps-card[data-state='current'] {
        --card-edge: var(--kit);
        --card-face: color-mix(in srgb, var(--kit) 18%, var(--c-night-2));
    }

    .steps-card[data-state='right'] {
        --card-edge: var(--c-turf);
        --card-face: color-mix(in srgb, var(--c-turf) 18%, var(--c-night-2));
    }

    .steps-card[data-state='locked'] {
        --card-ink: var(--c-mute);

        border-style: dashed;
        background: transparent;
    }

    .steps-points {
        flex: none;
        min-width: 2ch;
        color: var(--kit);
        font-size: var(--fs-28);
        text-align: center;
    }

    .steps-card[data-state='locked'] .steps-points {
        color: var(--c-mute);
    }

    .steps-card[data-state='right'] .steps-points {
        color: var(--c-turf);
    }

    .steps-clue {
        font: 600 var(--fs-16) / 1.25 var(--font-text);
        overflow-wrap: anywhere;
    }

    .steps-card[data-state='locked'] .steps-clue {
        font-family: var(--font-display);
        font-style: italic;
        font-weight: 800;
        letter-spacing: 0.02em;
        text-transform: uppercase;
    }

    .steps-mark {
        flex: none;
        margin-left: auto;
        color: var(--c-turf);
    }

    .steps-card--in {
        animation: steps-card-in var(--dur-reveal) var(--ease-out) both;
    }

    @keyframes steps-card-in {
        from {
            opacity: 0;
            transform: perspective(500px) rotateX(-70deg) translateY(-6px);
        }
    }

    /* The answer slot keeps its height from the first frame, so the board never moves when the round ends. */
    .steps-answer {
        --answer-c: var(--c-mute);

        display: flex;
        flex: none;
        align-items: baseline;
        gap: 10px;
        min-height: 44px;
        padding: 4px 12px;
        border: 2px dashed var(--c-line);
        border-radius: var(--r-tile);
    }

    .steps-answer[data-state='right'] {
        --answer-c: var(--c-turf);

        border: 2px solid var(--c-turf);
    }

    .steps-answer[data-state='wrong'] {
        --answer-c: var(--c-red);

        border: 2px solid var(--c-red);
    }

    .steps-answer-label {
        flex: none;
        color: var(--c-mute);
        font-size: var(--fs-14);
    }

    .steps-answer-value {
        color: var(--answer-c);
        font-size: var(--fs-28);
        overflow-wrap: anywhere;
    }

    /* A stage too low for the head, seven 44 px cards and the answer slot at the gaps above (428 px: a battle's taller
       HUD on a phone 844 px high): the gaps close up. */
    @container stage (max-height: 427.98px) {
        .steps-board {
            gap: 4px;
        }

        .steps-ladder {
            gap: 3px;
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .steps-card--in {
            animation: fx-fade var(--dur-fade) linear both;
        }
    }
}
</style>
