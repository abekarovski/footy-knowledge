import { AxiosError } from 'axios';

/** The first message per field of a 422 response; empty for any other failure. */
export function fieldErrors(e: unknown): Record<string, string> {
    if (!(e instanceof AxiosError) || e.response?.status !== 422) return {};
    const errors = (e.response.data as { errors?: Record<string, string[]> } | undefined)?.errors ?? {};
    const out: Record<string, string> = {};
    for (const [key, messages] of Object.entries(errors)) {
        if (messages[0]) out[key] = messages[0];
    }
    return out;
}
