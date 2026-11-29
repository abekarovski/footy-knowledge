<script setup lang="ts">
import { useId } from 'vue';

// A labelled <input> of the Account page with its error below it (a 422 message of that field). The error is the
// input's description and marks it invalid; the parent clears it on input.

withDefaults(
    defineProps<{
        label: string;
        type?: string;
        autocomplete?: string;
        /** The 422 message of this field, or empty. */
        error?: string;
    }>(),
    { type: 'text', autocomplete: undefined, error: '' },
);

const model = defineModel<string>({ required: true });
const emit = defineEmits<{ input: [] }>();

const id = useId();
const errorId = useId();
</script>

<template>
    <div class="af">
        <label :for="id">{{ label }}</label>
        <input
            :id="id"
            v-model="model"
            class="af-input"
            :type="type"
            :autocomplete="autocomplete"
            :aria-invalid="error ? 'true' : undefined"
            :aria-describedby="error ? errorId : undefined"
            @input="emit('input')"
        />
        <p v-if="error" :id="errorId" class="af-error" data-testid="field-error">{{ error }}</p>
    </div>
</template>

<style scoped>
@layer kit {
    /* The input and error rules repeat those of pages/Login.vue on purpose: identical CSS text gzips to almost nothing
       (budget.spec.ts). */
    label {
        display: block;
        margin: 0 0 6px;
        color: var(--c-mute);
        font: 600 var(--fs-14) / 1.3 var(--font-text);
    }

    .af-input {
        display: block;
        width: 100%;
        min-height: 52px;
        padding: 10px 14px;
        border: 2px solid var(--c-line);
        border-radius: var(--r-tile);
        background: var(--c-night);
        color: var(--c-chalk);
        font: 400 var(--fs-16) / 1.3 var(--font-text);
    }

    .af-input[aria-invalid='true'] {
        border-color: var(--c-red);
    }

    .af-error {
        margin: 6px 0 0;
        color: var(--c-red);
        font-size: var(--fs-14);
        font-weight: 600;
    }
}
</style>
