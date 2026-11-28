<script setup lang="ts">
import { onMounted, ref, useId } from 'vue';
import BaseButton from '../ui/BaseButton.vue';

// The answer input of a board, placed in the dock (<Teleport to="#dock-input" defer>): a real <input> with a visible
// <label>, the submit button and, when `cancellable`, Cancel. Boards pass today's label texts ("Your word", "Your
// guess", "Column A", "Final answer: what links all four?") and button texts ("Lock in", "Guess").
//
// `row` sits in the dock's flow, for an input that stays during the round (Longest Word, Step by Step). `sheet` opens
// above the dock over the bottom of the stage, for an input that opens and closes (Associations): it takes no room
// in the dock, so opening it never moves or resizes the stage. Either way it focuses without scrolling when it opens.

const props = withDefaults(
    defineProps<{
        label: string;
        submitLabel?: string;
        cancelLabel?: string;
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
        cancellable: false,
        variant: 'row',
        busy: false,
        maxlength: undefined,
        autocapitalize: 'off',
        autofocus: true,
        clearOnSubmit: false,
    },
);

const emit = defineEmits<{ submit: [value: string]; cancel: [] }>();

const value = defineModel<string>({ default: '' });
const id = useId();
const input = ref<HTMLInputElement | null>(null);

function focus(): void {
    input.value?.focus({ preventScroll: true });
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
            <BaseButton class="kit-answer-button" type="submit" :busy="busy">{{ submitLabel }}</BaseButton>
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
        min-width: 0;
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

    /* Opens above the dock, over the bottom of the stage, without taking room in the dock. */
    .kit-answer--sheet {
        position: absolute;
        right: 0;
        bottom: 100%;
        left: 0;
        padding: 14px 16px 16px;
        border: 1px solid var(--c-line);
        border-bottom: 0;
        border-radius: var(--r-card) var(--r-card) 0 0;
        background: var(--c-night-2);
        box-shadow: 0 -12px 32px rgb(0 0 0 / 45%);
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
