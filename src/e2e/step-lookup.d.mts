export interface DevStepsEntry {
    game_id: number;
    key: string | null;
    clue: string;
}

export function identifyStep<T extends { key: string; steps: string[] }>(puzzles: T[], entries: DevStepsEntry[], clue: string): T;
