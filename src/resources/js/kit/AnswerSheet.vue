<script setup lang="ts">
import { onMounted, ref, useId } from 'vue';
import BaseButton from '../ui/BaseButton.vue';

// The answer input of a board, placed in the dock (<Teleport to="#dock-input" defer>): a real <input> with a visible
// <label>, the submit button and, when `cancellable`, Cancel. Boards pass today's label texts ("Your word", "Your
// guess", "Column A", "Final answer: what links all four?") and button texts ("Lock", "Guess"). With `checkLabel`
// (Longest Word) a Check button sits directly before the submit button; it emits `check` and changes nothing else.
//
// `row` sits in the dock's flow, for an input that stays during the round (Longest Word, Step by Step). `sheet` is a
// card in the dock's flow, for an input that opens and closes (Associations): the dock does not reserve room for it
// under the board, so opening it never resizes the board; the stage's scroller grows by it. Either way focusing
// (`autofocus` when it opens, `focus()`) scrolls no further than needed to bring the input into view.

const props = withDefaults(
    defineProps<{
        label: string;
        submitLabel?: string;
        cancelLabel?: string;
        /** The text of the Check button before the submit button; none, no button. */
        checkLabel?: string;
        /** The Check button shows a spinner and ignores clicks. */
        checking?: boolean;
        checkDisabled?: boolean;
        /** Show the Cancel button. */
        cancellable?: boolean;
        variant?: 'row' | 'sheet';
        /** The submit button shows a spinner and ignores clicks. */
        busy?: boolean;
        maxlength?: number;
        autocapitalize?: 'off' | 'none' | 'on' | 'sentences' | 'words' | 'characters';
        /** Focus the input when the sheet opens. */
        autofocus?: boolean;
        /** Empty the input after a submit. */
        clearOnSubmit?: boolean;
    }>(),
    {
        submitLabel: 'Guess',
        cancelLabel: 'Cancel',
        checkLabel: undefined,
        checking: false,
        checkDisabled: false,
        cancellable: false,
        variant: 'row',
        busy: false,
        maxlength: undefined,
        autocapitalize: 'off',
        autofocus: true,
        clearOnSubmit: false,
    },
);

const emit = defineEmits<{ submit: [value: string]; check: [value: string]; cancel: [] }>();

const value = defineModel<string>({ default: '' });
const id = useId();
const input = ref<HTMLInputElement | null>(null);

function focus(): void {
    input.value?.focus({ preventScroll: true });
    input.value?.scrollIntoView({ block: 'nearest' });
}

function submit(): void {
    if (props.busy) return;
    emit('submit', value.value);
    if (props.clearOnSubmit) value.value = '';
}

function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape' && props.cancellable) {
        event.preventDefault();
        emit('cancel');
    }
}

onMounted(() => {
    if (props.autofocus) focus();
});

defineExpose({ focus });
</script>

<template>
    <form class="kit-answer" :class="`kit-answer--${variant}`" novalidate @submit.prevent="submit" @keydown="onKeydown">
        <label class="kit-answer-label t-display" :for="id">{{ label }}</label>
        <div class="kit-answer-row">
            <input
                :id="id"
                ref="input"
                v-model="value"
                class="kit-answer-input"
                type="text"
                autocomplete="off"
                autocorrect="off"
                :autocapitalize="autocapitalize"
                spellcheck="false"
                enterkeyhint="go"
                :maxlength="maxlength"
            />
            <BaseButton
                v-if="checkLabel"
                class="kit-answer-button"
                variant="secondary"
                size="sm"
                :busy="checking"
                :disabled="checkDisabled"
                @click="emit('check', value)"
            >
                {{ checkLabel }}
            </BaseButton>
            <BaseButton class="kit-answer-button" type="submit" :size="checkLabel ? 'sm' : 'md'" :busy="busy">{{ submitLabel }}</BaseButton>
            <BaseButton v-if="cancellable" class="kit-answer-button" variant="ghost" @click="emit('cancel')">{{ cancelLabel }}</BaseButton>
        </div>
    </form>
</template>

<style scoped>
@layer kit {
    .kit-answer {
        display: grid;
        gap: 6px;
        margin: 0;
    }

    .kit-answer-label {
        font-size: var(--fs-14);
        color: var(--c-mute);
    }

    .kit-answer-row {
        display: flex;
        align-items: stretch;
        gap: 8px;
    }

    .kit-answer-button {
        flex: none;
        white-space: nowrap;
    }

    .kit-answer-input {
        flex: 1 1 auto;
        min-height: 52px;
        margin: 0;
        padding: 0 14px;
        border: 2px solid var(--c-line);
        border-radius: var(--r-tile);
        background: var(--c-night);
        color: var(--c-chalk);
        /* 16 px at least, so iOS does not zoom in on focus. */
        font: 600 var(--fs-20) / 1.2 var(--font-text);
    }

    .kit-answer-input:focus {
        border-color: var(--kit, var(--c-floodlight));
    }

    /* A card of its own in the dock's flow, popping in when it opens. */
    .kit-answer--sheet {
        padding: 14px 16px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
        animation: kit-answer-in var(--dur-move) var(--ease-spring) both;
    }

    @keyframes kit-answer-in {
        from {
            opacity: 0;
            transform: translateY(16px);
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .kit-answer--sheet {
            animation: fx-fade var(--dur-fade) linear both;
        }
    }
}
</style>
