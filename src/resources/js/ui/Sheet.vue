<script lang="ts">
// The open sheets of the app, in the order they opened: the last one is on top.
const stack: symbol[] = [];
</script>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue';
import BaseButton from './BaseButton.vue';

// A modal sheet: a bottom sheet below 768 px, a centred dialog from 768 px. It renders only while open. Focus moves
// into it on open (the element with data-autofocus, else the first focusable one, else the sheet) and stays inside;
// on close it goes back to where it was. Escape, the backdrop and the close button ask the parent to close it.
// Sheets can stack (a confirm over another sheet): the one opened last paints over the others and is the only one
// that answers Escape and Tab.

const props = withDefaults(
    defineProps<{
        open: boolean;
        /** The dialog's accessible name and its heading. */
        title: string;
        /** Keep the heading for assistive tech only (a confirm question shown as the body instead). */
        hideTitle?: boolean;
        /** Show the close button in the corner. */
        closable?: boolean;
    }>(),
    { hideTitle: false, closable: true },
);

const emit = defineEmits<{ close: [] }>();

const titleId = useId();
const panel = ref<HTMLElement | null>(null);
// Under prefers-reduced-motion the sheet only fades (--dur-fade); read on each open.
const reduced = ref(false);
const duration = computed(() => (reduced.value ? 120 : { enter: 260, leave: 200 }));
const id = Symbol();
// This sheet's place in the stack when it opened; kept while it closes, so it fades out where it was.
const depth = ref(0);
let returnTo: HTMLElement | null = null;

const FOCUSABLE =
    'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

function focusables(): HTMLElement[] {
    return panel.value ? [...panel.value.querySelectorAll<HTMLElement>(FOCUSABLE)] : [];
}

function onKey(e: KeyboardEvent): void {
    if (stack[stack.length - 1] !== id) return;
    if (e.key === 'Escape') {
        e.preventDefault();
        emit('close');
        return;
    }
    if (e.key !== 'Tab' || !panel.value) return;
    const all = focusables();
    if (all.length === 0) {
        e.preventDefault();
        panel.value.focus();
        return;
    }
    const first = all[0];
    const last = all[all.length - 1];
    const active = document.activeElement;
    if (e.shiftKey && (active === first || !panel.value.contains(active))) {
        e.preventDefault();
        last.focus();
    } else if (!e.shiftKey && (active === last || !panel.value.contains(active))) {
        e.preventDefault();
        first.focus();
    }
}

async function onOpen(): Promise<void> {
    returnTo = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    reduced.value = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    depth.value = stack.push(id) - 1;
    document.addEventListener('keydown', onKey);
    await nextTick();
    const target = panel.value?.querySelector<HTMLElement>('[data-autofocus]') ?? focusables()[0] ?? panel.value;
    target?.focus();
}

function onClose(): void {
    document.removeEventListener('keydown', onKey);
    const at = stack.indexOf(id);
    if (at !== -1) stack.splice(at, 1);
    const to = returnTo;
    returnTo = null;
    if (to && to.isConnected) to.focus();
}

watch(
    () => props.open,
    (open) => (open ? void onOpen() : onClose()),
    { immediate: true },
);

onBeforeUnmount(() => {
    if (props.open) onClose();
});
</script>

<template>
    <Teleport to="body">
        <Transition name="ui-sheet" :duration="duration">
            <div v-if="open" class="ui-sheet-layer" :style="{ zIndex: 50 + depth }">
                <div class="ui-sheet-backdrop" aria-hidden="true" @click="emit('close')" />
                <div
                    ref="panel"
                    class="ui-sheet"
                    role="dialog"
                    aria-modal="true"
                    :aria-labelledby="titleId"
                    tabindex="-1"
                >
                    <header class="ui-sheet-head" :class="{ 'ui-sheet-head--hidden': hideTitle }">
                        <h2 :id="titleId" class="ui-sheet-title" :class="hideTitle ? 'sr-only' : 't-display'">
                            {{ title }}
                        </h2>
                        <BaseButton
                            v-if="closable"
                            class="ui-sheet-close"
                            variant="ghost"
                            size="sm"
                            icon="X"
                            aria-label="Close"
                            @click="emit('close')"
                        />
                    </header>
                    <div class="ui-sheet-body">
                        <slot />
                    </div>
                    <footer v-if="$slots.actions" class="ui-sheet-actions">
                        <slot name="actions" />
                    </footer>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>

