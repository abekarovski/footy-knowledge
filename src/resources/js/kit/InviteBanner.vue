<script setup lang="ts">
import { computed } from 'vue';
import { useTicker } from '../composables/ticker';
import BaseButton from '../ui/BaseButton.vue';

// The challenge banner: a battle invite at the top of whatever screen the player is on. `incoming` (the challenger's
// name, Accept and Decline) or `outgoing` ("Waiting for <name>…" and Cancel), with the seconds left until the invite
// expires. Props in, events out: the store sends the answers and removes the banner when the invite is over.
//
// The countdown is `expiresAtMs - (Date.now() + offset)`, in whole seconds rounded up (15, 14, … 0), never below 0.
// `offset` is the server clock minus the browser clock in ms. `busy` disables the buttons while an answer is on its
// way. `frozenAt` (the dev kit only) shows the countdown as if the browser clock stood at that time and stops it.
//
// Placement: fixed at the top. The shell places it with `--invite-top` and `--invite-right` (left of the bell and the
// account button from 480 px, under the top bar below 480 px); without them it leaves 56 px at the right. `static` drops the fixed position (the dev kit shows
// it in the page). The entrance slides in by transform and opacity; under reduced motion it is a --dur-fade fade.

const props = withDefaults(
    defineProps<{
        variant: 'incoming' | 'outgoing';
        /** The challenger for `incoming`, the invited player for `outgoing`. */
        name: string;
        /** When the invite expires, server time in ms. */
        expiresAtMs: number;
        /** Server clock minus browser clock, in ms. */
        offset: number;
        busy?: boolean;
        static?: boolean;
        frozenAt?: number;
    }>(),
    { busy: false, static: false, frozenAt: undefined },
);

const emit = defineEmits<{ accept: []; decline: []; cancel: [] }>();

const now = useTicker(1000);

const secondsLeft = computed(() => {
    const at = props.frozenAt ?? now.value;
    return Math.max(0, Math.ceil((props.expiresAtMs - (at + props.offset)) / 1000));
});
</script>

<template>
    <section
        class="kit-invite"
        :class="{ 'kit-invite--static': static }"
        aria-label="Challenge"
        data-testid="invite-banner"
        :data-variant="variant"
    >
        <div class="kit-invite-head">
            <p class="kit-invite-text">
                <template v-if="variant === 'incoming'">
                    <b class="kit-invite-name" :title="name">{{ name }}</b><span class="kit-invite-rest"> challenged you.</span>
                </template>
                <template v-else>
                    <span class="kit-invite-lead">Waiting for </span><b class="kit-invite-name" :title="name">{{ name }}</b
                    ><span class="kit-invite-rest">…</span>
                </template>
            </p>
            <span class="kit-invite-clock t-number"
                ><span data-testid="invite-countdown" role="timer">{{ secondsLeft }}</span
                ><span class="sr-only"> seconds left</span></span
            >
        </div>
        <div class="kit-invite-actions">
            <template v-if="variant === 'incoming'">
                <BaseButton size="sm" :disabled="busy" data-testid="invite-accept" @click="emit('accept')">Accept</BaseButton>
                <BaseButton size="sm" variant="secondary" :disabled="busy" data-testid="invite-decline" @click="emit('decline')">
                    Decline
                </BaseButton>
            </template>
            <BaseButton v-else size="sm" variant="secondary" :disabled="busy" data-testid="invite-cancel" @click="emit('cancel')">
                Cancel
            </BaseButton>
        </div>
    </section>
</template>

<style scoped>
@layer kit {
    .kit-invite {
        position: fixed;
        top: calc(max(8px, env(safe-area-inset-top)) + var(--invite-top, 0px));
        right: calc(max(12px, env(safe-area-inset-right)) + var(--invite-right, 56px));
        left: max(12px, env(safe-area-inset-left));
        z-index: 55;
        display: grid;
        gap: 8px;
        max-width: 560px;
        padding: 12px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
        box-shadow: 0 4px 0 color-mix(in srgb, var(--c-night) 70%, #000);
        animation: kit-invite-in var(--dur-move) var(--ease-out) both;
    }

    .kit-invite--static {
        position: static;
    }

    .kit-invite-head {
        display: flex;
        align-items: center;
        gap: 12px;
        min-width: 0;
    }

    .kit-invite-text {
        display: flex;
        flex: 1;
        min-width: 0;
        margin: 0;
        color: var(--c-chalk);
        font: 600 var(--fs-16) / 1.25 var(--font-text);
    }

    .kit-invite-name {
        min-width: 0;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .kit-invite-lead,
    .kit-invite-rest {
        flex: none;
        white-space: pre;
    }

    /* The seconds left, a round plate that keeps its size from 15 down to 0. */
    .kit-invite-clock {
        display: inline-grid;
        flex: none;
        place-items: center;
        min-width: 40px;
        height: 40px;
        padding: 0 8px;
        border: 2px solid var(--c-floodlight);
        border-radius: var(--r-chip);
        background: var(--c-night);
        color: var(--c-floodlight);
        font-size: var(--fs-20);
    }

    .kit-invite-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }

    @keyframes kit-invite-in {
        from {
            opacity: 0;
            transform: translateY(-24px);
        }
        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    @keyframes kit-invite-fade {
        from {
            opacity: 0;
        }
        to {
            opacity: 1;
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .kit-invite {
            animation: kit-invite-fade var(--dur-fade) linear both;
        }
    }

    @media (min-width: 1024px) {
        .kit-invite {
            right: calc(24px + var(--invite-right, 56px));
            left: calc(var(--rail-w, 112px) + 24px);
        }
    }
}
</style>
