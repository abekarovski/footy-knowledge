<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { errorMessage, status } from '../api';
import { fieldErrors } from '../composables/fieldErrors';
import { push } from '../composables/toasts';
import { onUserEvent, onUserSubscribed } from '../realtime';
import { useConfirm } from '../stores/confirm';
import { useFriends } from '../stores/friends';
import { useVersus } from '../stores/versus';
import type { FriendRequest, Player } from '../types';
import BaseButton from '../ui/BaseButton.vue';
import Skeleton from '../ui/Skeleton.vue';
import AccountField from './account/AccountField.vue';

// The Friends page (/friends, inside the app shell): two tabs. Friends lists the player's friends (name and player id;
// the name block is the link `friend-link` to the friend's profile, /friends/<id>),
// each with three icon buttons: Battle sends the versus challenge of /versus (stores/versus.ts, the friend's id) and
// keeps the player here, where the shell's invite banner shows the outgoing invite and a refusal shows under that
// friend's row; Battle history opens /versus/history filtered to the friend (`?opponent=<id>`); Remove drops the friend
// after a confirm. Requests has the form to send a request to an email or a player id, the incoming
// requests (Accept, Decline) and the outgoing ones (Cancel). `/friends?tab=requests` (a friend request notification's
// link) selects Requests; a tab chosen by hand drops the query, so the same link works again.
//
// Reading the lists (on open and on Try again) sets the nav badge to the number of Incoming requests
// (stores/friends.ts); after that Accept, Decline and a send that accepted a request listed under Incoming lower it by
// one, and a send that accepted a request not listed there reads the count again.
//
// The lists are live: every `friends.changed` on the player's channel (a request sent, accepted, declined or cancelled,
// a friend removed, by either player) and every join of the channel after a drop reads them again, quietly: no
// skeleton, and the tab, the form, the busy rows and a Battle refusal stay. A read that fails keeps the lists. An
// Accept or Cancel the API no longer finds (404: answered elsewhere, or the other player accepted it) re-reads the
// friend list, so a friendship made meanwhile shows even without the event.

const friends = useFriends();
const confirm = useConfirm();
const versus = useVersus();
const route = useRoute();
const router = useRouter();

type Tab = 'friends' | 'requests';
const TABS: { key: Tab; label: string }[] = [
    { key: 'friends', label: 'Friends' },
    { key: 'requests', label: 'Requests' },
];
const ids = { tab: useId(), incoming: useId(), outgoing: useId() };

const tab = ref<Tab>('friends');
const list = ref<Player[] | null>(null);
const incoming = ref<FriendRequest[]>([]);
const outgoing = ref<FriendRequest[]>([]);
const failed = ref(false);
const loading = computed(() => list.value === null && !failed.value);

const target = ref('');
const error = ref('');
const sending = ref(false);
/**
 * Rows whose action is in flight, keyed "respond:<request id>" (one key for Accept and Decline, valued with the one in
 * flight), "cancel:<request id>", "remove:<user id>" and "battle:<user id>".
 */
const busy = ref<Record<string, string>>({});
/** The refusal of the last Battle click (the server's message), shown under that friend's row; one at a time. */
const battleError = ref<{ id: number; message: string } | null>(null);

/** A read of the lists is in flight: there is one at a time. */
let reading = false;
/** The lists may have changed since the read in flight was asked for: it is followed by one more. */
let again = false;
/** Counts the player's own changes to the lists on screen: an answer asked for before one may predate it. */
let edits = 0;

/**
 * Reads the three lists and sets the badge from Incoming. A call while a read is in flight makes that one read once more
 * when it has answered, however many calls come; so does a change the player made meanwhile, whose answer is then
 * dropped (it could bring an answered request back). A read that fails keeps what is on screen; with nothing on screen
 * the page offers Try again.
 */
async function reload(): Promise<void> {
    if (reading) {
        again = true;
        return;
    }
    reading = true;
    do {
        again = false;
        const since = friends.mark();
        const asked = edits;
        try {
            const [players, requests] = await Promise.all([friends.list(), friends.requests()]);
            if (asked !== edits) {
                again = true;
                continue;
            }
            incoming.value = requests.incoming;
            outgoing.value = requests.outgoing;
            list.value = players;
            friends.set(requests.incoming.length, since);
        } catch {
            // The lists on screen stay.
        }
    } while (again);
    reading = false;
    failed.value = list.value === null;
}

/** The first read and Try again: the skeleton until it answers. */
function load(): void {
    failed.value = false;
    list.value = null;
    void reload();
}

let stops: (() => void)[] = [];

