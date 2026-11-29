<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { errorMessage, reportProblem } from '../api';
import { push } from '../composables/toasts';
import type { ReportChoice, ReportSubject } from '../kit/report';
import { useGame } from '../stores/game';
import BaseButton from '../ui/BaseButton.vue';
import Sheet from '../ui/Sheet.vue';

// The "Report a problem" form, in a sheet over the match (the HUD button of layouts/MatchShell opens it; the board on
// screen gives the subject, kit/report.ts). What it is about is fixed when it opens: the round can move on (the next
// Quickfire question) while the player types. With two choices (both Longest Word words) it asks which one, the first
// picked. A sent report closes the sheet and says thanks in a toast (a polite live region); a refused one keeps the
// sheet open and says why in an error toast.

const props = defineProps<{ open: boolean; subject: ReportSubject }>();
const emit = defineEmits<{ close: [] }>();

const MAX = 500;
const store = useGame();
const sending = ref(false);
const note = ref('');
const options = ref<ReportChoice[]>([]);
const picked = ref(0);
const reporting = computed(() => options.value[picked.value]);

watch(
    () => props.open,
    (open) => {
        if (!open) return;
        const s = props.subject;
        options.value = s.choices && s.choices.length > 1 ? s.choices.slice() : [{ target: s.target, about: s.about, label: '' }];
        picked.value = 0;
        note.value = '';
    },
    { immediate: true },
);

async function send(): Promise<void> {
    const text = note.value.trim();
    if (!text || sending.value || !store.game || !reporting.value) return;
    sending.value = true;
    try {
        await reportProblem(store.game.id, { round: props.subject.round, target: reporting.value.target, note: text });
        emit('close');
        push('Thanks, we’ll look into it.', 'success');
    } catch (e) {
        push(errorMessage(e, 'Could not send the report. Try again.'), 'error');
    } finally {
        sending.value = false;
    }
}
</script>

<template>
    <Sheet :open="open" title="Report a problem" @close="emit('close')">
        <form id="report-form" class="rp" novalidate @submit.prevent="send">
            <div v-if="options.length > 1" class="rp" role="radiogroup" aria-labelledby="report-about">
                <span id="report-about" class="t-display">What is the report about?</span>
                <label v-for="(c, i) in options" :key="c.target" class="rp-choice">
                    <input v-model="picked" type="radio" name="report-target" :value="i" />
                    {{ c.label }}
                </label>
            </div>
            <label class="t-display" for="report-note">What’s wrong with {{ reporting?.about }}?</label>
            <textarea id="report-note" v-model="note" class="rp-note" rows="3" :maxlength="MAX" data-autofocus></textarea>
        </form>
        <template #actions>
            <BaseButton type="submit" form="report-form" :busy="sending" :disabled="!note.trim()">Send report</BaseButton>
            <BaseButton variant="ghost" @click="emit('close')">Cancel</BaseButton>
        </template>
    </Sheet>
</template>

<style scoped>
@layer kit {
    .rp {
        display: grid;
        gap: 6px;
        accent-color: var(--c-floodlight);
    }

    .rp-choice {
        display: flex;
        align-items: center;
        gap: 6px;
        min-height: 44px;
    }

    .rp-note {
        padding: 10px 14px;
        border: 2px solid var(--c-line);
        border-radius: var(--r-tile);
        background: var(--c-night);
        resize: vertical;
    }
}
</style>
