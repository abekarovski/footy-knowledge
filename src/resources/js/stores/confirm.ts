import { defineStore } from 'pinia';
import { ref } from 'vue';

/** The one confirm dialog (ConfirmDialog.vue): ask() resolves true on the confirm button, false on Cancel. */
export const useConfirm = defineStore('confirm', () => {
    const open = ref(false);
    const text = ref('');
    const okLabel = ref('');
    let resolver: ((ok: boolean) => void) | null = null;

    function ask(question: string, ok: string): Promise<boolean> {
        resolver?.(false);
        text.value = question;
        okLabel.value = ok;
        open.value = true;
        return new Promise((resolve) => (resolver = resolve));
    }

    function answer(ok: boolean): void {
        open.value = false;
        const r = resolver;
        resolver = null;
        r?.(ok);
    }

    return { open, text, okLabel, ask, answer };
});
