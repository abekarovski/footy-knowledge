<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useId } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { api, errorMessage, status } from '../api';
import InstallApp from '../components/InstallApp.vue';
import LegalLinks from '../components/LegalLinks.vue';
import { fieldErrors } from '../composables/fieldErrors';
import { push } from '../composables/toasts';
import {
    GOOGLE_REDIRECT,
    googleConfirmToast,
    googleEnabled,
    googleLinked,
    saveEmailDraft,
    startGoogleLink,
    takeEmailDraft,
} from '../google';
import { liveState, type LiveState } from '../realtime';
import { useAuth } from '../stores/auth';
import { useConfirm } from '../stores/confirm';
import { useGame } from '../stores/game';
import { useSettings } from '../stores/settings';
import BaseButton from '../ui/BaseButton.vue';
import AccountField from './account/AccountField.vue';

// The Account page (/account, inside the app shell): the player's name, email and player id (a friend request goes to
// the email or the id), forms to change the name, the email and the password, "Log out other devices", the Sound
// switch, the Live connection row (the websocket's state and a "Test" button that sends the player a test
// notification, which arrives in the bell over the websocket), Install app (components/InstallApp.vue), Log out,
// Delete account and, last, the links to the privacy policy and the terms (components/LegalLinks.vue). Every form:
// field errors (the first 422 message of each field) under the field, a success toast, the submit button busy while
// saving, any other failure as an error toast. The API is /api/account/* (stores/auth.ts).
// An account without a password (made with Google) has no "Current password" field: the email, password and delete
// forms link to "Confirm with Google" instead, the server's round trip that comes back as /account?google=<code>
// (a toast, then the query is cleared), and the password form sets a first password. The Email form's link keeps
// the typed email in sessionStorage (google.ts saveEmailDraft; never a password) and the page puts it back after
// ?google=confirmed; every mount takes the draft away. With Google sign-in off, those three forms give way to a
// note; the name form and "Log out other devices" stay.
// The Google section (Google sign-in on only) shows once GET /api/account/google answers: "Linked to Google.", or for
// a password account the current password and "Link Google" (POST /api/account/google-link, then the server's Google
// round trip, back as /account?google=linked|taken|link_cancelled|link_failed|link_expired|already_linked). Google-only accounts
// are always linked. Link Google empties the password field before it leaves for Google. A page the browser restores
// from the back-forward cache (Back on Google's page; pageshow with persisted) gets Link Google ready again and drops
// the email draft of a round trip that never came back.

const auth = useAuth();
const game = useGame();
const settings = useSettings();
const confirm = useConfirm();
const router = useRouter();
const route = useRoute();

/** False only for an account without a password (has_password false). */
const hasPassword = computed(() => auth.user?.has_password !== false);

const ids = {
    profile: useId(),
    name: useId(),
    email: useId(),
    password: useId(),
    google: useId(),
    devices: useId(),
    sound: useId(),
    live: useId(),
    delete: useId(),
    legal: useId(),
};
/** The ids of the errors under the "Confirm with Google" links and "Link Google" (accounts without a password). */
const googleErrorIds = { email: useId(), password: useId(), google: useId(), delete: useId() };

type Form = 'name' | 'email' | 'password' | 'google' | 'devices' | 'delete';
const busy = ref<Record<Form, boolean>>({ name: false, email: false, password: false, google: false, devices: false, delete: false });
const errors = ref<Record<Form, Record<string, string>>>({ name: {}, email: {}, password: {}, google: {}, devices: {}, delete: {} });
const loggingOut = ref(false);

const name = ref(auth.user?.name ?? '');
const email = ref(auth.user?.email ?? '');
const emailPassword = ref('');
const currentPassword = ref('');
const newPassword = ref('');
const newPasswordAgain = ref('');
const deletePassword = ref('');
const linkPassword = ref('');
/** The Link Google 422 (no current password, or already linked); under the button when there is no password field. */
const linkError = computed(() => errors.value.google.current_password || errors.value.google.google || '');
/** Whether the account has a Google login; null until GET /api/account/google answers (or with Google sign-in off). */
const linked = ref<boolean | null>(null);

/** Back on Google's page can restore this page as it was left (the back-forward cache): Link Google still busy. */
function onPageShow(event: PageTransitionEvent): void {
    if (!event.persisted) return;
    busy.value.google = false;
    takeEmailDraft();
}

onBeforeUnmount(() => window.removeEventListener('pageshow', onPageShow));

onMounted(() => {
    window.addEventListener('pageshow', onPageShow);
    if (googleEnabled) void loadLinked();
    // Taken on every mount, so a round trip that never came back leaves nothing for a later one.
    const draft = takeEmailDraft();
    if (route.query.google === undefined) return;
    if (route.query.google === 'confirmed' && draft !== '') email.value = draft;
    const toast = googleConfirmToast(route.query.google);
    if (toast) push(toast.message, toast.kind);
    void router.replace({ query: {} });
});

