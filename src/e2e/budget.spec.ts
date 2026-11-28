import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { expect, test } from './support';

// Build budgets for issue #13, chromium project only (the config keeps this file out of mobile). The build checks
// read public/build/manifest.json from the mounted src after the Vite build; the browser checks watch the requests.
// Every test is fixme until its stage un-fixmes it, sees it fail, then builds what makes it pass.

/** One chunk in Vite's build manifest (public/build/manifest.json). */
interface Chunk {
    file: string;
    isEntry?: boolean;
    imports?: string[];
    dynamicImports?: string[];
    css?: string[];
    assets?: string[];
}

type Manifest = Record<string, Chunk>;

const ENTRY = 'resources/js/app.ts';

function manifest(): Manifest {
    return JSON.parse(readFileSync(fileURLToPath(new URL('../public/build/manifest.json', import.meta.url)), 'utf8'));
}

/** The files the browser loads before the app runs: the entry chunk and every chunk it imports statically. */
function entryClosure(m: Manifest): string[] {
    const seen = new Set<string>();
    const walk = (key: string): void => {
        if (seen.has(key)) return;
        const chunk = m[key];
        if (chunk === undefined) throw new Error(`manifest has no chunk ${key}`);
        seen.add(key);
        (chunk.imports ?? []).forEach(walk);
    };
    walk(ENTRY);
    return [...seen].map((key) => m[key].file);
}

test.describe('stage 1', () => {
    test('no assets/motion- file is in the entry closure', async () => {
        const m = manifest();
        expect(m[ENTRY]?.isEntry).toBe(true);
        const closure = entryClosure(m);
        expect(closure).toContain(m[ENTRY].file);
        expect(closure.filter((file) => file.startsWith('assets/motion-'))).toEqual([]);
    });
});

test.describe('stage 5', () => {
    test.describe('build', () => {
        test.fixme('the entry and its static imports are at most 70 kB gzip (level 9)', async () => {});
        test.fixme('all CSS is at most 12 kB gzip (level 9)', async () => {});
        test.fixme('font assets are woff2 only', async () => {});
        test.fixme('exactly the 8 expected font files ship', async () => {});
        test.fixme('confetti- is reachable only through dynamic imports', async () => {});
    });

    test.describe('browser', () => {
        test.fixme('/login requests no motion-*.js', async () => {});
        test.fixme('/ requests no motion-*.js', async () => {});
        test.fixme('/play without a personal best requests no confetti-*.js', async () => {});
        test.fixme('on Longest Word the Connections board chunk is requested before its tab is tapped', async () => {});
    });
});
