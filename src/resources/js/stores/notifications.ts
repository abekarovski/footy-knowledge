import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { api, errorMessage, status } from '../api';
import { push } from '../composables/toasts';
import { play } from '../fx/sound';
import { runners } from '../notifications/actions';
import { onUserEvent, onUserSubscribed, realtimeConfigured } from '../realtime';
import type { AppNotification, NotificationPage } from '../types';

// The player's notifications as the bell shows them: the newest 50 (the server keeps no more), newest first. They
// load each time the player's private channel has been joined (the first time and after every re-join following a
// drop: whatever was created before the join, or while the socket was down, no event announced), and without a
// Reverb key once when the shell starts. New ones arrive as `notification.created` / `notification.updated` on the
// player's channel. Opening the
// list marks every notification read on the server; the ones that were unread stay marked as new (`highlight`) until
// the list closes. The text comes from the server and is shown as plain text.
// A notification that arrives live (`notification.created` with an id the list does not hold) rings: the chime plays
// (fx/sound.ts, only with Sound on) and every `onArrive` listener is called (the bell shakes, the Friends badge reads
// its count again). What comes with a list load never rings.
// The server's answer is the list: a live item it lacks stays only when it arrived after the request was sent (the
// answer may predate its insert). One that arrived before was committed (the broadcast goes out after the commit), so
// an answer without it means it was deleted or pruned: it leaves the bell then.
// A row leaves at once when the player deletes it (one or all) and when `notification.deleted` names it (deleted in
// another tab or by the server); a deleted id never comes back, whatever a late list answer or event still holds.
// A row's actions run through notifications/actions.ts, after which the list is read again: the server's row, with its
// outcome and without buttons, wins. Only when an action found nothing open and the row read back still offers actions
// (a row without an outcome) is it kept in `gone`, so the bell can close it itself.

const LIMIT = 50;
/** A notification that arrives while the list is open is marked read again after this pause (a burst makes one call). */
const READ_DELAY_MS = 500;
/** When the channel has not been joined this long after the start, the list loads anyway (Reverb down or slow). */
const JOIN_WAIT_MS = 5000;

function isNotification(value: unknown): value is AppNotification {
    if (typeof value !== 'object' || value === null) return false;
    const n = value as Partial<AppNotification>;
    return typeof n.id === 'string' && typeof n.text === 'string' && typeof n.created_at === 'string';
}

/** A notification with `actions` and `link` always there, also when the payload leaves them out. */
function normal(n: AppNotification): AppNotification {
    return { ...n, actions: Array.isArray(n.actions) ? n.actions : [], link: typeof n.link === 'string' ? n.link : null };
}

function newestFirst(a: AppNotification, b: AppNotification): number {
    return Date.parse(b.created_at) - Date.parse(a.created_at) || (a.id < b.id ? 1 : -1);
}

