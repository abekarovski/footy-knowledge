import { defineStore } from 'pinia';
import { ref, watch } from 'vue';
import { api, errorMessage, status } from '../api';
import { push } from '../composables/toasts';
import { liveState, onUserEvent } from '../realtime';
import router from '../router';
import type { DuelState, InviteState } from '../types';

// Versus mode (1v1 battles) as the app sees it: the one invite the player has open (sent or received), the battle in
// progress (or the one just finished, kept so its result shows), the clock offset to the server and the heartbeat.
// The shell loads it once the player is known and listens on the player's channel (`versus.invite`, `versus.duel`);
// everything the server decides (15 s invites, the 2 minute deadline, the 30 s reconnect time) arrives as state, the
// store only counts down to the deadlines it is given. Only lazy chunks import this file (AppShell, the pages and the
// notification actions). Accept and decline take an invite id, so a notification can answer an invite the store does
// not hold; without one they answer the invite held.
// Events carry no `now`: the offset comes from HTTP answers only.

/** `status` is the HTTP status of a refused call, absent when nothing was sent or no answer came. */
export type CallResult = { ok: true } | { ok: false; message: string; status?: number };

interface Current {
    invite: InviteState | null;
    duel: DuelState | null;
    now: number;
    heartbeat_ms: number;
}

/** The text of a refused call the server answers when an invite is no longer open. */
const CLOSED = 'This challenge is no longer open.';
/** How long after an invite's deadline the store asks the server what became of it (the expired event may be lost). */
const INVITE_GRACE_MS = 3000;
/** The heartbeat interval until the server says (`heartbeat_ms` of GET /api/versus/current). */
const DEFAULT_BEAT_MS = 3000;