async function loadLinked(): Promise<void> {
    try {
        linked.value = await googleLinked();
    } catch (e) {
        // A 401 is a logout while the read was in flight; anything else leaves the section out with a toast.
        if (status(e) !== 401) push('Could not load the Google link. Try again.', 'error');
    }
}

const LIVE_LABELS: Record<LiveState, string> = { connected: 'Connected', connecting: 'Connecting', offline: 'Offline' };
const liveLabel = computed(() => LIVE_LABELS[liveState.value]);

/** The proof event: the server stores a test notification and broadcasts it. No toast: the bell is the answer. */
async function sendTest(): Promise<void> {
    try {
        await api.post('/realtime/ping');
    } catch (e) {
        push(errorMessage(e, 'Could not send the test. Try again.'), 'error');
    }
}

function clear(form: Form, field: string): void {
    delete errors.value[form][field];
}

/** Runs one save: busy while it runs, field errors from a 422, an error toast for anything else. */
async function save(form: Form, run: () => Promise<void>, done: () => void, fallback: string): Promise<boolean> {
    if (busy.value[form]) return false;
    busy.value[form] = true;
    errors.value[form] = {};
    try {
        await run();
    } catch (e) {
        const fields = fieldErrors(e);
        errors.value[form] = fields;
        if (Object.keys(fields).length === 0) push(errorMessage(e, fallback), 'error');
        return false;
    } finally {
        busy.value[form] = false;
    }
    done();
    return true;
}

function saveName(): Promise<boolean> {
    return save(
        'name',
        () => auth.updateName(name.value),
        () => {
            name.value = auth.user?.name ?? name.value;
            push('Name saved.', 'success');
        },
        'Could not save. Try again.',
    );
}

function saveEmail(): Promise<boolean> {
    return save(
        'email',
        () => auth.updateEmail(email.value, hasPassword.value ? emailPassword.value : null),
        () => {
            email.value = auth.user?.email ?? email.value;
            emailPassword.value = '';
            // A draft left by a round trip the browser came back from without a reload (back button).
            takeEmailDraft();
            push('Email saved.', 'success');
        },
        'Could not save. Try again.',
    );
}

function savePassword(): Promise<boolean> {
    return save(
        'password',
        () => auth.updatePassword(hasPassword.value ? currentPassword.value : null, newPassword.value, newPasswordAgain.value),
        () => {
            currentPassword.value = '';
            newPassword.value = '';
            newPasswordAgain.value = '';
            push('Password changed. Your other devices are logged out.', 'success');
        },
        'Could not save. Try again.',
    );
}

function linkGoogle(): Promise<boolean> {
    return save(
        'google',
        () => startGoogleLink(hasPassword.value ? linkPassword.value : null),
        () => {
            // Busy until the browser has left for Google; the password is not kept for a page restored by Back.
            linkPassword.value = '';
            busy.value.google = true;
            window.location.assign(GOOGLE_REDIRECT);
        },
        'Could not link Google. Try again.',
    );
}

function logoutOtherDevices(): Promise<boolean> {
    return save(
        'devices',
        () => auth.logoutOtherDevices(),
        () => push('Your other devices are logged out.', 'success'),
        'Could not log out the other devices. Try again.',
    );
}

async function logout(): Promise<void> {
    loggingOut.value = true;
    try {
        await auth.logout();
    } catch {
        push('Could not log out. Try again.', 'error');
        return;
    } finally {
        loggingOut.value = false;
    }
    game.clear();
    await router.push({ name: 'login' });
}

async function deleteAccount(): Promise<void> {
    if (busy.value.delete) return;
    const ok = await confirm.ask(
        "Delete your account? Your games and scores are deleted with it. Battles stay in your opponents' history as Deleted player. This cannot be undone.",
        'Delete account',
    );
    if (!ok) return;
    const deleted = await save(
        'delete',
        () => auth.deleteAccount(hasPassword.value ? deletePassword.value : null),
        () => undefined,
        'Could not delete the account. Try again.',
    );
    if (!deleted) return;
    game.clear();
    push('Your account is deleted.', 'success');
    await router.push({ name: 'login' });
}
</script>

