// Shapes of the API's GameResource (app/Http/Resources/GameResource.php and the round view() methods).

export interface User {
    id: number;
    name: string;
    email: string;
}

export interface RoundBase<V> {
    score: number;
    max: number;
    completed: boolean;
    view: V;
}

export interface LongestWordView {
    phase: 'pick' | 'play' | 'done';
    bag: string[] | null;
    stopped_at: number | null;
    play_ends_at: number | null;
    word: string | null;
    accepted: boolean;
    in_dictionary: boolean | null;
    letters_ok: boolean | null;
    computer_word: string | null;
}

export interface ConnectionsView {
    title: string;
    left: { id: number; text: string; result: 'ok' | 'miss' | null }[];
    right: { id: string; text: string; linked: number | null }[];
    remaining: number;
    done: boolean;
    solution: Record<string, string> | null;
}

export interface QuickfireAnswer {
    question: string;
    options: string[];
    chosen: number | null;
    correct: number;
}

export interface QuickfireView {
    index: number;
    count: number;
    question: string | null;
    options: string[] | null;
    answers: QuickfireAnswer[];
    right: number;
    done: boolean;
}

export interface StepsView {
    step: number;
    steps: number;
    step_points: number[];
    worth: number;
    clues: string[];
    guessed_this_step: boolean;
    tried: string[];
    done: boolean;
    win: boolean;
    points: number;
    answer: string | null;
}

export type Letter = 'A' | 'B' | 'C' | 'D';

export interface AssociationsView {
    fields: { id: string; text: string }[];
    columns: { letter: Letter; solved: 'ok' | 'miss' | null; solution: string | null; clues: string[] | null }[];
    final: { result: 'ok' | 'miss' | null; connection: string | null };
    tried: { target: Letter | 'F'; guess: string }[];
    worth: Partial<Record<Letter | 'F', number>> | null;
    points: number;
    message: string;
    done: boolean;
}

export interface Rounds {
    longest_word: RoundBase<LongestWordView>;
    connections: RoundBase<ConnectionsView>;
    quickfire: RoundBase<QuickfireView>;
    steps: RoundBase<StepsView>;
    associations: RoundBase<AssociationsView>;
}

export type RoundKey = keyof Rounds;

export interface Game {
    id: number;
    status: 'in_progress' | 'finished';
    total: number;
    max: number;
    finished_at: string | null;
    now: number;
    rounds: Rounds;
}
