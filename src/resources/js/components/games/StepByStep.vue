<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { useGame } from '../../stores/game';
import type { RoundBase, StepsView } from '../../types';
import ReportProblem from '../ReportProblem.vue';
import StatusBox from '../StatusBox.vue';

const props = defineProps<{ round: RoundBase<StepsView> }>();
const emit = defineEmits<{ next: [tab: number] }>();

const store = useGame();
const view = computed(() => props.round.view);
const msg = ref('');
const guess = ref('');
const flashStep = ref(false);
const inputEl = ref<HTMLInputElement | null>(null);

async function next(): Promise<void> {
    const r = await store.act('steps/next');
    msg.value = r.ok ? '' : r.message;
    flashStep.value = r.ok;
}

async function giveUp(): Promise<void> {
    const r = await store.act('steps/give-up');
    msg.value = r.ok ? '' : r.message;
}

async function submit(): Promise<void> {
    const text = guess.value.trim().slice(0, 40);
    if (!text || store.busy) return;
    flashStep.value = false;
    const before = view.value.tried.length;
    const r = await store.act('steps/guess', { guess: guess.value });
    if (!r.ok) {
        msg.value = r.message;
        await nextTick();
        inputEl.value?.focus();
        return;
    }
    guess.value = '';
    const v = view.value;
    msg.value = v.tried.length > before && !v.done ? `“${v.tried[v.tried.length - 1]}” is wrong.` : '';
}
</script>

<template>
    <StatusBox v-if="view.done" :head="view.win ? `+${view.points} points` : 'Not solved'" end>
        <template #buttons>
            <button class="primary" @click="emit('next', 4)">Next: Associations</button>
        </template>
        {{ view.win ? `Solved on step ${view.step}.` : 'No points this round.' }}
    </StatusBox>
    <StatusBox v-else :head="`Step ${view.step} · worth ${view.worth}`">
        <template #buttons>
            <button v-if="view.step < view.steps" :disabled="store.busy" @click="next">Next step</button>
            <button v-else :disabled="store.busy" @click="giveUp">Give up</button>
        </template>
        {{ msg ? msg + ' ' : '' }}{{ view.guessed_this_step ? 'You’ve guessed on this step. Open the next one.' : 'Guess, or open the next step.' }}
    </StatusBox>

    <div class="brd">
        <ol class="steps">
            <template v-for="(points, i) in view.step_points" :key="i">
                <li v-if="i < view.clues.length" :class="{ flip: flashStep && i === view.step - 1 }">
                    <b>{{ points }}</b><span>{{ view.clues[i] }}</span>
                </li>
                <li v-else class="lock">
                    <b>{{ points }}</b><span>Step {{ i + 1 }}</span>
                </li>
            </template>
        </ol>
        <div v-if="view.done" class="sol-k" :class="view.win ? ['ok', 'pop'] : ['miss']">{{ view.answer }}</div>
        <div v-else-if="view.guessed_this_step" class="sol-k">?</div>
        <form v-else class="form" @submit.prevent="submit">
            <label for="kpin">Your guess</label>
            <div class="row">
                <input id="kpin" ref="inputEl" v-model="guess" autocomplete="off" autocorrect="off" spellcheck="false" enterkeyhint="go" />
                <button class="primary" type="submit" :disabled="store.busy">Guess</button>
            </div>
        </form>
    </div>
    <ul v-if="view.tried.length" class="tried">
        <li v-for="(t, k) in view.tried" :key="k"><s>{{ t }}</s></li>
    </ul>
    <ReportProblem round="steps" target="round" about="this round" />
</template>
