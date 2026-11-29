import { readonly, ref } from 'vue';

export type ToastKind = 'info' | 'error' | 'success';

export interface ToastItem {
    id: number;
    message: string;
    kind: ToastKind;
}

/** How long a toast stays, in ms. Errors stay longer: they carry the API's reason for a refused move. */
export const TOAST_MS: Record<ToastKind, number> = { info: 4000, success: 4000, error: 6000 };

/** At most this many toasts show at once; a new one pushes the oldest out. */
export const TOAST_MAX = 3;

const items = ref<ToastItem[]>([]);
const timers = new Map<number, number>();
let nextId = 1;
const hosts = ref<symbol[]>([]);

function arm(id: number, ms: number): void {
    window.clearTimeout(timers.get(id));
    timers.set(
        id,
        window.setTimeout(() => dismiss(id), ms),
    );
}

/** Removes a toast (its dismiss button, its timer, or a newer toast pushing it out). */
export function dismiss(id: number): void {
    window.clearTimeout(timers.get(id));
    timers.delete(id);
    items.value = items.value.filter((t) => t.id !== id);
}

/**
 * Shows a toast and returns its id. It dismisses itself after TOAST_MS[kind]. The same message and kind while it
 * still shows restarts its timer instead of showing twice.
 */
export function push(message: string, kind: ToastKind = 'info'): number {
    const same = items.value.find((t) => t.message === message && t.kind === kind);
    if (same) {
        arm(same.id, TOAST_MS[kind]);
        return same.id;
    }
    const id = nextId++;
    items.value = [...items.value, { id, message, kind }];
    while (items.value.length > TOAST_MAX) dismiss(items.value[0].id);
    arm(id, TOAST_MS[kind]);
    return id;
}

/** Removes every toast (for a page change that makes them stale). */
export function clearToasts(): void {
    for (const t of items.value) dismiss(t.id);
}

/**
 * The first mounted ui/Toast host renders the queue; any other host stays empty until the ones before it unmount, so
 * a page that mounts its own host (the dev kit) next to the one in App.vue never shows a toast twice.
 */
export function registerToastHost(token: symbol): void {
    hosts.value = [...hosts.value, token];
}

export function unregisterToastHost(token: symbol): void {
    hosts.value = hosts.value.filter((t) => t !== token);
}

/** Whether the host with this token is the one that renders the queue. */
export function isToastHost(token: symbol): boolean {
    return hosts.value[0] === token;
}

export function useToasts() {
    return { items: readonly(items), push, dismiss, clearToasts };
}
