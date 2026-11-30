// Shapes of the API's GameResource (app/Http/Resources/GameResource.php and the round view() methods).

export interface User {
    id: number;
    name: string;
    email: string;
    /** False for an account made with Google that has no password yet (Account then confirms with Google). */
    has_password: boolean;
}

// Another player as the friends API shows them (PlayerResource): never an email.
export interface Player {
    id: number;
    name: string;
}

// One item of GET /api/friends/requests and the `request` of the send, accept and decline answers
// (FriendRequestResource). `user` is the other player; `direction` is seen from the caller.
export interface FriendRequest {
    id: number;
    status: 'pending' | 'accepted' | 'declined';
    direction: 'incoming' | 'outgoing';
    created_at: string;
    user: Player;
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

// 'match' is the five-game play, 'single' one game on its own (one round).
export type GameMode = 'match' | 'single';

export interface Game {
    id: number;
    status: 'in_progress' | 'finished';
    total: number;
    max: number;
    mode: GameMode;
    finished_at: string | null;
    now: number;
    rounds: Partial<Rounds>;
}

// Which play the match screen shows: the match, or the single play of one game.
export type GameScope = { mode: 'match' } | { mode: 'single'; key: RoundKey };

// One row of GET /api/leaderboard and GET /api/single-games/{key}/leaderboard.
export interface LeaderRow {
    rank: number;
    game_id: number;
    name: string;
    score: number;
    max: number;
    finished_at: string;
    is_me: boolean;
}

export interface SingleGameHistoryRow {
    id: number;
    score: number;
    max: number;
    finished_at: string;
}

// GET /api/single-games/{key}: the caller's finished single plays of that game.
export interface SingleGameStats {
    game: RoundKey;
    max: number;
    played: number;
    best: number | null;
    average: number | null;
    in_progress: boolean;
    history: SingleGameHistoryRow[];
}

// One notification as the server sends it (GET /api/notifications, POST /api/notifications/read and the
// notification.created / notification.updated events): the text is rendered by the server, `data` is scalars only.
export interface AppNotification {
    id: string;
    type: string;
    text: string;
    data: Record<string, string | number | boolean | null>;
    created_at: string;
    read_at: string | null;
}

// The answer of GET /api/notifications and POST /api/notifications/read: the caller's newest 50, newest first.
export interface NotificationPage {
    data: AppNotification[];
    unread: number;
}
