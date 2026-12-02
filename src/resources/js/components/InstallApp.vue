<script setup lang="ts">
import { computed, ref } from 'vue';
import { installed, installPrompt } from '../pwa/installPrompt';
import BaseButton from '../ui/BaseButton.vue';
import Sheet from '../ui/Sheet.vue';

// The Install app button (Home, Account). On Chromium it prompts the `beforeinstallprompt` event that
// pwa/installPrompt.ts caught; on iOS Safari, which has no such event, it opens a sheet with the Share steps. Hidden
// when the app already runs from the home screen, once installed, and when neither path is there. A prompted event is
// spent: the button shows again only when the browser fires a new one.

withDefaults(defineProps<{ /** Stretch the button to the container's width. */ block?: boolean }>(), { block: false });

const standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
const ua = navigator.userAgent;
// iPadOS Safari reports itself as a Mac; the touch points tell them apart.
const ios = /iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);

const prompting = ref(false);
const help = ref(false);

const mode = computed<'prompt' | 'ios' | null>(() => {
    if (standalone || installed.value) return null;
    if (installPrompt.value || prompting.value) return 'prompt';
    return ios ? 'ios' : null;
});

async function install(): Promise<void> {
    const event = installPrompt.value;
    if (!event) {
        help.value = true;
        return;
    }
    installPrompt.value = null;
    prompting.value = true;
    try {
        await event.prompt();
        if ((await event.userChoice).outcome === 'accepted') installed.value = true;
    } catch {
        // An event the browser no longer accepts: the button hides like after a dismiss.
    } finally {
        prompting.value = false;
    }
}
</script>

<template>
    <div v-if="mode" class="install-app">
        <BaseButton variant="secondary" :block="block" :busy="prompting" data-testid="install-app" @click="install">Install app</BaseButton>
        <Sheet :open="help" title="Install app" @close="help = false">
            <p class="install-app-help">Tap Share, then Add to Home Screen.</p>
        </Sheet>
    </div>
</template>

<style scoped>
@layer kit {
    .install-app-help {
        margin: 0;
    }
}
</style>