<template>
    <div class="acc">
        <h1 class="acc-h t-display">Account</h1>

        <section class="acc-card" :aria-labelledby="ids.profile">
            <h2 :id="ids.profile" class="acc-h t-display">Profile</h2>
            <p class="acc-name t-display" data-testid="account-name">{{ auth.user?.name }}</p>
            <p class="acc-text" data-testid="account-email">{{ auth.user?.email }}</p>
            <dl class="acc-text acc-id">
                <dt>Player id</dt>
                <dd data-testid="account-id">{{ auth.user?.id }}</dd>
            </dl>
        </section>

        <section class="acc-card" :aria-labelledby="ids.name">
            <h2 :id="ids.name" class="acc-h t-display">Name</h2>
            <form class="acc-form" novalidate @submit.prevent="saveName">
                <AccountField v-model="name" label="Your name" autocomplete="nickname" :error="errors.name.name" @input="clear('name', 'name')" />
                <BaseButton type="submit" :busy="busy.name">Save name</BaseButton>
            </form>
        </section>

        <p v-if="!hasPassword && !googleEnabled" class="acc-card acc-text" data-testid="google-off">
            Changing the email or password and deleting the account need a Google confirmation, and Google sign-in is off right now.
        </p>

        <section v-if="hasPassword || googleEnabled" class="acc-card" :aria-labelledby="ids.email">
            <h2 :id="ids.email" class="acc-h t-display">Email</h2>
            <form class="acc-form" novalidate @submit.prevent="saveEmail">
                <AccountField v-model="email" label="Email" type="email" autocomplete="email" :error="errors.email.email" @input="clear('email', 'email')" />
                <div v-if="!hasPassword">
                    <a
                        class="acc-google"
                        :href="GOOGLE_REDIRECT"
                        :aria-describedby="errors.email.current_password ? googleErrorIds.email : undefined"
                        @click="saveEmailDraft(email)"
                    >
                        Confirm with Google
                    </a>
                    <p v-if="errors.email.current_password" :id="googleErrorIds.email" class="acc-error" data-testid="field-error">
                        {{ errors.email.current_password }}
                    </p>
                </div>
                <AccountField
                    v-else
                    v-model="emailPassword"
                    label="Current password"
                    type="password"
                    autocomplete="current-password"
                    :error="errors.email.current_password"
                    @input="clear('email', 'current_password')"
                />
                <BaseButton type="submit" :busy="busy.email">Save email</BaseButton>
            </form>
        </section>

        <section v-if="hasPassword || googleEnabled" class="acc-card" :aria-labelledby="ids.password">
            <h2 :id="ids.password" class="acc-h t-display">{{ hasPassword ? 'Password' : 'Set a password' }}</h2>
            <form class="acc-form" novalidate @submit.prevent="savePassword">
                <div v-if="!hasPassword">
                    <a class="acc-google" :href="GOOGLE_REDIRECT" :aria-describedby="errors.password.current_password ? googleErrorIds.password : undefined">
                        Confirm with Google
                    </a>
                    <p v-if="errors.password.current_password" :id="googleErrorIds.password" class="acc-error" data-testid="field-error">
                        {{ errors.password.current_password }}
                    </p>
                </div>
                <AccountField
                    v-else
                    v-model="currentPassword"
                    label="Current password"
                    type="password"
                    autocomplete="current-password"
                    :error="errors.password.current_password"
                    @input="clear('password', 'current_password')"
                />
                <AccountField
                    v-model="newPassword"
                    label="New password"
                    type="password"
                    autocomplete="new-password"
                    :error="errors.password.password"
                    @input="clear('password', 'password')"
                />
                <AccountField
                    v-model="newPasswordAgain"
                    label="New password again"
                    type="password"
                    autocomplete="new-password"
                    :error="errors.password.password_confirmation"
                    @input="clear('password', 'password_confirmation')"
                />
                <BaseButton type="submit" :busy="busy.password">Change password</BaseButton>
            </form>
        </section>

        <section v-if="googleEnabled && linked !== null" class="acc-card" :aria-labelledby="ids.google">
            <h2 :id="ids.google" class="acc-h t-display">Google</h2>
            <p v-if="linked" class="acc-text">Linked to Google.</p>
            <form v-else class="acc-form" novalidate @submit.prevent="linkGoogle">
                <AccountField
                    v-if="hasPassword"
                    v-model="linkPassword"
                    label="Current password"
                    type="password"
                    autocomplete="current-password"
                    :error="linkError"
                    @input="errors.google = {}"
                />
                <BaseButton
                    type="submit"
                    :busy="busy.google"
                    :aria-describedby="!hasPassword && linkError ? googleErrorIds.google : undefined"
                >
                    Link Google
                </BaseButton>
                <p v-if="!hasPassword && linkError" :id="googleErrorIds.google" class="acc-error" data-testid="field-error">
                    {{ linkError }}
                </p>
            </form>
        </section>

        <section class="acc-card" :aria-labelledby="ids.devices">
            <h2 :id="ids.devices" class="acc-h t-display">Other devices</h2>
            <p class="acc-text">Signed in somewhere else? End every other session. This device stays signed in.</p>
            <BaseButton variant="secondary" icon="LogOut" :busy="busy.devices" @click="logoutOtherDevices">Log out other devices</BaseButton>
        </section>

        <section class="acc-card" :aria-labelledby="ids.sound">
            <h2 :id="ids.sound" class="acc-h t-display">Sound</h2>
            <BaseButton
                variant="secondary"
                role="switch"
                :aria-checked="settings.sound"
                :icon="settings.sound ? 'Volume2' : 'VolumeX'"
                @click="settings.setSound(!settings.sound)"
            >
                Sound: {{ settings.sound ? 'On' : 'Off' }}
            </BaseButton>
        </section>

        <section class="acc-card" :aria-labelledby="ids.live">
            <h2 :id="ids.live" class="acc-h t-display">Live connection</h2>
            <div class="acc-live">
                <p class="acc-text acc-state" :data-state="liveState">
                    <span class="acc-dot" aria-hidden="true"></span>
                    <span data-testid="live-state">{{ liveLabel }}</span>
                </p>
                <BaseButton variant="secondary" @click="sendTest">Test</BaseButton>
            </div>
        </section>

        <InstallApp block />

        <BaseButton variant="secondary" icon="LogOut" :busy="loggingOut" @click="logout">Log out</BaseButton>

        <section v-if="hasPassword || googleEnabled" class="acc-card" :aria-labelledby="ids.delete">
            <h2 :id="ids.delete" class="acc-h t-display">Delete account</h2>
            <p class="acc-text">Your games and scores are deleted with the account. Battles stay in your opponents' history as Deleted player. This cannot be undone.</p>
            <form class="acc-form" novalidate @submit.prevent="deleteAccount">
                <div v-if="!hasPassword">
                    <a class="acc-google" :href="GOOGLE_REDIRECT" :aria-describedby="errors.delete.current_password ? googleErrorIds.delete : undefined">
                        Confirm with Google
                    </a>
                    <p v-if="errors.delete.current_password" :id="googleErrorIds.delete" class="acc-error" data-testid="field-error">
                        {{ errors.delete.current_password }}
                    </p>
                </div>
                <AccountField
                    v-else
                    v-model="deletePassword"
                    label="Current password"
                    type="password"
                    autocomplete="current-password"
                    :error="errors.delete.current_password"
                    @input="clear('delete', 'current_password')"
                />
                <BaseButton type="submit" variant="danger" :busy="busy.delete">Delete account</BaseButton>
            </form>
        </section>

        <section class="acc-card" :aria-labelledby="ids.legal">
            <h2 :id="ids.legal" class="acc-h t-display">Privacy and terms</h2>
            <LegalLinks />
        </section>
    </div>
