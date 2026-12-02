import { ref, shallowRef } from 'vue';

// The install event of Chromium, caught in the entry: the browser fires `beforeinstallprompt` once per page load, often
// before the chunk of Home or Account has loaded. components/InstallApp.vue shows the Install app button from it.

/** Chromium's `beforeinstallprompt` (not in lib.dom): `prompt()` shows the system install dialog, once per event. */
export interface BeforeInstallPromptEvent extends Event {
    prompt(): Promise<void>;
    readonly userChoice: Promise<{ outcome: 'accepted' | 'dismissed'; platform: string }>;
}

/** The event held back for the Install app button; null when there is none, or once it was prompted. */
export const installPrompt = shallowRef<BeforeInstallPromptEvent | null>(null);

/** True once the app was installed from this page (the dialog accepted, or the browser's `appinstalled`). */
export const installed = ref(false);

export function captureInstallPrompt(): void {
    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        installPrompt.value = event as BeforeInstallPromptEvent;
    });
    window.addEventListener('appinstalled', () => {
        installPrompt.value = null;
        installed.value = true;
    });
}
