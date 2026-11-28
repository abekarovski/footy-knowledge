<script setup lang="ts">
import { defineAsyncComponent, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useToasts } from './composables/toasts';
import { useConfirm } from './stores/confirm';

// The route change is a view transition (fx/viewTransition.ts, installed on the router). Browsers without the API
// get a Vue <Transition> fade of the top-level view instead; where it exists the <Transition> is not rendered.
const route = useRoute();
const fallback = typeof document.startViewTransition !== 'function';

// The confirm sheet and the toast host are the two app-wide overlays. They load as their own chunk, after the first
// paint (or at once when a confirm is asked or a toast is pushed before that), so the entry stays small.
const ConfirmDialog = defineAsyncComponent(() => import('./components/ConfirmDialog.vue'));
const Toast = defineAsyncComponent(() => import('./ui/Toast.vue'));
const confirm = useConfirm();
const { items } = useToasts();
const confirmWanted = ref(false);
const toastWanted = ref(false);

watch(
    () => confirm.open,
    (open) => {
        if (open) confirmWanted.value = true;
    },
    { immediate: true },
);
watch(
    () => items.value.length,
    (count) => {
        if (count > 0) toastWanted.value = true;
    },
    { immediate: true },
);

onMounted(() => {
    const load = (): void => {
        confirmWanted.value = true;
        toastWanted.value = true;
    };
    if (typeof requestIdleCallback === 'function') requestIdleCallback(load, { timeout: 2000 });
    else setTimeout(load, 200);
});
</script>

<template>
    <RouterView v-slot="{ Component }">
        <Transition v-if="fallback" name="route-fade" mode="out-in">
            <div :key="String(route.matched[0]?.name ?? route.path)" class="route-fade">
                <component :is="Component" />
            </div>
        </Transition>
        <component :is="Component" v-else />
    </RouterView>
    <ConfirmDialog v-if="confirmWanted" />
    <Toast v-if="toastWanted" />
</template>

<style scoped>
@layer kit {
    .route-fade-enter-active,
    .route-fade-leave-active {
        transition: opacity var(--dur-quick) var(--ease-out);
    }

    .route-fade-enter-from,
    .route-fade-leave-to {
        opacity: 0;
    }
}
</style>
