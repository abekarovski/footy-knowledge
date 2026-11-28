<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { errorMessage, reportProblem } from '../api';
import { useGame } from '../stores/game';
import type { RoundKey } from '../types';

/** What a report can be about: the target the API files it under, how the form names it, the option's label. */
interface Choice {
    target: string;
    about: string;
    label: string;
}

/**
 * target: what the API files the report under; about: how the form names it ("question 3", "this round");
 * available: false hides the link when there is nothing on screen to report (a form already open stays);
 * choices: with two or more, the form asks which one the report is about (the first is picked) instead of target.
 */
const props = withDefaults(
    defineProps<{ round: RoundKey; target: string; about: string; available?: boolean; choices?: Choice[] }>(),
    { available: true, choices: () => [] },
);

const MAX = 500;
const store = useGame();
const open = ref(false);
const sent = ref(false);
const sending = ref(false);
const note = ref('');
const error = ref('');
/** Fixed when the form opens: the round can move on (the next Quickfire question) while the player types. */
const options = ref<Choice[]>([]);
const picked = ref(0);
const reporting = computed(() => options.value[picked.value] ?? { target: props.target, about: props.about, label: '' });

function onScreen(): Choice[] {
    return props.choices.length > 1 ? props.choices.slice() : [{ target: props.target, about: props.about, label: '' }];
}

// Something new on screen (the next question, the computer's word) can be reported again.
watch(
    () => onScreen().map((c) => c.target).join(' '),
    () => {
        if (!open.value) sent.value = false;
    },
);

function start(): void {
    options.value = onScreen();
    picked.value = 0;
    note.value = '';
    error.value = '';
    sent.value = false;
    open.value = true;
}

async function send(): Promise<void> {
    const text = note.value.trim();
    if (!text || sending.value || !store.game) return;
    sending.value = true;
    error.value = '';
    try {
        await reportProblem(store.game.id, { round: props.round, target: reporting.value.target, note: text });
        open.value = false;
        sent.value = true;
    } catch (e) {
        error.value = errorMessage(e, 'Could not send the report. Try again.');
    } finally {
        sending.value = false;
    }
}
</script>

<template>
    <div class="report">
        <form v-if="open" class="form" @submit.prevent="send">
            <fieldset v-if="options.length > 1" class="pick">
                <legend>What is the report about?</legend>
                <label v-for="(c, i) in options" :key="c.target">
                    <input v-model="picked" type="radio" name="report-target" :value="i" />
                    {{ c.label }}
                </label>
            </fieldset>
            <label for="report-note">What’s wrong with {{ reporting.about }}?</label>
            <textarea id="report-note" v-model="note" rows="3" :maxlength="MAX"></textarea>
            <div class="row">
                <button class="primary" type="submit" :disabled="sending || !note.trim()">Send report</button>
                <button type="button" @click="open = false">Cancel</button>
            </div>
            <p v-if="error" class="err">{{ error }}</p>
        </form>
        <p v-else-if="sent" class="hint" role="status">Thanks, we’ll look into it.</p>
        <p v-else-if="available" class="center"><button class="link" @click="start">Report a problem</button></p>
    </div>
</template>
