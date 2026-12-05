import type { VersusOutcome } from '../../types';

/** The text of a battle's outcome as the player sees it. */
export const OUTCOME_LABELS: Record<VersusOutcome, string> = {
    win: 'Win',
    loss: 'Loss',
    draw: 'Draw',
    forfeit: 'Forfeit',
    abandoned: 'Abandoned',
};
