import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/js/app.ts'],
            refresh: true,
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
    ],
    // motion-v and canvas-confetti get their own chunks, loaded only by the lazy chunks that import them, never by the
    // entry (e2e/budget.spec.ts checks it). includeDependenciesRecursively: false keeps each group to its packages:
    // with the default (true) the motion group also takes Vue and the entry imports it. Rolldown recommends
    // preserveEntrySignatures false (Vite already sets it for the client build) and output.strictExecutionOrder with
    // it. strictExecutionOrder stays off: a motion-v component loaded from the lazy chunk ran on the entry's Vue
    // without it, and it adds about 2.4 kB gzip to the entry and 3.2 kB to the motion chunk.
    // @vueuse/core (fx/motion.ts) gets a group too: without one it lands in the first lazy chunk that uses it
    // (DevKit) and motion-*.js imports back from that chunk.
    build: {
        rolldownOptions: {
            output: {
                codeSplitting: {
                    includeDependenciesRecursively: false,
                    groups: [
                        {
                            name: 'motion',
                            test: /node_modules[\\/](motion-v|framer-motion|motion-dom|motion-utils|hey-listen)[\\/]/,
                        },
                        { name: 'confetti', test: /node_modules[\\/]canvas-confetti[\\/]/ },
                        { name: 'vueuse', test: /node_modules[\\/]@vueuse[\\/]/ },
                    ],
                },
            },
        },
    },
    resolve: {
        alias: {
            '@': '/resources/js',
        },
    },
});
