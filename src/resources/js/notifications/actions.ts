import { errorMessage, status } from '../api';
import { push } from '../composables/toasts';
import { useFriends } from '../stores/friends';
import { useVersus } from '../stores/versus';
import type { AppNotification } from '../types';

// What the action buttons of a notification do. The server says which actions a row offers (`actions`, a list of keys);
// a runner is found by `<type>:<action>`. This is the only client file that knows notification types: the list and the
// bell show whatever has a label here, so a new type with actions needs its runners here and no change there.
// Lazy: only stores/notifications and the bell import it (it brings the friends and versus stores with it).

/** `done`: the server took the answer. `gone`: what the row asks about is no longer open. `failed`: it may be tried again. */
export type ActionResult = 'done' | 'gone' | 'failed';

interface Runner {
    label: string;
    run(n: AppNotification): Promise<ActionResult>;
}

/** Accept or decline of a friend request, through the calls the Friends page makes; the badge follows the server. */
async function answerRequest(n: AppNotification, action: 'accept' | 'decline'): Promise<ActionResult> {
    const friends = useFriends();
    try {
        await friends[action](Number(n.data.request_id));
    } catch (e) {
        if (status(e) !== 404) {
            push(errorMessage(e, 'Could not answer the request. Try again.'), 'error');
            return 'failed';
        }
        void friends.refreshCount();
        return 'gone';
    }
    void friends.refreshCount();
    return 'done';
}

/** Accept or decline of a versus invite, through the versus store (which toasts a refusal and enters the battle). */
async function answerInvite(n: AppNotification, action: 'accept' | 'decline'): Promise<ActionResult> {
    const result = await useVersus()[action](Number(n.data.invite_id));
    if (result.ok) return 'done';
    return result.status === 404 || result.status === 409 ? 'gone' : 'failed';
}

export const runners: Record<string, Runner> = {
    'friend_request:accept': { label: 'Accept', run: (n) => answerRequest(n, 'accept') },
    'friend_request:decline': { label: 'Decline', run: (n) => answerRequest(n, 'decline') },
    'invite:accept': { label: 'Accept', run: (n) => answerInvite(n, 'accept') },
    'invite:decline': { label: 'Decline', run: (n) => answerInvite(n, 'decline') },
};

/** The text of each action button, by the same key as its runner. */
export const labels: Record<string, string> = Object.fromEntries(Object.entries(runners).map(([key, runner]) => [key, runner.label]));