</template>

<style scoped>
@layer kit {
    .acc {
        display: grid;
        gap: 20px;
        max-width: 640px;
        margin: 0 auto;
    }

    .acc-card,
    .acc-form {
        display: grid;
        gap: 12px;
    }

    .acc-card {
        padding: 14px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .acc-h,
    .acc-name {
        margin: 0;
        font-size: var(--fs-28);
        overflow-wrap: anywhere;
    }

    .acc-text {
        margin: 0;
        color: var(--c-mute);
        overflow-wrap: anywhere;
    }

    /* "Confirm with Google" and its error repeat the rules of pages/Login.vue (.ap-google) and AccountField
       (.af-error) on purpose: identical CSS text gzips to almost nothing (budget.spec.ts). */
    .acc-google {
        display: flex;
        align-items: center;
        justify-content: center;
        min-height: 52px;
        padding: 10px 14px;
        border: 2px solid var(--c-line);
        border-radius: var(--r-tile);
        color: var(--c-chalk);
        font-family: var(--font-display);
        font-size: var(--fs-20);
        font-weight: 800;
        font-style: italic;
        text-transform: uppercase;
        letter-spacing: 0.02em;
        text-decoration: none;
        touch-action: manipulation;
    }

    .acc-error {
        margin: 6px 0 0;
        color: var(--c-red);
        font-size: var(--fs-14);
        font-weight: 600;
    }

    .acc-id {
        display: flex;
        gap: 8px;
    }

    .acc-id dd {
        margin: 0;
        color: var(--c-chalk);
        font-weight: 600;
    }

    .acc-live {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
    }

    .acc-state {
        display: flex;
        align-items: center;
        gap: 8px;
        color: var(--c-chalk);
    }

    .acc-dot {
        width: 10px;
        height: 10px;
        border-radius: 50%;
        background: var(--c-red);
    }

    .acc-state[data-state='connected'] .acc-dot {
        background: var(--c-turf);
    }

    .acc-state[data-state='connecting'] .acc-dot {
        background: var(--c-floodlight);
    }
}
</style>
