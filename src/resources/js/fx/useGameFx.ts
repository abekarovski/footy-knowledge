import { onScopeDispose } from 'vue';
import { on } from '../stores/gameEvents';
import { vibrate } from './haptics';
import { play } from './sound';

/**
 * Sound and haptics for the match (call once from MatchShell's setup): points up play 'points' and buzz short, points
 * down play 'wrong' and buzz twice, a finished round and the finished game get their own sound and buzz. Subscriptions
 * end with the calling scope. Confetti is not here: Full Time owns it (fx/confetti.ts).
 */
export function useGameFx(): void {
    const offs = [
        on('points', ({ delta }) => {
            if (delta >= 0) {
                play('points');
                vibrate('right');
            } else {
                play('wrong');
                vibrate('wrong');
            }
        }),
        on('roundCompleted', () => {
            play('round');
            vibrate('round');
        }),
        on('gameFinished', () => {
            play('final');
            vibrate('final');
        }),
    ];
    onScopeDispose(() => offs.forEach((off) => off()));
}
