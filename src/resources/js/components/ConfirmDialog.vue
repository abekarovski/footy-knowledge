<script setup lang="ts">
import { useConfirm } from '../stores/confirm';
import BaseButton from '../ui/BaseButton.vue';
import Sheet from '../ui/Sheet.vue';

// The one confirm dialog of the app (stores/confirm.ts): a bottom sheet on phones, a centred dialog from 768 px
// (ui/Sheet.vue). The question is the dialog's accessible name; the visible copy of it is hidden from assistive tech
// so it is not read twice. The confirm button has the focus on open; Escape, the backdrop and Cancel answer no.

const confirm = useConfirm();
</script>

<template>
    <Sheet :open="confirm.open" :title="confirm.text" hide-title :closable="false" @close="confirm.answer(false)">
        <p class="confirm-question" aria-hidden="true">{{ confirm.text }}</p>
        <template #actions>
            <BaseButton data-autofocus @click="confirm.answer(true)">{{ confirm.okLabel }}</BaseButton>
            <BaseButton variant="secondary" @click="confirm.answer(false)">Cancel</BaseButton>
        </template>
    </Sheet>
</template>

<style scoped>
@layer kit {
    .confirm-question {
        margin: 0;
        font: 600 var(--fs-20) / 1.3 var(--font-text);
        overflow-wrap: anywhere;
    }
}
</style>
