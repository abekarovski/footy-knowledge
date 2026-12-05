import { defineStore } from 'pinia';
import { ref } from 'vue';
import { api } from '../api';
import type { FriendRequest, Player } from '../types';

// Friends (/api/friends*) and the nav badge's incoming request count. The count is read when the app shell mounts (app
// load, refresh, after login) and read again on every `friends.changed` on the player's channel and on every join of
// it, the first included (AppShell: onUserEvent, onUserSubscribed); the Friends page sets it from the Incoming list it
// reads, and the player's own accept, decline or send that accepted a request lowers it. The page's lists are live too:
// it reads them again on the same event and joins (pages/Friends). Lazy: only AppShell, pages/Friends and
// notifications/actions.ts (the bell's Accept and Decline) import this store, never the entry (budget.spec.ts).

export const useFriends = defineStore('friends', () => {
    /** Pending requests addressed to the player; null before the read and after a failed one (no badge either way). */
    const incoming = ref<number | null>(null);

    // Only the newest read writes (a shell that mounts again, or an event that arrives, while an older read is in
    // flight). A set() or a lower() wins over every read already started, and reads the count again when a read was in
    // flight or one started after the page's own request was sent (`mark()`): that read may hold a request the page's
    // answer does not, or have answered after the page's answer was committed.
    let reads = 0;
    /** Whether the newest read, the one that would still write, has not answered yet. */
    let pending = false;

    async function read(): Promise<void> {
        const mine = ++reads;
        pending = true;
        try {
            const n = (await api.get<{ incoming: number }>('/friends/requests/count')).data.incoming;
            if (mine === reads) incoming.value = n;
        } catch {
            // No error box on every page: the count is a hint, the Friends page has the list.
        } finally {
            if (mine === reads) pending = false;
        }
    }

    /** The first read when the shell mounts: no badge until it answers, none when it fails. */
    async function loadCount(): Promise<void> {
        incoming.value = null;
        await read();
    }

    /**
     * Reads the count again (`friends.changed`, a join of the channel, an answer given from the bell). The server's
     * number, never the old one plus 1: a count read on load may already hold the request whose event lands just after
     * the channel join. The badge keeps its value until the answer, and after a failed read.
     */
    async function refreshCount(): Promise<void> {
        await read();
    }

    /** The read count now: the Friends page takes it right before sending a request whose answer sets or lowers the badge. */
    function mark(): number {
        return reads;
    }

    /** Takes a page's number over every read: reads the count again when one was in flight or started after `since`. */
    function settle(n: number | null, since: number): void {
        const stale = pending || reads > since;
        reads++;
        pending = false;
        incoming.value = n;
        if (stale) void read();
    }

    /**
     * The count from the Incoming list the Friends page loaded, asked for at `since` (`mark()`). A count read in flight
     * no longer writes; one in flight or started since may hold a request the list does not (a live request), so the
     * count is then read again. Without any, no read: opening /friends reads the count only through its list.
     */
    function set(n: number, since: number): void {
        settle(n, since);
    }

    /**
     * One incoming request less (accepted, declined or gone), answered to a request sent at `since` (`mark()`): the badge
     * drops by one, never below 0. A count read in flight, or one that started since, may have answered after the
     * player's answer was committed and already counts it: the count is read again, which gives the server's number.
     */
    function lower(since: number): void {
        settle(incoming.value === null ? null : Math.max(0, incoming.value - 1), since);
    }

    async function list(): Promise<Player[]> {
        return (await api.get<{ friends: Player[] }>('/friends')).data.friends;
    }

    async function requests(): Promise<{ incoming: FriendRequest[]; outgoing: FriendRequest[] }> {
        return (await api.get<{ incoming: FriendRequest[]; outgoing: FriendRequest[] }>('/friends/requests')).data;
    }

    /**
     * Sends a request to an email or a player id: input of digits only is a player id, anything else an email. The
     * answer is the new outgoing request (201), or the other player's pending request to the caller, now accepted (200).
     */
    async function send(input: string): Promise<FriendRequest> {
        const value = input.trim();
        const body = /^\d+$/.test(value) ? { user_id: Number(value) } : { email: value };
        return (await api.post<{ request: FriendRequest }>('/friends/requests', body)).data.request;
    }

    async function accept(id: number): Promise<FriendRequest> {
        return (await api.post<{ request: FriendRequest }>(`/friends/requests/${id}/accept`)).data.request;
    }

    async function decline(id: number): Promise<FriendRequest> {
        return (await api.post<{ request: FriendRequest }>(`/friends/requests/${id}/decline`)).data.request;
    }

    async function cancel(id: number): Promise<void> {
        await api.delete(`/friends/requests/${id}`);
    }

    async function remove(userId: number): Promise<void> {
        await api.delete(`/friends/${userId}`);
    }

    return { incoming, loadCount, refreshCount, mark, set, lower, list, requests, send, accept, decline, cancel, remove };
});