export const useVersus = defineStore('versus', () => {
    const invite = ref<InviteState | null>(null);
    const duel = ref<DuelState | null>(null);
    /** Server clock minus browser clock, in ms. */
    const offset = ref(0);
    const heartbeatMs = ref(DEFAULT_BEAT_MS);
    const busy = ref(false);

    /** Invites that ended while this page was open: a late `pending` for them is ignored, an outcome toasts once. */
    const settled = new Set<number>();
    let beatTimer: number | undefined;
    let inviteTimer: number | undefined;
    let beating = false;

    function calibrate(now: number | undefined): void {
        if (typeof now === 'number') offset.value = now - Date.now();
    }

    function serverNow(): number {
        return Date.now() + offset.value;
    }

    // --- the invite ---------------------------------------------------------------------------------------------

    function watchInvite(): void {
        window.clearTimeout(inviteTimer);
        const open = invite.value;
        if (!open) return;
        const wait = Math.max(0, open.expires_at_ms - serverNow()) + INVITE_GRACE_MS;
        inviteTimer = window.setTimeout(() => {
            // Still open after its deadline and the grace: the event was lost, ask the server.
            if (invite.value?.id === open.id) void load();
        }, wait);
    }

    function setInvite(next: InviteState | null): void {
        invite.value = next;
        watchInvite();
    }

    function toastOutcome(state: InviteState): void {
        const challenger = state.challenger.name;
        const invited = state.opponent.name;
        const asChallenger = state.role === 'challenger';
        if (state.status === 'expired') push(asChallenger ? `${invited} did not answer.` : `The challenge from ${challenger} expired.`);
        else if (state.status === 'declined' && asChallenger) push(`${invited} declined.`);
        else if (state.status === 'withdrawn' && !asChallenger) push(`${challenger} withdrew the challenge.`);
    }

    /** A `versus.invite` event, or an invite answer: the open invite is kept, an ended one closes it (and toasts once). */
    function onInvite(data: unknown): void {
        const state = asInvite(data);
        if (!state) return;
        if (state.status === 'pending') {
            if (!settled.has(state.id)) setInvite(state);
            return;
        }
        const first = !settled.has(state.id);
        settled.add(state.id);
        if (invite.value?.id === state.id) setInvite(null);
        if (first) toastOutcome(state);
    }

    // --- the battle ---------------------------------------------------------------------------------------------

    /** Goes to the battle: the one place that decides a battle is entered, so every path enters it once. */
    function enter(): void {
        if (router.currentRoute.value.name !== 'versus-play') void router.push('/versus/play');
    }

    /** Takes a battle's state. A new active battle (another id than the one held) is entered when `entering`. */
    function onDuel(data: unknown, entering = true): void {
        const state = asDuel(data);
        if (!state) return;
        const held = duel.value;
        if (state.status === 'active') {
            const isNew = held?.id !== state.id;
            duel.value = state;
            startBeat();
            if (isNew && entering) enter();
            return;
        }
        // A declared battle only replaces the one held: an old result of another battle never takes the place.
        if (held?.id === state.id) duel.value = state;
        if (duel.value?.status !== 'active') stopBeat();
    }

    /** The one open invite and the active battle, from the server. Returns the battle when one is active. */
    async function load(): Promise<DuelState | null> {
        try {
            const r = (await api.get<Current>('/versus/current')).data;
            calibrate(r.now);
            if (r.heartbeat_ms > 0) heartbeatMs.value = r.heartbeat_ms;
            setInvite(r.invite && r.invite.status === 'pending' ? r.invite : null);
            if (r.duel) {
                onDuel(r.duel, false);
            } else if (duel.value?.status === 'active') {
                // The held battle is no longer active: it was declared while this page was away.
                await refreshDuel();
            }
            return r.duel;
        } catch {
            // Offline or a server error: what is held stays, the next event or reconnect brings the state.
            return duel.value?.status === 'active' ? duel.value : null;
        }
    }

    /** Reads the battle held (after a reconnect: an event may have been missed while the socket was down). */
    async function refreshDuel(): Promise<void> {
        const id = duel.value?.id;
        if (id === undefined) return;
        try {
            const state = (await api.get<DuelState>(`/versus/duels/${id}`)).data;
            calibrate(state.now);
            if (duel.value?.id === id) onDuel(state, false);
        } catch {
            // keep what is held
        }
    }

    // --- the heartbeat ------------------------------------------------------------------------------------------

    async function beat(): Promise<void> {
        if (duel.value?.status !== 'active') {
            stopBeat();
            return;
        }
        try {
            await api.post('/versus/heartbeat');
        } catch {
            // A missed beat is the server's to judge (10 s); the next one follows.
        }
    }

    function onVisible(): void {
        if (document.visibilityState === 'visible') void beat();
    }

    /** One beat every `heartbeatMs` while a battle is active (and one at once when the tab becomes visible again). */
    function startBeat(): void {
        if (beating || duel.value?.status !== 'active') return;
        beating = true;
        beatTimer = window.setInterval(() => void beat(), heartbeatMs.value);
        document.addEventListener('visibilitychange', onVisible);
        void beat();
    }

    function stopBeat(): void {
        beating = false;
        window.clearInterval(beatTimer);
        document.removeEventListener('visibilitychange', onVisible);
    }

    // --- following the player's channel -------------------------------------------------------------------------

    /** Follows `versus.invite` and `versus.duel`; after a reconnect it reads the state again. Returns the unsubscribe. */
    function listen(): () => void {
        const offs = [onUserEvent('versus.invite', onInvite), onUserEvent('versus.duel', (data) => onDuel(data))];
        const stopLive = watch(liveState, (now, was) => {
            if (now !== 'connected' || was === 'connected') return;
            void refreshDuel();
            void beat();
            const before = duel.value?.id;
            // A battle that began while the socket was down is entered; the one already held is not (the player may be elsewhere).
            void load().then((active) => {
                if (active && active.id !== before) enter();
            });
        });
        return () => {
            offs.forEach((off) => off());
            stopLive();
        };
    }

    // --- the player's own moves ---------------------------------------------------------------------------------

    /** Runs one call; a refused call (409, 404, 422, 429) comes back as its message. */
    async function run<T>(call: () => Promise<T>, onOk: (data: T) => void): Promise<CallResult> {
        busy.value = true;
        try {
            onOk(await call());
            return { ok: true };
        } catch (e) {
            return { ok: false, message: errorMessage(e), status: status(e) };
        } finally {
            busy.value = false;
        }
    }

    /** Drops the invite held when it is the one answered and the server says it no longer has it open. */
    function closeIfGone(message: string, id: number): void {
        if (message === CLOSED && invite.value?.id === id) setInvite(null);
    }

    /** Challenges a player by email or player id. A refusal comes back as the server's message, nothing is toasted. */
    async function challenge(player: string): Promise<CallResult> {
        return run(
            () => api.post<InviteState>('/versus/invites', { player }),
            (r) => {
                calibrate(r.data.now);
                onInvite(r.data);
            },
        );
    }

    /** Accepts an invite (the one held by default): the answer carries the battle, which both players enter on the start event too. */
    async function accept(id: number | undefined = invite.value?.id): Promise<CallResult> {
        if (id === undefined) return { ok: false, message: CLOSED };
        const result = await run(
            () => api.post<{ invite: InviteState; duel: DuelState; now: number }>(`/versus/invites/${id}/accept`),
            (r) => {
                calibrate(r.data.now);
                onInvite(r.data.invite);
                onDuel(r.data.duel);
            },
        );
        if (!result.ok) refused(result.message, id);
        return result;
    }

    async function decline(id?: number): Promise<CallResult> {
        return answer('decline', id);
    }

    async function cancel(): Promise<CallResult> {
        return answer('cancel');
    }

    async function answer(action: 'decline' | 'cancel', id: number | undefined = invite.value?.id): Promise<CallResult> {
        if (id === undefined) return { ok: false, message: CLOSED };
        const result = await run(
            () => api.post<InviteState>(`/versus/invites/${id}/${action}`),
            (r) => {
                calibrate(r.data.now);
                // The player's own answer needs no toast: settle it quietly, the echo event then finds it settled.
                settled.add(id);
                if (invite.value?.id === id) setInvite(null);
            },
        );
        if (!result.ok) refused(result.message, id);
        return result;
    }

    /** A refused answer is a toast, and an invite the server no longer has open goes away. */
    function refused(message: string, id: number): void {
        push(message, 'error');
        closeIfGone(message, id);
    }

    /** Forfeits the battle in progress. */
    async function forfeit(): Promise<CallResult> {
        const result = await run(
            () => api.post<DuelState>('/versus/current/forfeit'),
            (r) => {
                calibrate(r.data.now);
                onDuel(r.data, false);
            },
        );
        if (!result.ok) push(result.message, 'error');
        return result;
    }

    /** A new invite to the opponent of the battle held (it follows the rules of every invite: a refusal is a toast). */
    async function rematch(): Promise<CallResult> {
        const id = duel.value?.id;
        if (id === undefined) return { ok: false, message: 'No battle to repeat.' };
        const result = await run(
            () => api.post<InviteState>(`/versus/duels/${id}/rematch`),
            (r) => {
                calibrate(r.data.now);
                onInvite(r.data);
            },
        );
        if (!result.ok) push(result.message, 'error');
        return result;
    }

    /** Forgets everything (logout, another player, the shell leaving). */
    function reset(): void {
        stopBeat();
        window.clearTimeout(inviteTimer);
        invite.value = null;
        duel.value = null;
        settled.clear();
        busy.value = false;
    }

    return {
        invite,
        duel,
        offset,
        heartbeatMs,
        busy,
        serverNow,
        load,
        challenge,
        accept,
        decline,
        cancel,
        forfeit,
        rematch,
        refreshDuel,
        listen,
        startBeat,
        stopBeat,
        reset,
    };
});

function isObject(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null;
}

function asInvite(data: unknown): InviteState | null {
    return isObject(data) && typeof data.id === 'number' && typeof data.status === 'string' && isObject(data.challenger) ? (data as unknown as InviteState) : null;
}

function asDuel(data: unknown): DuelState | null {
    return isObject(data) && typeof data.id === 'number' && typeof data.status === 'string' && isObject(data.me) && isObject(data.opponent)
        ? (data as unknown as DuelState)
        : null;
}
