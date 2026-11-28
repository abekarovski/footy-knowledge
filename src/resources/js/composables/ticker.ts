import { onBeforeUnmount, onMounted, ref } from 'vue';

/** A ref that holds Date.now(), refreshed every `ms` (the original redraws its spinner and clock every 90 ms). */
export function useTicker(ms = 90) {
    const now = ref(Date.now());
    let timer: number | undefined;
    onMounted(() => {
        timer = window.setInterval(() => (now.value = Date.now()), ms);
    });
    onBeforeUnmount(() => window.clearInterval(timer));
    return now;
}
