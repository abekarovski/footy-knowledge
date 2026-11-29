<script setup lang="ts">
import Icon, { type IconName } from './Icon.vue';

// The app's button: a face on a 4 px lip. Pressing (:active, or `pressed` for a toggle that is on) moves the face
// 3 px down and squeezes the lip to 1 px, by transform only. Busy keeps the button focusable and its width, shows a
// spinner and ignores clicks; disabled is the real attribute.

const props = withDefaults(
    defineProps<{
        variant?: 'primary' | 'secondary' | 'ghost' | 'danger';
        size?: 'sm' | 'md' | 'lg';
        type?: 'button' | 'submit' | 'reset';
        disabled?: boolean;
        busy?: boolean;
        /** A toggle button's state (aria-pressed). Leave undefined for a plain button. */
        pressed?: boolean;
        /** An icon before the label; the `icon` slot replaces it. */
        icon?: IconName;
        /** Stretch to the container's width. */
        block?: boolean;
    }>(),
    {
        variant: 'primary',
        size: 'md',
        type: 'button',
        disabled: false,
        busy: false,
        pressed: undefined,
        icon: undefined,
        block: false,
    },
);

const emit = defineEmits<{ click: [event: MouseEvent] }>();

function onClick(event: MouseEvent): void {
    if (props.busy || props.disabled) return;
    emit('click', event);
}
</script>

<template>
    <button
        class="ui-btn"
        :class="[`ui-btn--${variant}`, `ui-btn--${size}`, { 'ui-btn--on': pressed, 'ui-btn--block': block }]"
        :type="type"
        :disabled="disabled"
        :aria-pressed="pressed === undefined ? undefined : pressed ? 'true' : 'false'"
        :aria-busy="busy ? 'true' : undefined"
        :aria-disabled="busy ? 'true' : undefined"
        @click="onClick"
    >
        <span class="ui-btn-face">
            <span class="ui-btn-content" :class="{ 'ui-btn-content--hidden': busy }">
                <slot name="icon">
                    <Icon v-if="icon" :name="icon" :size="size === 'lg' ? 24 : 20" />
                </slot>
                <span v-if="$slots.default" class="ui-btn-label"><slot /></span>
            </span>
            <span v-if="busy" class="ui-btn-spinner">
                <Icon name="LoaderCircle" :size="size === 'lg' ? 26 : 22" />
            </span>
        </span>
    </button>
</template>

<style scoped>
@layer kit {
    .ui-btn {
        /* Face colour, lip colour, text colour per variant. */
        --btn-face: var(--c-floodlight);
        --btn-lip: color-mix(in srgb, var(--c-floodlight) 55%, #000);
        --btn-ink: var(--c-night);
        --btn-edge: transparent;
        --btn-h: 52px;
        --btn-pad: 20px;
        --btn-fs: var(--fs-20);

        position: relative;
        display: inline-flex;
        flex-direction: column;
        min-width: var(--btn-h);
        min-height: var(--btn-h);
        margin: 0;
        padding: 0 0 4px;
        border: 0;
        border-radius: var(--r-tile);
        background: transparent;
        color: var(--btn-ink);
        font-family: var(--font-display);
        font-size: var(--btn-fs);
        font-style: italic;
        font-weight: 800;
        line-height: 1.05;
        letter-spacing: 0.02em;
        text-transform: uppercase;
        cursor: pointer;
        user-select: none;
        -webkit-tap-highlight-color: transparent;
        touch-action: manipulation;
    }

    /* The lip: the bottom of a rounded strip under the face. Pressed, it scales to 1 px from the bottom. */
    .ui-btn::before {
        content: '';
        position: absolute;
        right: 0;
        bottom: 0;
        left: 0;
        height: calc(var(--r-tile) + 4px);
        border-radius: 0 0 var(--r-tile) var(--r-tile);
        background: var(--btn-lip);
        transform-origin: 50% 100%;
        transition: transform var(--dur-instant) var(--ease-out);
    }

    .ui-btn-face {
        position: relative;
        display: grid;
        flex: 1;
        place-items: center;
        padding: 10px var(--btn-pad);
        border: 2px solid var(--btn-edge);
        border-radius: var(--r-tile);
        background: var(--btn-face);
        transition: transform var(--dur-instant) var(--ease-out);
    }

    .ui-btn-content {
        display: inline-flex;
        grid-area: 1 / 1;
        align-items: center;
        justify-content: center;
        gap: 8px;
        text-align: center;
    }

    .ui-btn-content--hidden {
        opacity: 0;
    }

    .ui-btn-spinner {
        display: grid;
        grid-area: 1 / 1;
        place-items: center;
    }

    .ui-btn-spinner :deep(svg) {
        animation: ui-btn-spin 0.8s linear infinite;
    }

    @keyframes ui-btn-spin {
        to {
            transform: rotate(360deg);
        }
    }

    .ui-btn:not(:disabled):not([aria-busy='true']):active .ui-btn-face,
    .ui-btn--on .ui-btn-face {
        transform: translateY(3px);
    }

    .ui-btn:not(:disabled):not([aria-busy='true']):active::before,
    .ui-btn--on::before {
        transform: scaleY(0.8333); /* (14 + 1) / (14 + 4): the 4 px lip below a 14 px radius becomes 1 px */
    }

    .ui-btn--secondary {
        --btn-face: var(--c-night-2);
        --btn-lip: var(--c-line);
        --btn-ink: var(--c-chalk);
        --btn-edge: var(--c-line);
    }

    .ui-btn--ghost {
        --btn-face: transparent;
        --btn-lip: transparent;
        --btn-ink: var(--c-chalk);
        --btn-edge: var(--c-line);
    }

    .ui-btn--danger {
        --btn-face: var(--c-red);
        --btn-lip: color-mix(in srgb, var(--c-red) 55%, #000);
        --btn-ink: var(--c-night);
    }

    /* A toggle that is on wears the Floodlight edge, so the state never rests on the press depth alone. */
    .ui-btn--on {
        --btn-edge: var(--c-floodlight);
    }

    .ui-btn--sm {
        --btn-h: 48px;
        --btn-pad: 14px;
        --btn-fs: var(--fs-16);
    }

    .ui-btn--lg {
        --btn-h: 60px;
        --btn-pad: 28px;
        --btn-fs: var(--fs-28);
    }

    .ui-btn--block {
        display: flex;
        width: 100%;
    }

    .ui-btn:disabled {
        cursor: not-allowed;
        opacity: 0.45;
    }

    .ui-btn[aria-busy='true'] {
        cursor: progress;
    }

    @media (prefers-reduced-motion: reduce) {
        .ui-btn-spinner :deep(svg) {
            animation-duration: 2.4s;
        }
    }
}
</style>