onMounted(() => {
    // The call onUserSubscribed makes at once on a channel joined already (a microtask) is skipped: the first read is
    // starting. Every later join reads again: what changed before it, or while the socket was down, no event announced.
    let atOnce = true;
    stops = [
        onUserEvent('friends.changed', () => void reload()),
        onUserSubscribed(() => {
            if (!atOnce) void reload();
        }),
    ];
    queueMicrotask(() => (atOnce = false));
    load();
});

onBeforeUnmount(() => stops.forEach((off) => off()));

watch(
    () => route.query.tab,
    (query) => {
        if (query === 'requests') tab.value = 'requests';
    },
    { immediate: true },
);

function select(key: Tab, focus = false): void {
    tab.value = key;
    if (route.query.tab !== undefined) void router.replace({ path: '/friends' });
    if (focus) document.getElementById(`${ids.tab}-${key}`)?.focus();
}

/** Arrow keys, Home and End move between the two tabs and select (roving tabindex). */
function onKeydown(event: KeyboardEvent, index: number): void {
    const moves: Record<string, number> = {
        ArrowRight: index + 1,
        ArrowDown: index + 1,
        ArrowLeft: index - 1,
        ArrowUp: index - 1,
        Home: 0,
        End: TABS.length - 1,
    };
    const to = moves[event.key];
    if (to === undefined) return;
    event.preventDefault();
    select(TABS[(to + TABS.length) % TABS.length].key, true);
}

/** Re-reads the friend list after a 404 that may stand for a friendship made meanwhile; a failed read keeps the list. */
async function refreshFriends(): Promise<void> {
    try {
        list.value = await friends.list();
    } catch {
        // The list on screen stays; a reload reads it again.
    }
}

/** Adds a friend in the API's order (name, then id). */
function addFriend(player: Player): void {
    const rest = (list.value ?? []).filter((p) => p.id !== player.id);
    list.value = [...rest, player].sort((a, b) => a.name.localeCompare(b.name) || a.id - b.id);
}

/**
 * Runs one row action, busy while it runs: 'done', 'gone' (a 404: the request or the friendship is gone already, so
 * its row goes too) or 'failed'. Every failure shows the API's message as an error toast.
 */
async function act(key: string, run: () => Promise<unknown>, fallback: string, what = key): Promise<'done' | 'gone' | 'failed'> {
    if (busy.value[key]) return 'failed';
    busy.value[key] = what;
    try {
        await run();
        return 'done';
    } catch (e) {
        push(errorMessage(e, fallback), 'error');
        return status(e) === 404 ? 'gone' : 'failed';
    } finally {
        delete busy.value[key];
    }
}

async function send(): Promise<void> {
    if (sending.value) return;
    sending.value = true;
    error.value = '';
    try {
        const since = friends.mark();
        const request = await friends.send(target.value);
        target.value = '';
        edits++;
        if (request.status === 'accepted') {
            // A request listed under Incoming was counted with the list: one less. One the list does not hold (not read
            // yet, or the live read took it away already) may or may not be in the badge: the server's number.
            const listed = incoming.value.some((r) => r.user.id === request.user.id);
            incoming.value = incoming.value.filter((r) => r.user.id !== request.user.id);
            addFriend(request.user);
            if (listed) friends.lower(since);
            else void friends.refreshCount();
            push(`You are now friends with ${request.user.name}.`, 'success');
        } else {
            outgoing.value = [request, ...outgoing.value.filter((r) => r.id !== request.id)];
            push('Request sent.', 'success');
        }
    } catch (e) {
        const fields = fieldErrors(e);
        error.value = fields.player ?? fields.email ?? fields.user_id ?? '';
        if (!error.value) push(errorMessage(e, 'Could not send the request. Try again.'), 'error');
    } finally {
        sending.value = false;
    }
}

/**
 * Accept or Decline an incoming request; both buttons of the row are locked while either runs. Its row goes (on a 404
 * too: it is no longer pending) and the badge drops; a 404 re-reads the friend list (it may be accepted elsewhere). The
 * live read may have taken the row away before this answer came: it has set the badge from the server's list then.
 */
async function respond(request: FriendRequest, action: 'accept' | 'decline'): Promise<void> {
    const run = () => (action === 'accept' ? friends.accept(request.id) : friends.decline(request.id));
    const since = friends.mark();
    const result = await act(`respond:${request.id}`, run, 'Could not answer the request. Try again.', action);
    if (result === 'failed') return;
    edits++;
    if (incoming.value.some((r) => r.id === request.id)) {
        incoming.value = incoming.value.filter((r) => r.id !== request.id);
        friends.lower(since);
    }
    if (result === 'gone') return refreshFriends();
    if (action === 'accept') {
        addFriend(request.user);
        push(`You are now friends with ${request.user.name}.`, 'success');
    } else {
        push('Request declined.', 'success');
    }
}