<style scoped>
@layer kit {
    .ui-sheet-layer {
        position: fixed;
        inset: 0;
        display: flex;
        flex-direction: column;
        justify-content: flex-end;
    }

    .ui-sheet-backdrop {
        position: absolute;
        inset: 0;
        background: rgb(5 7 14 / 0.72);
    }

    .ui-sheet {
        position: relative;
        display: flex;
        flex-direction: column;
        gap: 16px;
        width: 100%;
        max-height: calc(100dvh - 48px);
        overflow-y: auto;
        overscroll-behavior: contain;
        padding: 20px 20px max(20px, env(safe-area-inset-bottom));
        border: 1px solid var(--c-line);
        border-bottom: 0;
        border-radius: var(--r-card) var(--r-card) 0 0;
        background: var(--c-night-2);
        box-shadow: 0 -16px 48px rgb(0 0 0 / 0.5);
    }

    .ui-sheet:focus {
        outline: none;
    }

    .ui-sheet-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
    }

    .ui-sheet-head--hidden {
        justify-content: flex-end;
    }

    .ui-sheet-head--hidden:not(:has(.ui-sheet-close)) {
        display: contents;
    }

    .ui-sheet-title {
        margin: 0;
        font-size: var(--fs-28);
    }

    .ui-sheet-body {
        font: 400 var(--fs-16) / 1.5 var(--font-text);
    }

    .ui-sheet-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
    }

    .ui-sheet-actions > :deep(*) {
        flex: 1 1 140px;
    }

    @media (min-width: 768px) {
        .ui-sheet-layer {
            align-items: center;
            justify-content: center;
            padding: 24px;
        }

        .ui-sheet {
            width: min(520px, 100%);
            padding-bottom: 24px;
            border-bottom: 1px solid var(--c-line);
            border-radius: var(--r-card);
            box-shadow: 0 24px 64px rgb(0 0 0 / 0.55);
        }
    }

    /* A closing sheet no longer takes taps. */
    .ui-sheet-leave-active {
        pointer-events: none;
    }

    /* Open and close: the backdrop fades, the sheet slides up (phone) or settles in (desktop). */
    .ui-sheet-enter-active .ui-sheet-backdrop,
    .ui-sheet-leave-active .ui-sheet-backdrop {
        transition: opacity var(--dur-move) var(--ease-out);
    }

    .ui-sheet-enter-active .ui-sheet {
        transition: transform var(--dur-move) var(--ease-spring);
    }

    .ui-sheet-leave-active .ui-sheet {
        transition:
            transform 200ms var(--ease-out),
            opacity 200ms var(--ease-out);
    }

    .ui-sheet-enter-from .ui-sheet-backdrop,
    .ui-sheet-leave-to .ui-sheet-backdrop {
        opacity: 0;
    }

    .ui-sheet-enter-from .ui-sheet,
    .ui-sheet-leave-to .ui-sheet {
        transform: translateY(100%);
    }

    @media (min-width: 768px) {
        .ui-sheet-enter-active .ui-sheet,
        .ui-sheet-leave-active .ui-sheet {
            transition:
                transform var(--dur-move) var(--ease-spring),
                opacity var(--dur-quick) var(--ease-out);
        }

        .ui-sheet-enter-from .ui-sheet,
        .ui-sheet-leave-to .ui-sheet {
            opacity: 0;
            transform: translateY(16px) scale(0.96);
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .ui-sheet-enter-active .ui-sheet,
        .ui-sheet-leave-active .ui-sheet,
        .ui-sheet-enter-active .ui-sheet-backdrop,
        .ui-sheet-leave-active .ui-sheet-backdrop {
            transition: opacity var(--dur-fade) linear;
        }

        .ui-sheet-enter-from .ui-sheet,
        .ui-sheet-leave-to .ui-sheet {
            opacity: 0;
            transform: none;
        }
    }
}
</style>
