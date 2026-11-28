import axios, { AxiosError } from 'axios';
import type { RoundKey } from './types';

// Same-origin SPA: Sanctum authenticates with the session cookie; axios copies the XSRF-TOKEN cookie into the
// X-XSRF-TOKEN header on every request.
export const api = axios.create({
    baseURL: '/api',
    withCredentials: true,
    withXSRFToken: true,
    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
});

export function csrf(): Promise<unknown> {
    return axios.get('/sanctum/csrf-cookie', { withCredentials: true });
}

// An expired CSRF token (419): fetch a fresh cookie and retry the request once.
api.interceptors.response.use(undefined, async (error: AxiosError) => {
    const config = error.config as (typeof error.config & { _retried?: boolean }) | undefined;
    if (error.response?.status === 419 && config && !config._retried) {
        config._retried = true;
        await csrf();
        return api.request(config);
    }
    return Promise.reject(error);
});

/** The message the API gives for a refused action or invalid input. */
export function errorMessage(error: unknown, fallback = 'Something went wrong. Try again.'): string {
    if (error instanceof AxiosError) {
        const data = error.response?.data as { message?: string; errors?: Record<string, string[]> } | undefined;
        const first = data?.errors ? Object.values(data.errors)[0]?.[0] : undefined;
        return first ?? data?.message ?? fallback;
    }
    return fallback;
}

export function status(error: unknown): number | undefined {
    return error instanceof AxiosError ? error.response?.status : undefined;
}

/** "Report a problem" on a round: target is q:<n> (Quickfire), word:<WORD> (Longest Word) or round. The API answers 204. */
export async function reportProblem(gameId: number, report: { round: RoundKey; target: string; note: string }): Promise<void> {
    await api.post(`/games/${gameId}/report`, report);
}
