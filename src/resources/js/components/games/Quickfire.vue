<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue';
import { useGame } from '../../stores/game';
import type { QuickfireView, RoundBase } from '../../types';
import ReportProblem from '../ReportProblem.vue';
import StatusBox from '../StatusBox.vue';

const props = defineProps<{ round: RoundBase<QuickfireView> }>();
const emit = defineEmits<{ next: [tab: number] }>();

const RIGHT = 10;
const WRONG = -5;
const PAUSE_MS = 2200;

const store = useGame();
const view = computed(() => props.round.view);
/** The question just answered, shown with its answer for 2.2 s (the server has already moved on). */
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

async function answer(option: number | null): Promise<void> {
    if (showing.value !== null || store.busy) return;
    const i = view.value.index;
    const r = await store.act('quickfire/answer', { index: i, option });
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

function optionClass(j: number): string[] {
    const s = shown.value;
    if (!s || !s.revealed) return [];
    const cls = [j === s.correct ? 'right' : j === s.chosen ? 'wrong' : 'faded'];
    if (j === s.chosen) cls.push(j === s.correct ? 'pop' : 'shake');
    return cls;
}

const head = computed(() => {
    const s = shown.value;
    if (!s) return '';
    if (!s.revealed) return `Question ${s.i + 1} of ${view.value.count}`;
    if (s.chosen === s.correct) return `Right, +${RIGHT}`;
    return s.chosen === null ? 'Skipped' : `Wrong, ${WRONG}`;
});

/** The question on screen, numbered from 1 (the round's q:<n>). */
const reportNumber = computed(() => (shown.value ? shown.value.i + 1 : view.value.count));
</script>

<template>
    <StatusBox v-if="!shown" :head="`${round.score} points`" end>
        <template #buttons>
            <button class="primary" @click="emit('next', 3)">Next: Step by Step</button>
        </template>
        {{ view.right }} of {{ view.count }} right.
    </StatusBox>
    <template v-else>
        <StatusBox :head="head">
            <template v-if="!shown.revealed" #buttons>
                <button :disabled="store.busy" @click="answer(null)">Skip</button>
            </template>
            <template v-if="shown.revealed">
                The answer is <b>{{ shown.options[shown.correct] }}</b>.
                {{ shown.i < view.count - 1 ? 'Next question coming up…' : 'That was the last one…' }}
            </template>
            <template v-else>{{ msg ? msg + ' ' : '' }}Pick an answer, or skip if you don’t know.</template>
        </StatusBox>
        <div class="brd">
            <div class="qbox">
                <small>Question {{ shown.i + 1 }} of {{ view.count }}</small>{{ shown.question }}
            </div>
            <div class="opts">
                <button
                    v-for="(o, j) in shown.options"
                    :key="`${shown.i}-${j}`"
                    class="op"
                    :class="optionClass(j)"
                    :disabled="shown.revealed || store.busy"
                    @click="answer(j)"
                >
                    {{ o }}
                </button>
            </div>
            <div v-if="shown.revealed" :key="`bar-${shown.i}`" class="kzbar"><span></span></div>
        </div>
    </template>
    <ReportProblem round="quickfire" :target="`q:${reportNumber}`" :about="`question ${reportNumber}`" :available="shown !== null" />
</template>
