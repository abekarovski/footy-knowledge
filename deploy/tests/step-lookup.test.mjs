/*
 * Tests of src/e2e/step-lookup.mjs without a browser: the smoke helper's Step by Step lookup over the committed content
 * files. Run by deploy/tests/run.sh in the deploy-test image (no Playwright there):
 *
 *   node --test deploy/tests/step-lookup.test.mjs
 */

import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { fileURLToPath } from 'node:url';

import { identifyStep } from '../../src/e2e/step-lookup.mjs';

const content = (file) => JSON.parse(fs.readFileSync(fileURLToPath(new URL(`../../src/database/content/${file}`, import.meta.url)), 'utf8'));

// The order and the texts of loadContent() in src/e2e/support.ts: the hand-written puzzles, then the generated ones.
const all = [...content('step_by_step.json'), ...content('step-by-step-generated.json')].map((s) => ({
    key: s.key,
    steps: s.steps.map((x) => x.text),
}));

const puzzle = (key, ...steps) => ({ key, steps });
const entry = (gameId, key, clue) => ({ game_id: gameId, key, clue });

test('every puzzle of the committed files resolves to itself', () => {
    assert.ok(all.length > 0);
    assert.equal(new Set(all.map((p) => p.key)).size, all.length, 'the keys are distinct');
    for (const p of all) {
        assert.strictEqual(identifyStep(all, [entry(1, p.key, p.steps[0])], p.steps[0]), p, p.key);
    }
    console.log(`resolved ${all.length} puzzles`);
});

test('puzzles that share a first clue resolve by key', () => {
    const first = puzzle('a', 'Born in 1987', 'Played as a forward');
    const second = puzzle('b', 'Born in 1987', 'Played as a winger');
    assert.strictEqual(identifyStep([first, second], [entry(1, 'b', 'Born in 1987')], 'Born in 1987'), second);
    assert.strictEqual(identifyStep([first, second], [entry(1, 'a', 'Born in 1987')], 'Born in 1987'), first);
});

test('two plays of the same puzzle resolve', () => {
    const first = puzzle('a', 'Born in 1987');
    const entries = [entry(2, 'a', 'Born in 1987'), entry(1, 'a', 'Born in 1987')];
    assert.strictEqual(identifyStep([first], entries, 'Born in 1987'), first);
});

test('plays of other puzzles are ignored', () => {
    const first = puzzle('a', 'Born in 1987');
    const other = puzzle('b', 'Born in 1988');
    const entries = [entry(2, 'b', 'Born in 1988'), entry(1, 'a', 'Born in 1987')];
    assert.strictEqual(identifyStep([first, other], entries, 'Born in 1987'), first);
});

test.describe('refusals', () => {
    const puzzles = [puzzle('a', 'Born in 1987'), puzzle('b', 'Born in 1987'), puzzle('dup', 'X'), puzzle('dup', 'X')];

    test('no play starts with the clue', () => {
        assert.throws(
            () => identifyStep(puzzles, [entry(1, 'a', 'Born in 1988')], 'Born in 1987'),
            /No play of GET \/api\/dev\/steps starts with the clue "Born in 1987"/,
        );
        assert.throws(() => identifyStep(puzzles, [], 'Born in 1987'), /No play of GET \/api\/dev\/steps starts with/);
    });

    test('two keys start with the clue', () => {
        assert.throws(
            () => identifyStep(puzzles, [entry(2, 'a', 'Born in 1987'), entry(1, 'b', 'Born in 1987')], 'Born in 1987'),
            /The clue "Born in 1987" starts 2 different puzzles among the player's plays: a, b/,
        );
    });

    test('the play has no key', () => {
        assert.throws(
            () => identifyStep(puzzles, [entry(1, null, 'Born in 1987')], 'Born in 1987'),
            /The puzzle starting "Born in 1987" has no pack key/,
        );
    });

    test('a key names two puzzles of the content files', () => {
        assert.throws(
            () => identifyStep(puzzles, [entry(1, 'dup', 'X')], 'X'),
            /2 Step by Step puzzles of the content files have the key "dup"/,
        );
    });

    test('a key names no puzzle of the content files', () => {
        assert.throws(
            () => identifyStep(puzzles, [entry(1, 'gone', 'Born in 1987')], 'Born in 1987'),
            /0 Step by Step puzzles of the content files have the key "gone"/,
        );
    });

    test('the first clue differs in the content files', () => {
        assert.throws(
            () => identifyStep(puzzles, [entry(1, 'a', 'Born in 1990')], 'Born in 1990'),
            /Step by Step "a" starts "Born in 1987" in the content files, not "Born in 1990"/,
        );
    });
});
