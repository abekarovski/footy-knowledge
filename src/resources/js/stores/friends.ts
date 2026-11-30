import { defineStore } from 'pinia';
import { ref } from 'vue';
import { api } from '../api';
import type { FriendRequest, Player } from '../types';

// Friends (/api/friends*) and the nav badge's incoming request count. The count is read once when the app shell mounts
// (app load, refresh, after login); the Friends page sets it from the Incoming list it loads, and afterwards the player's
// own accept, decline or send that accepted a request lowers it; nothing is live. Lazy: only AppShell and pages/Friends
// import this store, never the entry (budget.spec.ts).

export const useFriends = defineStore('friends', () => {
    /** Pending requests addressed to the player; null before the read and after a failed one (no badge either way). */
    const incoming = ref<number | null>(null);

    // Only the newest read writes (a shell that mounts again while an older read is in flight).
    let reads = 0;

    async function loadCount(): Promise<void> {
        const mine = ++reads;
        incoming.value = null;
        try {
            const n = (await api.get<{ incoming: number }>('/friends/requests/count')).data.incoming;
            if (mine === reads) incoming.value = n;
        } catch {
            // No badge and no error box on every page: the count is a hint, the Friends page has the list.
        }
    }

    /** The count from the Incoming list the Friends page loaded; a count read still in flight no longer writes. */
    function set(n: number): void {
        reads++;
        incoming.value = n;
    }

    /** One incoming request less (accepted, declined or gone): the badge drops by one, never below 0. */
    function lower(): void {
        if (incoming.value !== null) incoming.value = Math.max(0, incoming.value - 1);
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

    return { incoming, loadCount, set, lower, list, requests, send, accept, decline, cancel, remove };
});
