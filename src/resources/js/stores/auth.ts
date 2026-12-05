import { defineStore } from 'pinia';
import { ref } from 'vue';
import { api, csrf, status } from '../api';
import type { User } from '../types';

/** The `current_password` field when there is a password to send. */
function withPassword(currentPassword: string | null): { current_password?: string } {
    return typeof currentPassword === 'string' ? { current_password: currentPassword } : {};
}

export const useAuth = defineStore('auth', () => {
    const user = ref<User | null>(null);
    const loaded = ref(false);

    async function load(): Promise<void> {
        if (loaded.value) return;
        try {
            user.value = (await api.get<{ user: User }>('/auth/me')).data.user;
        } catch (e) {
            if (status(e) !== 401) throw e;
            user.value = null;
        }
        loaded.value = true;
    }

    async function login(email: string, password: string, remember: boolean): Promise<void> {
        await csrf();
        user.value = (await api.post<{ user: User }>('/auth/login', { email, password, remember })).data.user;
        loaded.value = true;
    }

    async function register(name: string, email: string, password: string, passwordConfirmation: string): Promise<void> {
        await csrf();
        user.value = (
            await api.post<{ user: User }>('/auth/register', {
                name,
                email,
                password,
                password_confirmation: passwordConfirmation,
            })
        ).data.user;
        loaded.value = true;
    }

    /** Signs this browser in as a guest player (a visitor on a shell page, router.ts). False when that failed. */
    async function startGuest(): Promise<boolean> {
        try {
            await csrf();
            user.value = (await api.post<{ user: User }>('/guest')).data.user;
            loaded.value = true;
            return true;
        } catch {
            return false;
        }
    }

    async function logout(): Promise<void> {
        await api.post('/auth/logout');
        user.value = null;
    }

    async function updateName(name: string): Promise<void> {
        user.value = (await api.put<{ user: User }>('/account/name', { name })).data.user;
    }

    // The three password-gated actions take the current password, or null for an account without one: the server
    // then wants a fresh Google confirmation (/auth/google/redirect while signed in) instead, so none is sent.

    async function updateEmail(email: string, currentPassword: string | null): Promise<void> {
        user.value = (await api.put<{ user: User }>('/account/email', { email, ...withPassword(currentPassword) })).data.user;
    }

    async function updatePassword(currentPassword: string | null, password: string, passwordConfirmation: string): Promise<void> {
        user.value = (
            await api.put<{ user: User }>('/account/password', {
                ...withPassword(currentPassword),
                password,
                password_confirmation: passwordConfirmation,
            })
        ).data.user;
    }

    async function logoutOtherDevices(): Promise<void> {
        user.value = (await api.post<{ user: User }>('/account/logout-other-devices')).data.user;
    }

    async function deleteAccount(currentPassword: string | null): Promise<void> {
        await api.delete('/account', { data: withPassword(currentPassword) });
        user.value = null;
    }

    /**
     * Checks this device's own session with an authenticated call (the player's other sessions ended elsewhere). A
     * 401 is handled by the interceptor in app.ts like any other: it calls forget() and goes to the login page. Any
     * other answer, or none, leaves things as they are.
     */
    async function checkSession(): Promise<void> {
        try {
            await api.get('/me/stats');
        } catch {
            // Handled by the interceptor on a 401; offline or a server error says nothing about the session.
        }
    }

    function forget(): void {
        user.value = null;
    }

    return { user, loaded, load, login, register, startGuest, logout, updateName, updateEmail, updatePassword, logoutOtherDevices, deleteAccount, checkSession, forget };
});
