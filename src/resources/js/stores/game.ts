import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { api, errorMessage, status } from '../api';
import { push } from '../composables/toasts';
import type { Game, RoundKey } from '../types';

export const GAMES: { key: RoundKey | 'end'; title: string; description?: string }[] = [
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

export type ActResult = { ok: true } | { ok: false; message: string; status?: number };

export const useGame = defineStore('game', () => {
    const game = ref<Game | null>(null);
    const loading = ref(false);
    const error = ref('');
    /** Server clock minus browser clock, in ms (Longest Word's clock runs on server time). */
    const offset = ref(0);
    const tab = ref(Number(sessionStorage.getItem(TAB_KEY) ?? 0) || 0);
    const busy = ref(false);

    const finished = computed(() => game.value?.status === 'finished');

    function set(g: Game): void {
        game.value = g;
        offset.value = g.now - Date.now();
    }

    function serverNow(): number {
        return Date.now() + offset.value;
    }

    function go(index: number): void {
        tab.value = index;
        sessionStorage.setItem(TAB_KEY, String(index));
        window.scrollTo({ top: 0 });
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
            set((await api.post<Game>('/games')).data);
            go(0);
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
    async function act(path: string, data: Record<string, unknown> = {}): Promise<ActResult> {
        if (!game.value) return { ok: false, message: 'No game loaded.' };
        busy.value = true;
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
        }
    }

    async function reload(): Promise<void> {
        if (!game.value) return;
        set((await api.get<Game>(`/games/${game.value.id}`)).data);
    }

    function clear(): void {
        game.value = null;
    }

    return { game, loading, error, offset, tab, busy, finished, serverNow, go, loadCurrent, start, finish, act, reload, clear };
});
