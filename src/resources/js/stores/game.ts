import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { api, errorMessage, status } from '../api';
import { push } from '../composables/toasts';
import type { Game, RoundKey } from '../types';
import { emitChanges } from './gameEvents';

/** A round of the match, or Full Time. */
export type TabKey = RoundKey | 'end';

export const GAMES: { key: TabKey; title: string; description?: string }[] = [
    {
        key: 'longest_word',
        title: 'Longest Word',
        description: 'Stop the 12 letters, then make the longest footballer, club or football word you can in 60 seconds. 2 points a letter.',
    },
    {
        key: 'connections',
        title: 'Connections',
        description: 'Link each item on the left to its match on the right. One try per item, 2 points a link.',
    },
    { key: 'quickfire', title: 'Quickfire', description: 'Ten questions. Right is +10, wrong is −5, skipping is 0.' },
    {
        key: 'steps',
        title: 'Step by Step',
        description: 'Seven clues, hardest first. One guess per step: 20 points on step 1 down to 8 on step 7.',
    },
    {
        key: 'associations',
        title: 'Associations',
        description:
            'Open fields and guess columns or the final whenever you like. Columns 5 / 4 / 3 / 2 by fields opened; the final is 10 plus 5 for each unsolved column.',
    },
    { key: 'end', title: 'Full Time' },
];

const TAB_KEY = 'footy-tab';

/** The stored tab: a known key, else the first round (an old index or an unknown value falls back). */
function storedTab(): TabKey {
    try {
        const stored = localStorage.getItem(TAB_KEY);
        return GAMES.find((g) => g.key === stored)?.key ?? GAMES[0].key;
    } catch {
        return GAMES[0].key;
    }
}

/** The first round of `g` in play order (the API's order of its rounds), else the first round the app knows. */
function firstRound(g: Game): RoundKey {
    return Object.keys(g.rounds).find((k): k is RoundKey => GAMES.some((x) => x.key !== 'end' && x.key === k)) ?? 'longest_word';
}

export type ActResult = { ok: true } | { ok: false; message: string; status?: number };

export const useGame = defineStore('game', () => {
    const game = ref<Game | null>(null);
    const loading = ref(false);
    const error = ref('');
    /** Server clock minus browser clock, in ms (Longest Word's clock runs on server time). */
    const offset = ref(0);
    const tab = ref<TabKey>(storedTab());
    const busy = ref(false);
    /** The key of the control whose request is running (`act`'s `pendingKey`), else null. */
    const pending = ref<string | null>(null);

    const finished = computed(() => game.value?.status === 'finished');

    function set(g: Game): void {
        const prev = game.value;
        game.value = g;
        offset.value = g.now - Date.now();
        // Full Time is opened only by finishing the game: a stored Full Time never shows a game in progress.
        if (tab.value === 'end' && g.status !== 'finished') go(firstRound(g));
        emitChanges(prev, g);
    }

    function serverNow(): number {
        return Date.now() + offset.value;
    }

    function go(key: TabKey): void {
        tab.value = key;
        try {
            localStorage.setItem(TAB_KEY, key);
        } catch {
            // storage blocked: the tab is only kept for this visit
        }
    }

    /** The game in progress, or a new one when there is none. */
    async function loadCurrent(): Promise<void> {
        loading.value = true;
        error.value = '';
        try {
            set((await api.get<Game>('/games/current')).data);
        } catch (e) {
            if (status(e) === 404) {
                await start();
            } else {
                error.value = errorMessage(e, 'Could not load your game.');
            }
        } finally {
            loading.value = false;
        }
    }

    async function start(): Promise<void> {
        loading.value = true;
        error.value = '';
        try {
            const g = (await api.post<Game>('/games')).data;
            set(g);
            go(firstRound(g));
        } catch (e) {
            error.value = errorMessage(e, 'Could not start a game.');
        } finally {
            loading.value = false;
        }
    }

    async function finish(): Promise<void> {
        if (!game.value || finished.value) return;
        set((await api.post<Game>(`/games/${game.value.id}/finish`)).data);
    }

    /** One move: the response replaces the whole game. */
    async function act(path: string, data: Record<string, unknown> = {}, pendingKey?: string): Promise<ActResult> {
        if (!game.value) return { ok: false, message: 'No game loaded.' };
        busy.value = true;
        if (pendingKey !== undefined) pending.value = pendingKey;
        try {
            set((await api.post<Game>(`/games/${game.value.id}/${path}`, data)).data);
            return { ok: true };
        } catch (e) {
            const code = status(e);
            // A refused move may come with a clock change (Longest Word ran out): pick up the current state.
            if (code === 409) {
                try {
                    set((await api.get<Game>(`/games/${game.value.id}`)).data);
                } catch {
                    // keep what we have
                }
            }
            const message = errorMessage(e);
            // A refused move (the rules said no) is also a toast; the board keeps its own status line.
            if (code === 409 || code === 422) push(message, 'error');
            return { ok: false, message, status: code };
        } finally {
            busy.value = false;
            if (pendingKey !== undefined && pending.value === pendingKey) pending.value = null;
        }
    }

    async function reload(): Promise<void> {
        if (!game.value) return;
        set((await api.get<Game>(`/games/${game.value.id}`)).data);
    }

    /** Forgets the game and the selected round (logout, or no game in progress). */
    function clear(): void {
        game.value = null;
        tab.value = GAMES[0].key;
        try {
            localStorage.removeItem(TAB_KEY);
        } catch {
            // storage blocked: nothing was kept
        }
    }

    return { game, loading, error, offset, tab, busy, pending, finished, serverNow, go, loadCurrent, start, finish, act, reload, clear };
});
