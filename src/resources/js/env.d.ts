/// <reference types="vite/client" />

declare module '*.vue' {
    import type { DefineComponent } from 'vue';
    const component: DefineComponent<object, object, unknown>;
    export default component;
}

// canvas-confetti ships no types; only the options the app uses are typed.
declare module 'canvas-confetti' {
    interface Options {
        particleCount?: number;
        spread?: number;
        origin?: { x?: number; y?: number };
        colors?: string[];
        disableForReducedMotion?: boolean;
    }
    function confetti(options?: Options): Promise<void> | null;
    export default confetti;
}

// iOS Safari only: true when the page runs from the home screen (components/InstallApp.vue).
interface Navigator {
    standalone?: boolean;
}
