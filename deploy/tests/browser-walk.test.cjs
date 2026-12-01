'use strict';

/*
 * Tests of .claude/skills/_shared/browser-walk.cjs without a browser: the steps file validation, the screenshot slug,
 * the pass/fail decision of a step and of the end of the walk, and the CLI's exit 2 before Playwright is loaded.
 * Run by deploy/tests/run.sh in the deploy-test image (no Playwright there):
 *
 *   node --test deploy/tests/browser-walk.test.cjs
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const DRIVER = path.resolve(__dirname, '../../.claude/skills/_shared/browser-walk.cjs');
const { validate, slug, stepFailure, endFailure } = require(DRIVER);

const tmp = () => fs.mkdtempSync(path.join(os.tmpdir(), 'browser-walk-test-'));

test.describe('validate()', () => {
    test('accepts a desktop file with every action and every target kind', () => {
        const walk = {
            device: 'desktop',
            steps: [
                { name: 'register', do: 'register' },
                { name: 'register named', do: 'register', player: 'Walker', email: 'walker@e2e.test', password: 'secret-pw' },
                { name: 'open games', do: 'goto', path: '/games' },
                { name: 'open link', do: 'click', role: 'link', text: 'Games', exact: true, timeout: 3000 },
                { name: 'type email', do: 'fill', label: 'Email', value: 'x@e2e.test' },
                { name: 'clear', do: 'fill', css: 'input', value: '' },
                { name: 'submit', do: 'press', key: 'Enter' },
                { name: 'submit on input', do: 'press', key: 'Enter', label: 'Email', exact: false },
                { name: 'heading', do: 'see', role: 'heading' },
                { name: 'second text', do: 'see', text: 'Quickfire', nth: 1 },
                { name: 'no error', do: 'absent', text: 'Something went wrong' },
                { name: 'clock', do: 'wait', ms: 0 },
            ],
        };
        assert.deepEqual(validate(walk), []);
    });

    test('accepts a mobile file and one without a device', () => {
        assert.deepEqual(validate({ device: 'mobile', steps: [{ name: 'register', do: 'register' }] }), []);
        assert.deepEqual(validate({ steps: [{ name: 'home', do: 'see', css: '[data-testid="account-id"]' }] }), []);
    });

    test('rejects what is not one object or has no steps', () => {
        assert.deepEqual(validate([]), ['the file must hold one JSON object']);
        assert.deepEqual(validate(null), ['the file must hold one JSON object']);
        assert.deepEqual(validate('x'), ['the file must hold one JSON object']);
        assert.deepEqual(validate({}), ['steps must be a non-empty array']);
        assert.deepEqual(validate({ steps: [] }), ['steps must be a non-empty array']);
    });

    test('lists every error of the file in one result', () => {
        const errors = validate({
            device: 'tablet',
            extra: 1,
            steps: [
                { name: 'fly', do: 'fly' },
                { name: 'proto', do: 'constructor' },
                { name: 'to string', do: 'toString' },
                { name: 'dunder', do: '__proto__' },
                { name: 'nothing', do: 'click' },
                { name: 'two', do: 'see', label: 'Email', text: 'Email' },
                { name: 'exact css', do: 'see', css: 'h1', exact: true },
                { name: 'negative', do: 'see', text: 'x', nth: -1 },
                { name: 'relative', do: 'goto', path: 'games' },
                { name: 'mail', do: 'register', email: 'someone@example.com' },
                { name: 'key', do: 'wait', ms: 5, colour: 'red' },
                { name: 'slow', do: 'wait', ms: 5, timeout: 1.5 },
                { do: 'wait', ms: 1 },
                'not an object',
            ],
        });
        assert.deepEqual(errors, [
            'unknown key "extra" (allowed: device, steps)',
            'device "tablet" is not one of: desktop, mobile',
            'step 01 "fly": "do" "fly" is not one of: register, goto, click, fill, press, see, absent, wait',
            'step 02 "proto": "do" "constructor" is not one of: register, goto, click, fill, press, see, absent, wait',
            'step 03 "to string": "do" "toString" is not one of: register, goto, click, fill, press, see, absent, wait',
            'step 04 "dunder": "do" "__proto__" is not one of: register, goto, click, fill, press, see, absent, wait',
            'step 05 "nothing": needs a target: role, label, text or css',
            'step 06 "two": one target only, got label and text',
            'step 07 "exact css": "exact" does not apply to css',
            'step 08 "negative": "nth" must be an integer of 0 or more',
            'step 09 "relative": "path" must start with /',
            'step 10 "mail": "email" must end in @e2e.test, so e2e:prune deletes the account',
            'step 11 "key": unknown key "colour" for "wait" (allowed: name, do, timeout, ms)',
            'step 12 "slow": "timeout" must be a positive integer (ms)',
            'step 13: "name" must be a non-empty string',
            'step 14: must be an object',
        ]);
    });

    test('a "do" from Object.prototype is a listed error, also in a parsed file', () => {
        const walk = JSON.parse('{"steps":[{"name":"a","do":"constructor"},{"name":"b","do":"__proto__"},{"name":"c","do":"hasOwnProperty"}]}');
        const errors = validate(walk);
        assert.equal(errors.length, 3);
        for (const e of errors) assert.match(e, /^step 0[1-3] "[abc]": "do" ".+" is not one of: /);
    });

    test('rejects the reserved address of a deleted account, in any letter case (AccountRules::email())', () => {
        assert.deepEqual(
            validate({
                steps: [
                    { name: 'deleted', do: 'register', email: 'deleted-12@e2e.test' },
                    { name: 'upper', do: 'register', email: 'Deleted-7@e2e.test' },
                ],
            }),
            [
                'step 01 "deleted": "email" deleted-<digits>@e2e.test is reserved for deleted accounts',
                'step 02 "upper": "email" deleted-<digits>@e2e.test is reserved for deleted accounts',
            ],
        );
    });

    test('accepts an address that only looks like a deleted account', () => {
        const walk = {
            steps: [
                { name: 'letters', do: 'register', email: 'deleted-x@e2e.test' },
                { name: 'prefix', do: 'register', email: 'undeleted-12@e2e.test' },
                { name: 'suffix', do: 'register', email: 'deleted-12a@e2e.test' },
            ],
        };
        assert.deepEqual(validate(walk), []);
    });

    test('an unknown device from Object.prototype is a listed error', () => {
        assert.deepEqual(validate({ device: 'constructor', steps: [{ name: 'a', do: 'wait', ms: 1 }] }), [
            'device "constructor" is not one of: desktop, mobile',
        ]);
    });
});

test.describe('slug()', () => {
    test('lowercases and joins every other run of characters with -', () => {
        assert.equal(slug('Open Games'), 'open-games');
        assert.equal(slug('  Home, without a game!  '), 'home-without-a-game');
        assert.equal(slug('Ärger über 2 Tore'), 'rger-ber-2-tore');
    });

    test('keeps at most 40 characters, without a trailing -', () => {
        assert.equal(slug('a'.repeat(39) + ' b'), 'a'.repeat(39));
        assert.equal(slug('x'.repeat(50)), 'x'.repeat(40));
    });

    test('is "step" when nothing is left', () => {
        assert.equal(slug('!!!'), 'step');
        assert.equal(slug('ßü'), 'step');
    });
});

test.describe('stepFailure()', () => {
    test('passes without an error or a problem', () => {
        assert.equal(stepFailure(null, []), null);
    });

    test('fails on a problem alone (an /api/* 5xx after a passed action)', () => {
        assert.deepEqual(stepFailure(null, ['GET /api/boom answered 500']), {
            lines: ['GET /api/boom answered 500'],
            summary: 'GET /api/boom answered 500',
        });
    });

    test('names the app fault first when the step failed too', () => {
        const error = 'locator.waitFor: Timeout 3000ms exceeded.\nCall log:\n  - waiting for getByText(\'Nope\') to be visible';
        assert.deepEqual(stepFailure(error, ['POST /api/games answered 500', 'page error: kaput']), {
            lines: [
                'POST /api/games answered 500',
                'page error: kaput',
                'locator.waitFor: Timeout 3000ms exceeded.',
                'Call log:',
                "  - waiting for getByText('Nope') to be visible",
            ],
            summary: 'POST /api/games answered 500; page error: kaput; locator.waitFor: Timeout 3000ms exceeded.',
        });
    });

    test('fails on an error alone, with its first 12 lines', () => {
        const error = Array.from({ length: 20 }, (_, i) => `line ${i + 1}`).join('\n');
        const failure = stepFailure(error, []);
        assert.equal(failure.summary, 'line 1');
        assert.deepEqual(failure.lines, Array.from({ length: 12 }, (_, i) => `line ${i + 1}`));
    });
});

test.describe('endFailure()', () => {
    test('passes when nothing arrived after the last step', () => {
        assert.equal(endFailure([]), null);
    });

    test('fails on a problem that arrived after the last step', () => {
        assert.deepEqual(endFailure(['GET /api/slow answered 503']), {
            lines: ['GET /api/slow answered 503'],
            summary: 'after the last step: GET /api/slow answered 503',
        });
    });

    test('fails when the wait after the last step threw (the page closed or crashed)', () => {
        const error = 'page.waitForTimeout: Target page, context or browser has been closed\nCall log:\n  - waiting';
        assert.deepEqual(endFailure([], error), {
            lines: ['page.waitForTimeout: Target page, context or browser has been closed', 'Call log:', '  - waiting'],
            summary: 'after the last step: page.waitForTimeout: Target page, context or browser has been closed',
        });
    });

    test('names the problems before the error of the wait', () => {
        assert.deepEqual(endFailure(['page error: kaput'], 'page.waitForTimeout: Target crashed'), {
            lines: ['page error: kaput', 'page.waitForTimeout: Target crashed'],
            summary: 'after the last step: page error: kaput; page.waitForTimeout: Target crashed',
        });
    });

    test('passes with no problem and a null error', () => {
        assert.equal(endFailure([], null), null);
    });
});

test.describe('CLI', () => {
    const cli = (args, env = {}) =>
        spawnSync(process.execPath, [DRIVER, ...args], {
            encoding: 'utf8',
            env: { ...process.env, E2E_BASE_URL: 'http://127.0.0.1:9', ...env },
        });
    const pngs = (dir) => (fs.existsSync(dir) ? fs.readdirSync(dir).filter((f) => f.endsWith('.png')) : []);

    test('without arguments: usage, exit 2', () => {
        const r = cli([]);
        assert.equal(r.status, 2);
        assert.equal(r.stderr, 'usage: browser-walk.cjs <steps.json> <out-dir>\n');
        assert.equal(r.stdout, '');
    });

    test('a missing steps file: exit 2, no PNG', () => {
        const dir = tmp();
        const out = path.join(dir, 'run');
        const r = cli([path.join(dir, 'missing.json'), out]);
        assert.equal(r.status, 2);
        assert.match(r.stderr, new RegExp(`^walk: cannot read ${dir}/missing\\.json: ENOENT`));
        assert.deepEqual(pngs(out), []);
    });

    test('invalid JSON: exit 2, no PNG', () => {
        const dir = tmp();
        const file = path.join(dir, 'steps.json');
        fs.writeFileSync(file, '{ "steps": [ ');
        const r = cli([file, dir]);
        assert.equal(r.status, 2);
        assert.match(r.stderr, new RegExp(`^walk: ${file} is not valid JSON: `));
        assert.deepEqual(pngs(dir), []);
    });

    test('an invalid steps file: every error, exit 2, no PNG, Playwright never loaded', () => {
        const dir = tmp();
        const out = path.join(dir, 'run');
        const file = path.join(dir, 'steps.json');
        fs.writeFileSync(file, JSON.stringify({ steps: [{ name: 'x', do: 'see' }, { name: 'y', do: 'constructor' }] }));
        const r = cli([file, out]);
        assert.equal(r.status, 2);
        assert.equal(
            r.stderr,
            [
                `walk: ${file} has 2 errors:`,
                '  - step 01 "x": needs a target: role, label, text or css',
                '  - step 02 "y": "do" "constructor" is not one of: register, goto, click, fill, press, see, absent, wait',
                '',
            ].join('\n'),
        );
        assert.equal(r.stdout, '');
        assert.equal(fs.existsSync(out), false);
    });

    test('one error says "has 1 error:"', () => {
        const dir = tmp();
        const file = path.join(dir, 'steps.json');
        fs.writeFileSync(file, '{ "steps": [ { "name": "x", "do": "see" } ] }');
        const r = cli([file, path.join(dir, 'run')]);
        assert.equal(r.status, 2);
        assert.equal(r.stderr.split('\n')[0], `walk: ${file} has 1 error:`);
    });
});
