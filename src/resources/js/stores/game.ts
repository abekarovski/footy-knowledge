import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { api, errorMessage, status } from '../api';
import { push } from '../composables/toasts';
import texts from '../games.json';
import type { Game, GameScope, RoundKey } from '../types';
import { emitChanges } from './gameEvents';

/** A round of the play, or Full Time. */
export type TabKey = RoundKey | 'end';

// The five games, their titles and rule texts come from games.json, which the server reads too (App\Game\GameTexts).
export const GAMES: { key: TabKey; title: string; description?: string }[] = [
    ...(texts as { key: RoundKey; title: string; description: string }[]),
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

function sameScope(a: GameScope, b: GameScope): boolean {
    if (a.mode === 'single') return b.mode === 'single' && a.key === b.key;
    return a.mode === b.mode;
}

/** Where the play in progress of a scope is read and a new one is started. */
function currentPath(scope: GameScope): string {
    if (scope.mode === 'versus') return '/versus/current/game';
    return scope.mode === 'match' ? '/games/current' : `/single-games/${scope.key}/current`;
}

/** The four games with a clock the client starts (Longest Word starts its own at Stop). */
export type ClockPath = 'connections' | 'quickfire' | 'steps' | 'associations';

/** Bumped at the start of every `act()`: a clock start answered after a move must not replace that move's game. */
let moves = 0;

export const useGame = defineStore('game', () => {
    /** The play the match screen shows: the match (/play), the single play of one game (/games/:key/play) or the battle (/versus/play). */
    const scope = ref<GameScope>({ mode: 'match' });
    const game = ref<Game | null>(null);
    const loading = ref(false);
    const error = ref('');
    /** Server clock minus browser clock, in ms (Longest Word's clock runs on server time). */
    const offset = ref(0);
    const tab = ref<TabKey>(storedTab());
    const busy = ref(false);
    /** The key of the control whose request is running (`act`'s `pendingKey`), else null. */
    const pending = ref<string | null>(null);

    /** True while an intro (VS or round) lies over the board: a round's clock starts only once the board is shown. */
    const covered = ref(false);

    const finished = computed(() => game.value?.status === 'finished');

    function set(g: Game): void {
        const prev = game.value;
        game.value = g;
        offset.value = g.now - Date.now();
        // Full Time is opened only by finishing the game: a stored Full Time never shows a game in progress. A round the
        // play doesn't have (a single play of another game) moves to its first round.
        if (tab.value === 'end' ? g.status !== 'finished' : !Object.hasOwn(g.rounds, tab.value)) go(firstRound(g));
        emitChanges(prev, g);
    }

    function serverNow(): number {
        return Date.now() + offset.value;
    }

    function go(key: TabKey): void {
        tab.value = key;
        // Only the match keeps its tab across visits; a single play opens on its round.
        if (scope.value.mode !== 'match') return;
        try {
            localStorage.setItem(TAB_KEY, key);
        } catch {
            // storage blocked: the tab is only kept for this visit
        }
    }

    /**
     * Switches the match screen to another play: the match, the single play of one game or the battle. With another
     * scope than the current one the game is dropped (the caller then loads the scope's play) and the tab is the
     * stored match tab, the single play's round or a battle's first round. The same scope changes nothing.
     */
    function open(next: GameScope): void {
        if (sameScope(scope.value, next)) return;
        scope.value = next;
        game.value = null;
        loading.value = false;
        error.value = '';
        tab.value = next.mode === 'match' ? storedTab() : next.mode === 'single' ? next.key : GAMES[0].key;
    }

    /** The play in progress of the scope, or a new one when there is none. */
    async function loadCurrent(): Promise<void> {
        const at = scope.value;
        loading.value = true;
        error.value = '';
        try {
            const g = (await api.get<Game>(currentPath(at))).data;
            if (scope.value === at) set(g);
        } catch (e) {
            if (scope.value !== at) return;
            if (status(e) === 404) {
                // A battle is never started from here (an invite starts it): no battle in progress means no game.
                if (at.mode === 'versus') game.value = null;
                else await start();
            } else {
                error.value = errorMessage(e, 'Could not load your game.');
            }
        } finally {
            if (scope.value === at) loading.value = false;
        }
    }

    /** A new play in the scope: a match, or a single play of the scope's game. Never a battle: an accepted invite starts that. */
    async function start(): Promise<void> {
        const at = scope.value;
        if (at.mode === 'versus') return;
        loading.value = true;
        error.value = '';
        try {
            const g = (at.mode === 'match' ? await api.post<Game>('/games') : await api.post<Game>('/single-games', { game: at.key })).data;
            if (scope.value !== at) return;
            set(g);
            go(firstRound(g));
        } catch (e) {
            if (scope.value === at) error.value = errorMessage(e, 'Could not start a game.');
        } finally {
            if (scope.value === at) loading.value = false;
        }
    }

    async function finish(): Promise<void> {
        if (!game.value || finished.value) return;
        const at = scope.value;
        const g = (await api.post<Game>(`/games/${game.value.id}/finish`)).data;
        if (scope.value === at) set(g);
    }

    /** One move: the response replaces the whole game. */
    async function act(path: string, data: Record<string, unknown> = {}, pendingKey?: string): Promise<ActResult> {
        if (!game.value) return { ok: false, message: 'No game loaded.' };
        const at = scope.value;
        const id = game.value.id;
        moves += 1;
        busy.value = true;
        if (pendingKey !== undefined) pending.value = pendingKey;
        try {
            const g = (await api.post<Game>(`/games/${id}/${path}`, data)).data;
            // A move answered after the player switched to another play must not put this one back.
            if (scope.value === at) set(g);
            return { ok: true };
        } catch (e) {
            const code = status(e);
            // A refused move may come with a clock change (Longest Word ran out): pick up the current state.
            if (code === 409) {
                try {
                    const g = (await api.get<Game>(`/games/${id}`)).data;
                    if (scope.value === at) set(g);
                } catch {
                    // keep what we have
                }
            }
            const message = errorMessage(e);
            // A failed move is a toast: the boards show no message of their own. A 401 goes to the login page (app.ts).
            if (code !== 401) push(message, 'error');
            return { ok: false, message, status: code };
        } finally {
            busy.value = false;
            if (pendingKey !== undefined && pending.value === pendingKey) pending.value = null;
        }
    }

    async function reload(): Promise<void> {
        if (!game.value) return;
        const at = scope.value;
        const g = (await api.get<Game>(`/games/${game.value.id}`)).data;
        if (scope.value === at) set(g);
    }

    /**
     * Asks the server to start the clock of a round (`POST /games/{id}/{path}/start`). No busy flag, no toast, every error
     * swallowed: the first move starts the clock too. The answer replaces the game only when nothing else happened since
     * (same play, no move in flight or answered meanwhile): a move's own answer already carries `play_ends_at`.
     * Answers `applied`, `dropped` (answered, but the game changed meanwhile: the caller may ask again) or `failed`.
     */
    async function startRound(path: ClockPath): Promise<'applied' | 'dropped' | 'failed'> {
        if (!game.value) return 'failed';
        const at = scope.value;
        const id = game.value.id;
        const before = moves;
        try {
            const g = (await api.post<Game>(`/games/${id}/${path}/start`)).data;
            if (scope.value === at && game.value?.id === id && !busy.value && moves === before) {
                set(g);
                return 'applied';
            }
            return 'dropped';
        } catch {
            // the first move starts the clock
            return 'failed';
        }
    }

    /** Forgets the game, the scope and the selected round (logout, or no match in progress). */
    function clear(): void {
        scope.value = { mode: 'match' };
        game.value = null;
        tab.value = GAMES[0].key;
        try {
            localStorage.removeItem(TAB_KEY);
        } catch {
            // storage blocked: nothing was kept
        }
    }

    return { scope, game, loading, error, offset, tab, busy, pending, covered, finished, serverNow, go, open, loadCurrent, start, finish, act, startRound, reload, clear };
});
