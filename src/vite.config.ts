import { readdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';

// Scoped styles carry the component id in every selector ([data-v-<id>]). Vue's default id is an 8-character hash;
// here every .vue file gets a short one (its place in the sorted file list, base 36), which saves about 350 B gzip
// of CSS (e2e/budget.spec.ts). A file added while the dev server runs falls back to the hash.
const COMPONENT_IDS = new Map(
    readdirSync(fileURLToPath(new URL('./resources/js', import.meta.url)), { recursive: true, encoding: 'utf8' })
        .filter((file) => file.endsWith('.vue'))
        .map((file) => `resources/js/${file.replaceAll('\\', '/')}`)
        .sort()
        .map((file, i) => [file, i.toString(36)]),
);

// The dev kit's pages (/dev/kit, only where the server writes the dev-kit meta): their styles stay out of the one
// CSS file players load and come with the dev kit's lazy chunk, which puts them into the page when it runs.
const DEV_KIT = /\/resources\/js\/pages\/(DevKit|devkit\/\w+)\.vue$/;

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
            features: {
                // No Options API (data, methods, computed, watch and lifecycle options): every component is a
                // <script setup> one. Vue then leaves its support out of the bundle, about 1.7 kB gzip in the entry,
                // which the realtime chunks' share of the runtime and the preload map would otherwise push over
                // ENTRY_BUDGET in e2e/budget.spec.ts.
                optionsAPI: false,
                componentIdGenerator: (file, _source, _production, hash) => COMPONENT_IDS.get(file) ?? hash(file),
            },
        }),
        // With build.cssCodeSplit false Vite links the one CSS file from HTML entries only. Laravel's @vite reads
        // the entry's `css` list in the manifest, so the file is put on the entry chunk (before the manifest is
        // written: post plugins run before Vite's own build post plugins).
        {
            name: 'footy:css-on-entry',
            apply: 'build',
            enforce: 'post',
            generateBundle(_, bundle) {
                const css = Object.values(bundle).find((file) => file.type === 'asset' && file.names.includes('style.css'));
                if (css === undefined) return;
                for (const file of Object.values(bundle)) {
                    if (file.type === 'chunk' && file.isEntry) file.viteMetadata?.importedCss.add(css.fileName);
                }
            },
        },
        {
            name: 'footy:dev-kit-css-in-chunk',
            apply: 'build',
            enforce: 'post',
            transform(code, id) {
                if (!DEV_KIT.test(id)) return null;
                let n = 0;
                const out = code.replace(/import\s+(["'])([^"']+\?vue&type=style[^"']*&lang\.css)\1;?/g, (_, quote: string, style: string) => {
                    const name = `__devKitCss${n++}`;
                    const inline = style.replace(/&lang\.css$/, '&inline&lang.css');
                    return `import ${name} from ${quote}${inline}${quote};document.head.append(Object.assign(document.createElement('style'), { textContent: ${name} }));`;
                });
                return n > 0 ? { code: out, map: null } : null;
            },
        },
    ],
    // motion-v, canvas-confetti and laravel-echo with pusher-js (the echo group) get their own chunks, loaded only by
    // the lazy chunks that import them, never by the entry (e2e/budget.spec.ts checks it; realtime/client.ts is the
    // only importer of echo and pusher, and only through a dynamic import). The group is not called realtime: rolldown
    // already names the shared chunk of realtime/index.ts that. includeDependenciesRecursively: false keeps each group to
    // its packages: with the default (true) the motion group also takes Vue and the entry imports it. Rolldown recommends
    // preserveEntrySignatures false (Vite already sets it for the client build) and output.strictExecutionOrder with
    // it. strictExecutionOrder stays off: a motion-v component loaded from the lazy chunk ran on the entry's Vue
    // without it, and it adds about 2.4 kB gzip to the entry and 3.2 kB to the motion chunk.
    // @vueuse/core (fx/motion.ts) gets a group too: without one it lands in the first lazy chunk that uses it
    // (DevKit) and motion-*.js imports back from that chunk.
    // vendor holds Vue, vue-router, pinia and axios, which the entry needs at startup anyway. Without the group
    // rolldown splits them into several shared chunks (runtime-core, pinia, api, the router parts) as soon as lazy
    // chunks share them in other combinations, and each chunk gzips on its own: about 2.5 kB more for the same code
    // (e2e/budget.spec.ts, entry at most 70 kB gzip).
    // cssCodeSplit false: all CSS ships as one file. Split per chunk it was 27 files that gzip on their own (about
    // 23 kB gzip in all against 13 kB as one file; the limit is CSS_BUDGET in e2e/budget.spec.ts).
    build: {
        cssCodeSplit: false,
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
                        { name: 'echo', test: /node_modules[\\/](laravel-echo|pusher-js)[\\/]/ },
                        { name: 'vueuse', test: /node_modules[\\/]@vueuse[\\/]/ },
                        { name: 'vendor', test: /node_modules[\\/](@vue|vue|vue-router|pinia|axios)[\\/]/ },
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
