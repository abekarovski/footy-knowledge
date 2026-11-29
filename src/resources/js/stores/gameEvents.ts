import type { Game, RoundKey } from '../types';

export interface GameEvents {
    points: { round: RoundKey; delta: number; total: number };
    roundCompleted: { round: RoundKey; score: number };
    gameFinished: { total: number };
}

type Listener<T extends keyof GameEvents> = (event: GameEvents[T]) => void;

const listeners: { [T in keyof GameEvents]: Set<Listener<T>> } = { points: new Set(), roundCompleted: new Set(), gameFinished: new Set() };

/** Subscribes to a game event; the returned function unsubscribes. */
export function on<T extends keyof GameEvents>(type: T, fn: Listener<T>): () => void {
    (listeners[type] as Set<Listener<T>>).add(fn);
    return () => void (listeners[type] as Set<Listener<T>>).delete(fn);
}

export function emit<T extends keyof GameEvents>(type: T, event: GameEvents[T]): void {
    for (const fn of [...(listeners[type] as Set<Listener<T>>)]) {
        try {
            fn(event);
        } catch (e) {
            // One broken listener must not stop the others or the move that caused the event.
            console.error(e);
        }
    }
}

/** Compares a game with its next state and emits what changed; only for the same game (a load or a new game emits nothing). */
export function emitChanges(prev: Game | null, next: Game): void {
    if (!prev || prev.id !== next.id) return;
    for (const round of Object.keys(next.rounds) as RoundKey[]) {
        const before = prev.rounds[round];
        const after = next.rounds[round];
        if (!before || !after) continue;
        if (after.score !== before.score) emit('points', { round, delta: after.score - before.score, total: next.total });
        if (after.completed && !before.completed) emit('roundCompleted', { round, score: after.score });
    }
    if (next.status === 'finished' && prev.status !== 'finished') emit('gameFinished', { total: next.total });
}
