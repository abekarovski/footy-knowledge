// Shapes of the API's GameResource (app/Http/Resources/GameResource.php and the round view() methods).

export interface User {
    id: number;
    /** Empty for a guest. */
    name: string;
    /** Null for a guest. */
    email: string | null;
    /** False for an account made with Google that has no password yet (Account then confirms with Google). */
    has_password: boolean;
    /** A player without an account, made for this browser by POST /api/guest. */
    guest: boolean;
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

/** The clock keys of the four timed games' views (Longest Word keeps its own). */
export interface RoundClockView {
    seconds: number;
    play_ends_at: number | null;
    timed_out: boolean;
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

export interface ConnectionsView extends RoundClockView {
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

export interface QuickfireView extends RoundClockView {
    index: number;
    count: number;
    question: string | null;
    options: string[] | null;
    answers: QuickfireAnswer[];
    right: number;
    done: boolean;
}

export interface StepsView extends RoundClockView {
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

export interface AssociationsView extends RoundClockView {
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

// 'match' is the five-game play, 'single' one game on its own (one round), 'versus' the caller's play of a 1v1 battle.
export type GameMode = 'match' | 'single' | 'versus';

export interface Game {
    id: number;
    status: 'in_progress' | 'finished';
    total: number;
    max: number;
    mode: GameMode;
    finished_at: string | null;
    now: number;
    rounds: Partial<Rounds>;
    /** Only on a versus play (mode 'versus'): the battle as the caller may see it. */
    versus?: DuelState;
}

// Which play the match screen shows: the match, the single play of one game, or the caller's play of the battle in progress.
export type GameScope = { mode: 'match' } | { mode: 'single'; key: RoundKey } | { mode: 'versus' };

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

// GET /api/me/stats. One game's entry of `per_game`: the finished matches and single plays that include its round, the
// answers given in them and the accepted ones; `accuracy` is a percentage, null without a guess.
export interface GameStat {
    played: number;
    guesses: number;
    accepted: number;
    accuracy: number | null;
}

// One bar of the histogram: the finished matches whose total lies from `from` to `to`, both included.
export interface ScoreBucket {
    from: number;
    to: number;
    count: number;
}

// One game's entry of `games`: the finished matches that include its round, the best and average round score in them
// (null without one) and the most a new round scores.
export interface GameFigures {
    plays: number;
    best: number | null;
    average: number | null;
    max: number;
}

// `played`, `best`, `average`, `histogram`, `percentile`, `points` (the sum of the totals) and `games` count finished
// matches only; `per_game` counts finished single plays too; `versus` and `form` (the outcomes of the last battles,
// newest first) count finished battles that were not abandoned.
export interface MeStats {
    played: number;
    best: number | null;
    average: number | null;
    per_game: Record<RoundKey, GameStat>;
    histogram: ScoreBucket[];
    percentile: number | null;
    points: number;
    versus: VersusTotals;
    games: Record<RoundKey, GameFigures>;
    form: FormOutcome[];
}

// One row of GET /api/me/games: a finished match. `rounds_max` is the most each stored round could score.
export interface MyGameRow {
    id: number;
    score: number;
    max: number;
    finished_at: string | null;
    rounds: Partial<Record<RoundKey, number>>;
    rounds_max: Record<RoundKey, number>;
}

// One notification as the server sends it (GET /api/notifications, POST /api/notifications/read and the
// notification.created / notification.updated events): the text is rendered by the server, `data` is scalars only.
// `actions` are the keys of the buttons the row offers now (none once it has an outcome), `link` the route a tap on
// the row opens.
export interface AppNotification {
    id: string;
    type: string;
    text: string;
    data: Record<string, string | number | boolean | null>;
    actions: string[];
    link: string | null;
    created_at: string;
    read_at: string | null;
}

// The answer of GET /api/notifications and POST /api/notifications/read: the caller's newest 50, newest first.
export interface NotificationPage {
    data: AppNotification[];
    unread: number;
}

// Versus mode (1v1 battles). Every payload below is built by the server (InviteState, DuelState) and carries names,
// totals, per-round scores, progress and deadlines only, never an answer or the opponent's round state. Times are epoch
// ms on the server's clock; HTTP answers add `now` (the client's clock offset comes from those only), events carry none.

export type InviteStatus = 'pending' | 'accepted' | 'declined' | 'withdrawn' | 'expired';

// The `versus.invite` event, and the answer of every invite call (plus `now`).
export interface InviteState {
    id: number;
    status: InviteStatus;
    /** The caller's side of the invite. */
    role: 'challenger' | 'opponent';
    challenger: Player;
    opponent: Player;
    expires_at_ms: number;
    duel_id: number | null;
    now?: number;
}

export interface DuelRound {
    score: number;
    max: number;
    completed: boolean;
}

// One side of a battle: `me` and `opponent` have the same shape.
export interface DuelSide {
    id: number;
    name: string;
    total: number;
    finished: boolean;
    /** Set while the player is disconnected: when the reconnect time runs out. */
    away_until_ms: number | null;
    rounds: Partial<Record<RoundKey, DuelRound>>;
}

export type VersusOutcome = 'win' | 'loss' | 'draw' | 'forfeit' | 'abandoned';
export type VersusReason = 'completed' | 'deadline' | 'forfeit' | 'disconnect' | 'abandoned';

export interface DuelResult {
    outcome: VersusOutcome;
    reason: VersusReason;
    winner_id: number | null;
    forfeited_by: number | null;
}

// The `versus.duel` event, and the answer of the duel calls (plus `now`), seen from the recipient.
export interface DuelState {
    id: number;
    /** The recipient's own play (GET /api/games/{game_id}). */
    game_id: number;
    status: 'active' | 'finished';
    started_at_ms: number;
    /** Set once the first player reached Full Time: the second player has until then. */
    finish_deadline_at_ms: number | null;
    finished_at_ms: number | null;
    me: DuelSide;
    opponent: DuelSide;
    result: DuelResult | null;
    now?: number;
}

// GET /api/me/versus/stats: abandoned battles count in none of these.
export interface VersusStats {
    played: number;
    won: number;
    drawn: number;
    lost: number;
    points: number;
}

// `matches` and `singles` of GET /api/friends/{id}/stats, for the caller (`you`) and for the friend.
export interface PlayerFigures {
    matches: { played: number; best: number | null; average: number | null };
    singles: Record<RoundKey, { max: number; best: number | null }>;
}

// GET /api/friends/{id}/stats: `versus` is the battle record of the pair from the caller's side.
export interface FriendStats {
    friend: Player & PlayerFigures;
    you: PlayerFigures;
    versus: Omit<VersusStats, 'points'>;
}

// `versus` of GET /api/me/stats: the same totals and the share of battles won in whole percent, null without a battle.
export interface VersusTotals extends VersusStats {
    win_rate: number | null;
}

// One entry of `form` of GET /api/me/stats: an abandoned battle is never in it.
export type FormOutcome = Exclude<VersusOutcome, 'abandoned'>;

// One row of GET /api/me/versus. `rounds` and `rounds_max` are the caller's score and the maximum per round.
export interface VersusRow {
    id: number;
    opponent: Player;
    my_total: number;
    opponent_total: number;
    outcome: VersusOutcome;
    reason: VersusReason | null;
    finished_at: string | null;
    rounds: Record<RoundKey, number>;
    rounds_max: Record<RoundKey, number>;
}