export const useNotifications = defineStore('notifications', () => {
    const items = ref<AppNotification[]>([]);
    const open = ref(false);
    const highlight = ref<string[]>([]);
    const unread = computed(() => items.value.filter((n) => n.read_at === null).length);
    /** Per notification id, the key of the action in flight. */
    const busy = ref<Record<string, string>>({});
    /** The ids of the rows whose action found nothing open although the row still offers actions. */
    const gone = ref<string[]>([]);

    let stops: (() => void)[] = [];
    /** Called for each notification that arrives live; kept across stop() (the shell's and the bell's own lifetimes). */
    const arrivals = new Set<(n: AppNotification) => void>();
    let readTimer: ReturnType<typeof setTimeout> | undefined;
    let joinTimer: ReturnType<typeof setTimeout> | undefined;
    /** Whether the list has been asked for since start(); the join wait only loads when it has not. */
    let asked = false;
    /** The player the store follows; null while stopped. */
    let startedFor: number | null = null;
    /** Bumped by stop(): an answer that was asked for in an older generation is dropped. */
    let generation = 0;
    /** Counts the live arrivals; `arrivedAt` holds, per item the list holds that arrived live, its number. */
    let seq = 0;
    const arrivedAt = new Map<string, number>();
    /** The ids deleted here or announced as deleted: a list answer asked for before the delete cannot bring one back. */
    const removed = new Set<string>();

    /**
     * Run after every change of the list: forgets the arrival numbers of the items that left it, and the `gone` mark of a
     * row that left it or that the server has closed (no actions left).
     */
    function tidy(): void {
        const held = new Set(items.value.map((n) => n.id));
        for (const id of [...arrivedAt.keys()]) if (!held.has(id)) arrivedAt.delete(id);
        gone.value = gone.value.filter((id) => items.value.some((n) => n.id === id && n.actions.length > 0));
    }

    /** Takes rows out of the list for good. */
    function drop(ids: string[]): void {
        ids.forEach((id) => removed.add(id));
        items.value = items.value.filter((n) => !removed.has(n.id));
        highlight.value = highlight.value.filter((id) => !removed.has(id));
        tidy();
    }

    /**
     * Takes the server's list, answered to a request sent when `since` live arrivals had been counted. A live item the
     * answer lacks stays only when it arrived after that (the answer may predate its insert); everything else the
     * answer lacks was deleted or pruned on the server and goes. Another player's items never get here: stop() clears
     * the list and bumps the generation, which drops a late answer.
     */
    function apply(page: NotificationPage, since: number): void {
        const data = page.data.filter((n) => !removed.has(n.id)).map(normal);
        const known = new Set(data.map((n) => n.id));
        const ahead = items.value.filter((n) => !known.has(n.id) && (arrivedAt.get(n.id) ?? 0) > since);
        items.value = [...ahead, ...data].sort(newestFirst).slice(0, LIMIT);
        tidy();
        if (open.value) {
            const fresh = data.filter((n) => n.read_at === null).map((n) => n.id);
            if (fresh.length > 0) {
                highlight.value = [...new Set([...highlight.value, ...fresh])];
                void markRead();
            }
        }
    }

    async function load(): Promise<void> {
        asked = true;
        const mine = generation;
        const since = seq;
        try {
            const page = (await api.get<NotificationPage>('/notifications')).data;
            if (mine === generation) apply(page, since);
        } catch (e) {
            if (mine === generation) push(errorMessage(e, 'Could not load your notifications.'), 'error');
        }
    }

    async function markRead(): Promise<void> {
        const mine = generation;
        const since = seq;
        try {
            const page = (await api.post<NotificationPage>('/notifications/read')).data;
            if (mine === generation) apply(page, since);
        } catch (e) {
            if (mine === generation) push(errorMessage(e, 'Could not mark your notifications read.'), 'error');
        }
    }

    function scheduleRead(): void {
        clearTimeout(readTimer);
        readTimer = setTimeout(() => {
            if (open.value) void markRead();
        }, READ_DELAY_MS);
    }

    function onCreated(data: unknown): void {
        if (!isNotification(data) || removed.has(data.id) || items.value.some((n) => n.id === data.id)) return;
        const created = normal(data);
        items.value = [created, ...items.value].sort(newestFirst).slice(0, LIMIT);
        arrivedAt.set(created.id, ++seq);
        tidy();
        if (open.value && created.read_at === null) {
            highlight.value = [...highlight.value, created.id];
            scheduleRead();
        }
        play('chime');
        // Every listener runs: one that throws is a bug to report, not a reason to skip the others (the bell's ring).
        arrivals.forEach((cb) => {
            try {
                cb(created);
            } catch (e) {
                console.error(e);
            }
        });
    }

    /** Calls `cb` with each notification that arrives live (never one from a list load); returns the unsubscribe. */
    function onArrive(cb: (n: AppNotification) => void): () => void {
        arrivals.add(cb);
        return () => {
            arrivals.delete(cb);
        };
    }

    function onUpdated(data: unknown): void {
        if (!isNotification(data) || removed.has(data.id)) return;
        const at = items.value.findIndex((n) => n.id === data.id);
        if (at === -1) return;
        // A notification this page has marked read stays read: the pushed copy may be older than the read.
        const next = [...items.value];
        next[at] = { ...normal(data), read_at: items.value[at].read_at ?? data.read_at };
        items.value = next;
        tidy();
    }

    /** `notification.deleted`: the rows named are gone on the server. */
    function onDeleted(data: unknown): void {
        const ids = (data as { ids?: unknown } | null | undefined)?.ids;
        if (Array.isArray(ids)) drop(ids.filter((id): id is string => typeof id === 'string'));
    }

    /**
     * Runs one of a row's actions and reads the list again. One action per row at a time; an action without a runner does
     * nothing.
     */
    async function act(n: AppNotification, key: string): Promise<void> {
        const runner = runners[`${n.type}:${key}`];
        if (!runner || busy.value[n.id]) return;
        const mine = generation;
        busy.value[n.id] = key;
        try {
            const result = await runner.run(n);
            if (mine !== generation) return;
            await load();
            if (mine !== generation || result !== 'gone') return;
            if (items.value.some((row) => row.id === n.id && row.actions.length > 0)) gone.value = [...gone.value, n.id];
        } finally {
            if (mine === generation) delete busy.value[n.id];
        }
    }

    /** Deletes one notification. A 404 means it is already gone. */
    async function remove(id: string): Promise<void> {
        const mine = generation;
        try {
            await api.delete(`/notifications/${id}`);
        } catch (e) {
            if (status(e) !== 404) {
                if (mine === generation) push(errorMessage(e, 'Could not delete the notification.'), 'error');
                return;
            }
        }
        if (mine === generation) drop([id]);
    }

    /** Deletes every notification of the player. */
    async function removeAll(): Promise<void> {
        const mine = generation;
        // The rows held now: one that arrives while the call runs may be newer than the delete, and if the delete took it
        // too, `notification.deleted` names it.
        const ids = items.value.map((n) => n.id);
        try {
            await api.delete('/notifications');
        } catch (e) {
            if (mine === generation) push(errorMessage(e, 'Could not delete your notifications.'), 'error');
            return;
        }
        if (mine === generation) drop(ids);
    }

    /**
     * Loads the list and follows the channel of this player. Called by the shell once the player is known. A second
     * call for the same player does nothing; one for another player forgets the first player's list and starts over.
     */
    function start(userId: number): void {
        if (startedFor === userId) return;
        if (startedFor !== null) stop();
        startedFor = userId;
        asked = false;
        stops = [
            onUserEvent('notification.created', onCreated),
            onUserEvent('notification.updated', onUpdated),
            onUserEvent('notification.deleted', onDeleted),
            onUserSubscribed(() => void load()),
        ];
        if (!realtimeConfigured()) {
            void load();
            return;
        }
        // With a Reverb key the first load comes from the first join, so a notification created in between is in it.
        // Reverb that never answers must not leave the bell empty.
        joinTimer = setTimeout(() => {
            if (!asked) void load();
        }, JOIN_WAIT_MS);
    }

    /** Stops following and forgets the list (logout, deleted account, another player). */
    function stop(): void {
        generation++;
        stops.forEach((off) => off());
        stops = [];
        startedFor = null;
        clearTimeout(readTimer);
        clearTimeout(joinTimer);
        items.value = [];
        arrivedAt.clear();
        removed.clear();
        busy.value = {};
        gone.value = [];
        open.value = false;
        highlight.value = [];
    }

    async function openList(): Promise<void> {
        open.value = true;
        highlight.value = items.value.filter((n) => n.read_at === null).map((n) => n.id);
        if (highlight.value.length > 0) await markRead();
    }

    function closeList(): void {
        open.value = false;
        highlight.value = [];
        clearTimeout(readTimer);
    }

    return { items, open, highlight, unread, busy, gone, start, stop, openList, closeList, onArrive, act, remove, removeAll };
});
