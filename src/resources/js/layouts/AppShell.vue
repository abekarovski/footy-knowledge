<script setup lang="ts">
import { computed, defineAsyncComponent, onBeforeUnmount, onMounted, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import NotificationsBell from '../components/NotificationsBell.vue';
import { onUserEvent, onUserSubscribed, startRealtime, stopRealtime } from '../realtime';
import { useAuth } from '../stores/auth';
import { useFriends } from '../stores/friends';
import { useNotifications } from '../stores/notifications';
import { useVersus } from '../stores/versus';
import Icon, { type IconName } from '../ui/Icon.vue';

// The frame of every screen of a player, account or guest: a top bar, one <nav> (a bottom bar below 1024 px, a left
// rail from 1024 px) and the page. The match (/play and /games/:key/play, route meta `match`) has no top bar and no
// bottom bar and brings its own <main>; from 1024 px it keeps the rail. For an account the top bar and the match's HUD
// have the notifications bell. Friends is the fifth nav link: its badge shows the incoming friend requests, read when
// the shell mounts (app load, refresh, after login), read again on every `friends.changed` on the player's channel (a
// request or a friendship changed, whichever player did it) and on every join of that channel, the first included (what
// changed before a join or while the socket was down sent its event to nobody), and lowered by the player's own answers
// on the Friends page. The Account page (/account: the name, the Sound switch, the Live connection row and "Log out")
// is no nav link: it is reached from the account button in the top bar, right of the bell (accounts only, not on the
// match).
//
// A guest gets the first four links (no Friends) and, in the bell's place in the top bar, the link "Sign up to save
// your score" to /register, and no account button. Nothing account-bound runs for a guest: no friends count, no realtime connection, no
// notifications store and no versus.
//
// The shell is also where the realtime connection lives: it opens once the account is known and closes when the
// player is gone (logout, deleted account) or the shell unmounts. This chunk is lazy, so the connection, the
// notifications store and the bell stay out of the entry and the guest pages (e2e/budget.spec.ts).
//
// Versus mode lives here too: with the account known the shell reads the open invite and the battle in progress
// (stores/versus), follows `versus.invite` and `versus.duel` on the player's channel and beats while a battle runs. A
// battle in progress takes the player to /versus/play from any screen of the shell (a reload, a reopened tab). The
// invite banner is on every route of the shell, the match included, and loads as its own chunk when an invite is open.
// It is not rendered while the notifications list is open: fixed at the top above the sheet, it would cover the first
// rows, and the invite's row there has Accept and Decline itself. Closing the list shows it again.

const route = useRoute();
const router = useRouter();
const auth = useAuth();
const notifications = useNotifications();
const friends = useFriends();
const versus = useVersus();

const InviteBanner = defineAsyncComponent(() => import('../kit/InviteBanner.vue'));

/** A signed-in account, not a guest: the friends count, realtime, the bell and versus are for accounts only. */
const isAccount = computed(() => auth.user?.guest === false);

onMounted(() => {
    if (isAccount.value) void friends.loadCount();
});

let stopVersus: (() => void) | null = null;

function startVersus(id: number): void {
    stopVersus?.();
    // Listen first: an event between the read and the listener would be lost.
    stopVersus = versus.listen();
    void versus.load().then((duel) => {
        if (auth.user?.id !== id || duel?.status !== 'active' || route.name === 'versus-play') return;
        void router.replace('/versus/play');
    });
}

function endVersus(): void {
    stopVersus?.();
    stopVersus = null;
    versus.stopBeat();
    versus.reset();
}

watch(
    () => (isAccount.value ? auth.user?.id : undefined),
    (id) => {
        if (id === undefined) {
            notifications.stop();
            stopRealtime();
            endVersus();
        } else {
            startRealtime(id);
            notifications.start(id);
            startVersus(id);
        }
    },
    { immediate: true },
);

// `session.ended`: the player's other sessions were ended (Log out other devices, a password change), and this tab may
// be one of them. It asks the server with its own session: a 401 logs this device out through the interceptor in
// app.ts (the auth state is forgotten, this watch stops realtime, the player lands on the login page); the device
// that made the change still has its session and stays.
const stopSessionEnded = onUserEvent('session.ended', () => void auth.checkSession());

// A friend request or a friendship that changes reads the Friends badge's count again (the server's number). The Friends
// page reads its own lists on the same event.
const stopChanged = onUserEvent('friends.changed', () => void friends.refreshCount());

// Every join of the channel: what changed between the mount's read and the first join, or while the socket was down,
// sent its event to nobody.
const stopJoined = onUserSubscribed(() => void friends.refreshCount());

onBeforeUnmount(() => {
    stopSessionEnded();
    stopChanged();
    stopJoined();
    notifications.stop();
    stopRealtime();
    endVersus();
});

/** The open invite's banner: "outgoing" for the challenger (a waiting state with Cancel), "incoming" for the invited player. */
const banner = computed(() => {
    const invite = versus.invite;
    if (invite?.status !== 'pending') return null;
    const outgoing = invite.role === 'challenger';
    return { variant: outgoing ? ('outgoing' as const) : ('incoming' as const), name: outgoing ? invite.opponent.name : invite.challenger.name, until: invite.expires_at_ms };
});

const match = computed(() => route.meta.match === true);
// Browsers without view transitions fade the page with a Vue <Transition> instead.
const fallback = typeof document.startViewTransition !== 'function';

// `section`: the link is current on its own path and every path under it (Games on /games/quickfire/leaderboard);
// the others only on their own path, as RouterLink marks them. `account`: not in a guest's nav.
const allLinks: { to: string; label: string; icon: IconName; section?: boolean; account?: boolean }[] = [
    { to: '/', label: 'Home', icon: 'Home' },
    { to: '/games', label: 'Games', icon: 'LayoutGrid', section: true },
    { to: '/leaderboard', label: 'Leaderboard', icon: 'Trophy' },
    { to: '/stats', label: 'Stats', icon: 'History' },
    { to: '/friends', label: 'Friends', icon: 'Users', account: true },
];
const links = computed(() => (auth.user?.guest ? allLinks.filter((l) => !l.account) : allLinks));

/** The Friends link's accessible name with the badge's count in it ("Friends, 3 pending requests"); none without one. */
const friendsName = computed(() => {
    const n = friends.incoming;
    return n ? `Friends, ${n} pending ${n === 1 ? 'request' : 'requests'}` : undefined;
});

function current(l: (typeof allLinks)[number], exact: boolean): 'page' | undefined {
    const on = l.section ? route.path === l.to || route.path.startsWith(`${l.to}/`) : exact;
    return on ? 'page' : undefined;
}
</script>

<template>
    <div class="shell" :class="[match ? 'floodlit-dim shell--match' : 'floodlit']">
        <nav class="shell-nav" data-testid="app-nav" aria-label="Main">
            <RouterLink v-for="l in links" :key="l.to" v-slot="{ href, navigate, isExactActive }" :to="l.to" custom>
                <a
                    :href="href"
                    class="shell-item"
                    :aria-current="current(l, isExactActive)"
                    :aria-label="l.to === '/friends' ? friendsName : undefined"
                    @click="navigate"
                >
                    <Icon :name="l.icon" :size="24" />
                    <span class="shell-label">{{ l.label }}</span>
                    <span v-if="l.to === '/friends' && friends.incoming" class="shell-badge t-number" data-testid="friends-badge" aria-hidden="true">{{
                        friends.incoming
                    }}</span>
                </a>
            </RouterLink>
        </nav>

        <header v-if="!match" class="shell-top">
            <template v-if="isAccount">
                <NotificationsBell />
                <RouterLink to="/account" class="shell-account" data-testid="nav-account" aria-label="Account">
                    <Icon name="User" :size="24" />
                </RouterLink>
            </template>
            <RouterLink v-else-if="auth.user?.guest" to="/register" class="shell-signup" data-testid="nav-signup">Sign up to save your score</RouterLink>
        </header>

        <InviteBanner
            v-if="banner && !notifications.open"
            :variant="banner.variant"
            :name="banner.name"
            :expires-at-ms="banner.until"
            :offset="versus.offset"
            :busy="versus.busy"
            @accept="versus.accept()"
            @decline="versus.decline()"
            @cancel="versus.cancel()"
        />

        <component :is="match ? 'div' : 'main'" class="shell-page">
            <RouterView v-slot="{ Component }">
                <Transition v-if="fallback" name="shell-fade" mode="out-in">
                    <div :key="String(route.name)">
                        <component :is="Component" />
                    </div>
                </Transition>
                <component :is="Component" v-else />
            </RouterView>
        </component>
    </div>
</template>

<style scoped>
@layer kit {
    .shell {
        --nav-h: 64px;
        --rail-w: 112px;
        /* The room the invite banner leaves at the top right: bell 48 + gap 8 + account button 48 + gap 8. */
        --invite-right: 112px;
        min-height: 100dvh;
    }

    /* The match has no top bar: the banner stays where it was. */
    .shell--match {
        --invite-right: 56px;
    }

    /* Below 480 px the bell and the account button leave too little room beside them (184 px at 320 px): the banner goes
       under the top bar (48 px + 8 px) and takes the width. */
    @media (max-width: 479px) {
        .shell:not(.shell--match) {
            --invite-top: 56px;
            --invite-right: 0px;
        }
    }

    /* Bottom bar below 1024 px: on the bottom edge, above the home indicator. */
    .shell-nav {
        position: fixed;
        z-index: 20;
        right: 0;
        bottom: 0;
        left: 0;
        display: flex;
        padding: 0 env(safe-area-inset-right) env(safe-area-inset-bottom) env(safe-area-inset-left);
        border-top: 1px solid var(--c-line);
        background: var(--c-night-2);
        /* Its own transition group: the bar stays put while the page changes. */
        view-transition-name: app-nav;
    }

    .shell--match .shell-nav {
        display: none;
    }

    .shell-item {
        position: relative;
        flex: 1 1 0;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 2px;
        min-height: var(--nav-h);
        margin: 0;
        /* Five items (a guest: four) share the bar; an item is never narrower than its label. */
        padding: 6px 2px;
        border: 0;
        border-radius: 0;
        background: transparent;
        color: var(--c-mute);
        font: 600 var(--fs-12) / 1.1 var(--font-text);
        text-decoration: none;
        cursor: pointer;
    }

    .shell-item[aria-current='page'] {
        color: var(--c-floodlight);
    }

    .shell-label {
        white-space: nowrap;
    }

    /* The incoming request count on the Friends icon's top right corner. */
    .shell-badge {
        position: absolute;
        top: 4px;
        left: calc(50% + 4px);
        min-width: 20px;
        padding: 2px 5px;
        border-radius: var(--r-chip);
        background: var(--c-floodlight);
        color: var(--c-night);
        font-size: var(--fs-12);
        text-align: center;
    }

    /* The top bar: the notifications bell and the account button (a guest: the sign-up link) at the right, in the flow
       above the page. Its own transition group, like the nav: the bar stays put while the page changes. */
    .shell-top {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        gap: 8px;
        padding: max(8px, env(safe-area-inset-top)) max(12px, env(safe-area-inset-right)) 0 max(12px, env(safe-area-inset-left));
        view-transition-name: app-top;
    }

    /* The round account button next to the bell: the bell's look (line border, Night 2, chalk), round. */
    .shell-account {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex: none;
        width: 48px;
        height: 48px;
        border: 1px solid var(--c-line);
        border-radius: 50%;
        background: var(--c-night-2);
        color: var(--c-chalk);
        text-decoration: none;
        -webkit-tap-highlight-color: transparent;
    }

    .shell-account[aria-current='page'] {
        border-color: var(--c-floodlight);
        color: var(--c-floodlight);
    }

    .shell-signup {
        display: inline-flex;
        align-items: center;
        min-height: 48px;
        padding: 0 16px;
        border: 1px solid var(--c-floodlight);
        border-radius: var(--r-tile);
        color: var(--c-floodlight);
        font: 600 var(--fs-14) / 1.2 var(--font-text);
        text-decoration: none;
        white-space: nowrap;
    }

    /* Room for the bar. */
    .shell-page {
        max-width: 960px;
        margin: 0 auto;
        padding: 8px max(16px, env(safe-area-inset-right)) calc(var(--nav-h) + env(safe-area-inset-bottom) + 24px)
            max(16px, env(safe-area-inset-left));
    }

    /* The match page brings its own <main> and layout. */
    .shell--match .shell-page {
        max-width: none;
        margin: 0;
        padding: 0;
    }

    .shell-fade-enter-active,
    .shell-fade-leave-active {
        transition: opacity var(--dur-quick) var(--ease-out);
    }

    .shell-fade-enter-from,
    .shell-fade-leave-to {
        opacity: 0;
    }

    /* Left rail from 1024 px, on every page of the shell and on the match. */
    @media (min-width: 1024px) {
        .shell {
            padding-left: var(--rail-w);
        }

        .shell-nav,
        .shell--match .shell-nav {
            top: 0;
            right: auto;
            bottom: 0;
            display: flex;
            flex-direction: column;
            justify-content: flex-start;
            gap: 4px;
            width: var(--rail-w);
            padding: 24px 8px 24px max(8px, env(safe-area-inset-left));
            border-top: 0;
            border-right: 1px solid var(--c-line);
        }

        .shell-item {
            flex: 0 0 auto;
            min-height: 72px;
            border-radius: var(--r-tile);
        }

        .shell-item:hover {
            background: var(--c-line);
        }

        .shell-top {
            padding: 16px 24px 0;
        }

        .shell-page {
            padding-bottom: 32px;
            padding-top: 8px;
        }

        .shell--match .shell-page {
            padding: 0;
        }
    }
}
</style>
