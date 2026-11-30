import { readonly, ref } from 'vue';
import type { RealtimeClient } from './client';

// The realtime connection of a signed-in player: one websocket to Reverb, the player's private channel
// `private-users.{id}` (routes/channels.php). Only lazy chunks import this file (AppShell, the notifications store,
// the Account page), and laravel-echo and pusher-js come in only through `import('./client')`, so neither is in the
// entry (e2e/budget.spec.ts). The page shell writes the app key and, on issue stacks, the port into two metas
// (reverb-key, reverb-port); without a key the connection stays offline.
//
// Host, TLS and port are read at runtime, not from VITE_ keys: issue stacks copy the main checkout's src/.env, so a
// build-time value would carry the main host. The host is the page's own; the port is the reverb-port meta, else the
// page's port, else the default of its scheme.

export type LiveState = 'connected' | 'connecting' | 'offline';

const state = ref<LiveState>('offline');

/** The state of the connection, for the Account page. */
export const liveState = readonly(state);

interface Subscription {
    /** The server's event name; null for "the channel was joined" (no data). */
    event: string | null;
    callback: (data: unknown) => void;
    /** Unlistens; null while no client holds it. */
    off: (() => void) | null;
}

interface Live {
    userId: number;
    client: RealtimeClient | null;
    offStatus: (() => void) | null;
}

let live: Live | null = null;
let attempt = 0;
const subscriptions = new Set<Subscription>();

/** The name of the player's private channel without Echo's "private-" prefix. */
export function userChannel(id: number): string {
    return `users.${id}`;
}

function meta(name: string): string {
    return document.querySelector<HTMLMetaElement>(`meta[name="${name}"]`)?.content.trim() ?? '';
}

function stateOf(status: ReturnType<RealtimeClient['status']>): LiveState {
    switch (status) {
        case 'connected':
            return 'connected';
        case 'connecting':
        case 'reconnecting':
            return 'connecting';
        default:
            return 'offline';
    }
}

function attach(subscription: Subscription): void {
    if (!live?.client || subscription.off) return;
    const channel = userChannel(live.userId);
    subscription.off =
        subscription.event === null
            ? live.client.onSubscribed(channel, () => subscription.callback(undefined))
            : live.client.listen(channel, subscription.event, subscription.callback);
}

/**
 * Connects as this player (idempotent per player: a second call for the same id does nothing, one for another id
 * replaces the connection). The client loads lazily; subscriptions made through onUserEvent before it has loaded are
 * attached when it has.
 */
export function startRealtime(userId: number): void {
    if (live?.userId === userId) return;
    stopRealtime();
    const mine: Live = { userId, client: null, offStatus: null };
    live = mine;
    const key = meta('reverb-key');
    if (key === '') return;

    const tls = location.protocol === 'https:';
    const port = Number(meta('reverb-port')) || Number(location.port) || (tls ? 443 : 80);
    const id = ++attempt;
    state.value = 'connecting';
    import('./client')
        .then(({ createClient }) => {
            // Stopped, or started again as someone else, while the chunk was loading.
            if (live !== mine || id !== attempt) return;
            const client = createClient({ key, host: location.hostname, port, tls });
            mine.client = client;
            mine.offStatus = client.onStatus((status) => {
                state.value = stateOf(status);
            });
            state.value = stateOf(client.status());
            subscriptions.forEach(attach);
        })
        .catch(() => {
            if (live === mine) state.value = 'offline';
        });
}

/** Closes the connection and unbinds every listener (logout, account deletion, leaving the shell). */
export function stopRealtime(): void {
    attempt++;
    const old = live;
    live = null;
    subscriptions.forEach((subscription) => {
        subscription.off?.();
        subscription.off = null;
    });
    old?.offStatus?.();
    old?.client?.disconnect();
    state.value = 'offline';
}

/**
 * Calls `callback` with the data of `event` (the server's broadcastAs() name, e.g. "notification.created") on the
 * player's channel. Safe to call before startRealtime and before the client has loaded: the subscription is queued
 * and attached once there is a client. Returns the unsubscribe function.
 */
export function onUserEvent(event: string, callback: (data: unknown) => void): () => void {
    const subscription: Subscription = { event, callback, off: null };
    subscriptions.add(subscription);
    attach(subscription);
    return () => {
        subscription.off?.();
        subscriptions.delete(subscription);
    };
}

/**
 * Calls `callback` every time the player's private channel has been joined: the first time and again after each
 * re-join following a drop. Whatever was created on the server before that moment and was announced to nobody is
 * only found by asking, so this is the moment to load it. Queued like onUserEvent. Returns the unsubscribe function.
 */
export function onUserSubscribed(callback: () => void): () => void {
    const subscription: Subscription = { event: null, callback: () => callback(), off: null };
    subscriptions.add(subscription);
    attach(subscription);
    return () => {
        subscription.off?.();
        subscriptions.delete(subscription);
    };
}

/** Whether a Reverb key is configured: without one the connection never opens and the page works without push. */
export function realtimeConfigured(): boolean {
    return meta('reverb-key') !== '';
}

/** The id of the socket of this tab (for the X-Socket-Id header of a request that must not echo to it), when connected. */
export function socketId(): string | undefined {
    return live?.client?.socketId();
}