async function cancel(request: FriendRequest): Promise<void> {
    const result = await act(`cancel:${request.id}`, () => friends.cancel(request.id), 'Could not cancel the request. Try again.');
    if (result === 'failed') return;
    edits++;
    outgoing.value = outgoing.value.filter((r) => r.id !== request.id);
    if (result === 'done') push('Request cancelled.', 'success');
    else await refreshFriends();
}

/** Challenges the friend to a battle (by player id, a string as the API wants it); the player stays on this page. */
async function battle(player: Player): Promise<void> {
    const key = `battle:${player.id}`;
    if (busy.value[key]) return;
    busy.value[key] = 'battle';
    battleError.value = null;
    try {
        const result = await versus.challenge(String(player.id));
        if (!result.ok) battleError.value = { id: player.id, message: result.message };
    } finally {
        delete busy.value[key];
    }
}

function history(player: Player): void {
    void router.push({ path: '/versus/history', query: { opponent: String(player.id) } });
}

async function remove(player: Player): Promise<void> {
    if (!(await confirm.ask(`Remove ${player.name} from your friends?`, 'Remove'))) return;
    const result = await act(`remove:${player.id}`, () => friends.remove(player.id), 'Could not remove the friend. Try again.');
    if (result === 'failed') return;
    edits++;
    list.value = (list.value ?? []).filter((p) => p.id !== player.id);
    if (battleError.value?.id === player.id) battleError.value = null;
    if (result === 'done') push(`${player.name} is no longer your friend.`, 'success');
}
</script>

<template>
    <div class="fr">
        <h1 class="fr-title t-display">Friends</h1>

        <div class="fr-tabs" role="tablist" aria-label="Friends">
            <button
                v-for="(t, i) in TABS"
                :id="`${ids.tab}-${t.key}`"
                :key="t.key"
                type="button"
                role="tab"
                class="fr-tab t-display"
                :aria-selected="tab === t.key ? 'true' : 'false'"
                :aria-controls="loading || failed ? undefined : `${ids.tab}-${t.key}-panel`"
                :tabindex="tab === t.key ? 0 : -1"
                @click="select(t.key)"
                @keydown="onKeydown($event, i)"
            >
                {{ t.label }}
            </button>
        </div>

        <div v-if="failed" class="fr-retry">
            <p class="fr-retry-text">Something went wrong</p>
            <BaseButton variant="secondary" icon="RotateCcw" @click="load">Try again</BaseButton>
        </div>

        <div v-else-if="loading" class="fr-card" data-testid="loading" aria-busy="true">
            <Skeleton v-for="i in 3" :key="i" shape="block" height="56px" />
        </div>

        <template v-else>
            <div
                :id="`${ids.tab}-friends-panel`"
                class="fr-card"
                role="tabpanel"
                :aria-labelledby="`${ids.tab}-friends`"
                v-show="tab === 'friends'"
            >
                <ul v-if="list?.length" class="fr-list">
                    <li v-for="p in list" :key="p.id" class="fr-row">
                        <RouterLink :to="`/friends/${p.id}`" class="fr-who fr-link" data-testid="friend-link">
                            <span class="fr-name">{{ p.name }}</span>
                            <span class="fr-text">Player id {{ p.id }}</span>
                        </RouterLink>
                        <span class="fr-actions">
                            <BaseButton
                                size="sm"
                                variant="secondary"
                                icon="Swords"
                                :aria-label="`Battle ${p.name}`"
                                :busy="!!busy[`battle:${p.id}`]"
                                @click="battle(p)"
                            />
                            <BaseButton size="sm" variant="secondary" icon="History" :aria-label="`Battle history with ${p.name}`" @click="history(p)" />
                            <BaseButton
                                size="sm"
                                variant="secondary"
                                icon="Trash2"
                                class="fr-remove"
                                :aria-label="`Remove ${p.name}`"
                                :busy="!!busy[`remove:${p.id}`]"
                                @click="remove(p)"
                            />
                        </span>
                        <p v-if="battleError?.id === p.id" class="fr-error" role="alert" data-testid="battle-error">{{ battleError.message }}</p>
                    </li>
                </ul>
                <p v-else class="fr-text">No friends yet. Send a request from Requests.</p>
            </div>

            <div :id="`${ids.tab}-requests-panel`" class="fr fr-panel" role="tabpanel" :aria-labelledby="`${ids.tab}-requests`" v-show="tab === 'requests'">
                <form class="fr-card" novalidate @submit.prevent="send">
                    <AccountField v-model="target" label="Email or player id" autocomplete="off" :error="error" @input="error = ''" />
                    <BaseButton type="submit" :busy="sending">Send request</BaseButton>
                </form>

                <section class="fr-card" :aria-labelledby="ids.incoming">
                    <h2 :id="ids.incoming" class="fr-h t-display">Incoming</h2>
                    <ul v-if="incoming.length" class="fr-list">
                        <li v-for="r in incoming" :key="r.id" class="fr-row">
                            <span class="fr-who">
                                <span class="fr-name">{{ r.user.name }}</span>
                                <span class="fr-text">Player id {{ r.user.id }}</span>
                            </span>
                            <span class="fr-actions">
                                <BaseButton
                                    size="sm"
                                    :busy="busy[`respond:${r.id}`] === 'accept'"
                                    :disabled="busy[`respond:${r.id}`] === 'decline'"
                                    @click="respond(r, 'accept')"
                                >
                                    Accept<span class="sr-only"> {{ r.user.name }}</span>
                                </BaseButton>
                                <BaseButton
                                    size="sm"
                                    variant="secondary"
                                    :busy="busy[`respond:${r.id}`] === 'decline'"
                                    :disabled="busy[`respond:${r.id}`] === 'accept'"
                                    @click="respond(r, 'decline')"
                                >
                                    Decline<span class="sr-only"> {{ r.user.name }}</span>
                                </BaseButton>
                            </span>
                        </li>
                    </ul>
                    <p v-else class="fr-text">No incoming requests.</p>
                </section>

                <section class="fr-card" :aria-labelledby="ids.outgoing">
                    <h2 :id="ids.outgoing" class="fr-h t-display">Outgoing</h2>
                    <ul v-if="outgoing.length" class="fr-list">
                        <li v-for="r in outgoing" :key="r.id" class="fr-row">
                            <span class="fr-who">
                                <span class="fr-name">{{ r.user.name }}</span>
                                <span class="fr-text">Player id {{ r.user.id }}</span>
                            </span>
                            <BaseButton size="sm" variant="secondary" :busy="!!busy[`cancel:${r.id}`]" @click="cancel(r)">
                                Cancel<span class="sr-only"> the request to {{ r.user.name }}</span>
                            </BaseButton>
                        </li>
                    </ul>
                    <p v-else class="fr-text">No outgoing requests.</p>
                </section>
            </div>
        </template>
    </div>
