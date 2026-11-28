<script setup lang="ts">
import { nextTick, ref, watch } from 'vue';
import { useConfirm } from '../stores/confirm';

const confirm = useConfirm();
const yes = ref<HTMLButtonElement | null>(null);

watch(
    () => confirm.open,
    async (open) => {
        if (open) {
            await nextTick();
            yes.value?.focus();
        }
    },
);

function onKey(e: KeyboardEvent): void {
    if (e.key === 'Escape') confirm.answer(false);
}
</script>

<template>
    <div class="dlg" :class="{ open: confirm.open }" role="dialog" aria-modal="true" @keydown="onKey">
        <div>
            <p>{{ confirm.text }}</p>
            <div style="display: flex; gap: 8px">
                <button ref="yes" class="primary" @click="confirm.answer(true)">{{ confirm.okLabel }}</button>
                <button @click="confirm.answer(false)">Cancel</button>
            </div>
        </div>
    </div>
</template>
