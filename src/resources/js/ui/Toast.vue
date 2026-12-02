<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { isToastHost, registerToastHost, unregisterToastHost, useToasts, type ToastKind } from '../composables/toasts';
import Icon, { type IconName } from './Icon.vue';

// The toast host: one per app (App.vue). It renders the queue of composables/toasts.ts in a polite live region,
// teleported to body so it sits above every page and sheet.
// Each toast names its kind with an icon and a hidden word, never with colour alone.

const { items, dismiss } = useToasts();

const token = Symbol('toast-host');
const mounted = ref(false);
const active = computed(() => mounted.value && isToastHost(token));

onMounted(() => {
    registerToastHost(token);
    mounted.value = true;
});
onBeforeUnmount(() => unregisterToastHost(token));

const KINDS: Record<ToastKind, { icon: IconName; word: string }> = {
    info: { icon: 'Info', word: 'Info' },
    error: { icon: 'CircleAlert', word: 'Error' },
    success: { icon: 'CircleCheck', word: 'Done' },
};
</script>

<template>
    <Teleport to="body">
        <div v-if="active" class="ui-toasts" role="status" aria-live="polite">
            <TransitionGroup name="ui-toast">
                <div v-for="t in items" :key="t.id" class="ui-toast" :data-kind="t.kind">
                    <Icon class="ui-toast-icon" :name="KINDS[t.kind].icon" :size="22" :label="KINDS[t.kind].word" />
                    <p class="ui-toast-text">{{ t.message }}</p>
                    <button type="button" class="ui-toast-close" aria-label="Dismiss" @click="dismiss(t.id)">
                        <Icon name="X" :size="20" />
                    </button>
                </div>
            </TransitionGroup>
        </div>
    </Teleport>
</template>

<style scoped>
@layer kit {
    .ui-toasts {
        position: fixed;
        z-index: 60;
        top: max(12px, env(safe-area-inset-top));
        left: 50%;
        display: grid;
        gap: 8px;
        width: min(440px, calc(100vw - 24px - env(safe-area-inset-left) - env(safe-area-inset-right)));
        transform: translateX(-50%);
        pointer-events: none;
    }

    .ui-toast {
        --toast-c: var(--c-floodlight);
        display: flex;
        align-items: center;
        gap: 10px;
        min-height: 56px;
        padding: 4px 4px 4px 14px;
        border: 1px solid var(--c-line);
        border-left: 4px solid var(--toast-c);
        border-radius: var(--r-tile);
        background: var(--c-night-2);
        color: var(--c-chalk);
        box-shadow: 0 12px 32px rgb(0 0 0 / 0.45);
        pointer-events: auto;
    }

    .ui-toast[data-kind='error'] {
        --toast-c: var(--c-red);
    }

    .ui-toast[data-kind='success'] {
        --toast-c: var(--c-turf);
    }

    .ui-toast-icon {
        color: var(--toast-c);
    }

    /* A message with a long name wraps inside the toast; min-width: 0 lets the text shrink below its longest word. */
    .ui-toast-text {
        flex: 1;
        min-width: 0;
        margin: 0;
        overflow-wrap: anywhere;
        font: 600 var(--fs-14) / 1.35 var(--font-text);
    }

    .ui-toast-close {
        flex: none;
        display: grid;
        place-items: center;
        width: 48px;
        height: 48px;
        padding: 0;
        border: 0;
        border-radius: var(--r-chip);
        background: transparent;
        color: var(--c-mute);
        cursor: pointer;
    }

    .ui-toast-enter-active,
    .ui-toast-leave-active {
        transition:
            transform var(--dur-move) var(--ease-spring),
            opacity var(--dur-quick) var(--ease-out);
    }

    .ui-toast-move {
        transition: transform var(--dur-move) var(--ease-out);
    }

    .ui-toast-enter-from {
        opacity: 0;
        transform: translateY(-16px) scale(0.96);
    }

    .ui-toast-leave-to {
        opacity: 0;
        transform: scale(0.96);
    }

    .ui-toast-leave-active {
        position: absolute;
        width: 100%;
    }

    @media (prefers-reduced-motion: reduce) {
        .ui-toast-enter-active,
        .ui-toast-leave-active,
        .ui-toast-move {
            transition: opacity var(--dur-fade) linear;
        }

        .ui-toast-enter-from,
        .ui-toast-leave-to {
            transform: none;
        }
    }
}
</style>