</template>

<style scoped>
@layer kit {
    /* Rules repeat those of pages/Account.vue and pages/Leaderboard.vue where they fit: identical CSS text gzips to
       almost nothing (budget.spec.ts). */
    .fr {
        display: grid;
        gap: 20px;
        max-width: 640px;
        margin: 0 auto;
    }

    /* The Requests panel nests .fr: auto margins on a grid item would shrink it to its content. */
    .fr-panel {
        margin: 0;
    }

    .fr-card,
    .fr-list {
        display: grid;
        gap: 12px;
    }

    .fr-card {
        padding: 14px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .fr-title {
        margin: 0;
        font-size: var(--fs-40);
        font-weight: 900;
    }

    .fr-h {
        margin: 0;
        font-size: var(--fs-28);
    }

    .fr-text {
        margin: 0;
        color: var(--c-mute);
        overflow-wrap: anywhere;
    }

    .fr-tabs {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 4px;
        padding: 4px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-tile);
        background: var(--c-night-2);
    }

    .fr-tab {
        min-height: 48px;
        margin: 0;
        border: 0;
        border-radius: var(--r-chip);
        background: transparent;
        color: var(--c-mute);
        font-size: var(--fs-20);
        cursor: pointer;
    }

    .fr-tab[aria-selected='true'] {
        background: var(--c-floodlight);
        color: var(--c-night);
    }

    .fr-list {
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .fr-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 8px 12px;
    }

    .fr-who {
        display: grid;
        flex: 1 1 140px;
        min-width: 0;
    }

    .fr-name {
        font-weight: 600;
        overflow-wrap: anywhere;
    }

    .fr-link {
        min-height: 48px;
        align-content: center;
        color: inherit;
        text-decoration: none;
    }

    .fr-link .fr-name {
        color: var(--c-you);
    }

    .fr-actions {
        display: flex;
        gap: 8px;
    }

    /* Remove's trash icon draws in the button's ink (currentColor). Two classes beat BaseButton's variant class. */
    .fr-actions .fr-remove {
        --btn-ink: var(--c-red);
    }

    .fr-error {
        flex-basis: 100%;
        margin: 0;
        color: var(--c-red);
        font-size: var(--fs-14);
        font-weight: 600;
    }

    .fr-retry {
        display: grid;
        justify-items: center;
        gap: 16px;
        padding: 32px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .fr-retry-text {
        margin: 0;
        font: 800 italic var(--fs-28) / 1.1 var(--font-display);
        text-transform: uppercase;
    }
}
</style>
