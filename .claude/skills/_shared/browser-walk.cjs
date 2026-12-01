#!/usr/bin/env node
'use strict';

/*
 * Headless browser walk for the footy skills: the fallback when the Chrome extension is unavailable
 * (.claude/skills/_shared/browser-walk.md). Run by `issue-stack.sh walk <worktree> <port> <steps.json>` inside the
 * stack's e2e compose service, never by ./e2e.sh (it sits outside src/e2e and is no spec):
 *
 *   node browser-walk.cjs <steps.json> <out-dir>
 *
 * The base URL comes from E2E_BASE_URL (http://localhost:<port> in an issue stack). Playwright is the worktree's own
 * (src/node_modules/playwright, mounted at /var/www/html).
 *
 * Steps file:
 *   { "device": "desktop" | "mobile",          desktop when left out; Desktop Chrome or Pixel 7, reduced motion
 *     "steps": [ { "name": "...", "do": "<action>", ...target, ...fields, "timeout": ms } ] }
 *
 * Actions:
 *   register  optional player (the player's name, max 20; "name" is the step's), email (ending @e2e.test, not
 *             deleted-<digits>@e2e.test), password (min 8); defaults as newPlayer() in src/e2e/support.ts; logs the
 *             browser out (cookies, localStorage, sessionStorage), fills /register, waits for /: each register
 *             switches the one browser to a new player
 *   goto      path (starting with /)
 *   click     target
 *   fill      target, value
 *   press     key, optional target (else the keyboard of the page)
 *   see       target visible (scrolled into view for the screenshot)
 *   absent    target not visible
 *   wait      ms
 * Target: "role" (optional "text" as the accessible name), or "label", or "text", or "css"; optional "exact" (not with
 * css) and "nth" (0-based). "timeout" defaults to 10000 ms, the expect timeout of src/playwright.config.ts.
 *
 * After each passed step NN-<slug>.png lands in <out-dir>; a failed step writes NN-<slug>-failed.png and ends the
 * walk. An uncaught page error or an /api/* response of 500 or above fails the step it arrives in and is printed under
 * it, first, also when the step failed on its own; console errors are printed under their step and fail nothing. After
 * the last step the driver waits for the page's requests once more (at most 3 s): a problem that arrives then, or an
 * error of that wait (the page closed or crashed), fails the last step "after the last step", with a second
 * screenshot NN-<slug>-failed.png when one can still be taken.
 *
 * `require()`d (deploy/tests/browser-walk.test.cjs) it runs nothing and exports validate, slug, stepFailure and
 * endFailure; Playwright is loaded only by a walk that passed validation.
 *
 * Exit codes: 0 every step passed, 1 a step failed, 2 the walk could not run (arguments, steps file, E2E_BASE_URL,
 * output directory or browser start).
 */

const fs = require('node:fs');
const path = require('node:path');

const DEFAULT_TIMEOUT = 10_000;
// Before a screenshot: no request in flight for QUIET_MS, waited for at most SETTLE_MS (best effort, never fails).
const QUIET_MS = 300;
const SETTLE_MS = 3_000;
const E2E_DOMAIN = '@e2e.test';
// The address a deleted browser-test account keeps (AccountRules::email() refuses it for a live account).
const DELETED_EMAIL = /^deleted-\d+@e2e\.test$/i;
const DEVICES = { desktop: 'Desktop Chrome', mobile: 'Pixel 7' };
const TARGET_KEYS = ['role', 'text', 'label', 'css', 'exact', 'nth'];
const ACTIONS = {
    register: { target: 'none', fields: ['player', 'email', 'password'] },
    goto: { target: 'none', fields: ['path'] },
    click: { target: 'required', fields: [] },
    fill: { target: 'required', fields: ['value'] },
    press: { target: 'optional', fields: ['key'] },
    see: { target: 'required', fields: [] },
    absent: { target: 'required', fields: [] },
    wait: { target: 'none', fields: ['ms'] },
};

function fail(code, lines) {
    for (const line of [].concat(lines)) console.error(line);
    process.exit(code);
}

const isText = (v) => typeof v === 'string' && v.trim() !== '';
const isCount = (v) => Number.isInteger(v) && v >= 0;
const describe = (v) => JSON.stringify(v) ?? String(v);

/** Every problem in the steps file, as "step NN \"name\": problem" lines; an empty list when the file is valid. */
function validate(walk) {
    const errors = [];
    if (walk === null || typeof walk !== 'object' || Array.isArray(walk)) return ['the file must hold one JSON object'];

    for (const key of Object.keys(walk)) {
        if (!['device', 'steps'].includes(key)) errors.push(`unknown key "${key}" (allowed: device, steps)`);
    }
    if (walk.device !== undefined && !Object.hasOwn(DEVICES, walk.device)) {
        errors.push(`device ${describe(walk.device)} is not one of: ${Object.keys(DEVICES).join(', ')}`);
    }
    if (!Array.isArray(walk.steps) || walk.steps.length === 0) {
        errors.push('steps must be a non-empty array');
        return errors;
    }

    walk.steps.forEach((step, i) => {
        const where = `step ${String(i + 1).padStart(2, '0')}${step && isText(step.name) ? ` "${step.name}"` : ''}`;
        const err = (message) => errors.push(`${where}: ${message}`);
        if (step === null || typeof step !== 'object' || Array.isArray(step)) return err('must be an object');

        if (!isText(step.name)) err('"name" must be a non-empty string');
        // Object.hasOwn: "constructor", "toString" or "__proto__" are not actions.
        if (!Object.hasOwn(ACTIONS, step.do)) return err(`"do" ${describe(step.do)} is not one of: ${Object.keys(ACTIONS).join(', ')}`);
        const action = ACTIONS[step.do];

        const allowed = ['name', 'do', 'timeout', ...action.fields, ...(action.target === 'none' ? [] : TARGET_KEYS)];
        for (const key of Object.keys(step)) {
            if (!allowed.includes(key)) err(`unknown key "${key}" for "${step.do}" (allowed: ${allowed.join(', ')})`);
        }
        if (step.timeout !== undefined && !(Number.isInteger(step.timeout) && step.timeout > 0)) {
            err('"timeout" must be a positive integer (ms)');
        }

        const kinds = ['role', 'label', 'text', 'css'].filter((k) => step[k] !== undefined);
        // With role, text is the accessible name, not a target kind of its own.
        const own = step.role !== undefined ? kinds.filter((k) => k !== 'text') : kinds;
        if (action.target === 'required' && own.length === 0) err('needs a target: role, label, text or css');
        if (action.target !== 'none') {
            if (own.length > 1) err(`one target only, got ${own.join(' and ')}`);
            for (const k of kinds) if (!isText(step[k])) err(`"${k}" must be a non-empty string`);
            if (step.exact !== undefined && typeof step.exact !== 'boolean') err('"exact" must be true or false');
            if (step.exact !== undefined && own.includes('css')) err('"exact" does not apply to css');
            if (step.exact !== undefined && step.role !== undefined && step.text === undefined) err('"exact" needs "text" with "role"');
            if (step.nth !== undefined && !isCount(step.nth)) err('"nth" must be an integer of 0 or more');
            if (own.length === 0 && (step.exact !== undefined || step.nth !== undefined)) err('"exact" and "nth" need a target');
        }

        switch (step.do) {
            case 'register':
                if (step.player !== undefined && !(isText(step.player) && step.player.length <= 20)) err('"player" must be a name of 1 to 20 characters');
                if (step.email !== undefined && !(isText(step.email) && step.email.endsWith(E2E_DOMAIN) && step.email.length > E2E_DOMAIN.length)) {
                    err(`"email" must end in ${E2E_DOMAIN}, so e2e:prune deletes the account`);
                } else if (step.email !== undefined && DELETED_EMAIL.test(step.email)) {
                    err(`"email" deleted-<digits>${E2E_DOMAIN} is reserved for deleted accounts`);
                }
                if (step.password !== undefined && !(typeof step.password === 'string' && step.password.length >= 8)) {
                    err('"password" must be a string of at least 8 characters');
                }
                break;
            case 'goto':
                if (!(isText(step.path) && step.path.startsWith('/'))) err('"path" must start with /');
                break;
            case 'fill':
                if (typeof step.value !== 'string') err('"value" must be a string');
                break;
            case 'press':
                if (!isText(step.key)) err('"key" must be a non-empty string, e.g. "Enter"');
                break;
            case 'wait':
                if (!isCount(step.ms)) err('"ms" must be an integer of 0 or more');
                break;
        }
    });
    return errors;
}

/** The defaults of newPlayer() in src/e2e/support.ts. */
function newPlayer() {
    const id = `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;
    return { name: `E2E ${id.slice(-6)}`, email: `e2e-${id}${E2E_DOMAIN}`, password: `pw-${id}-secret` };
}

function locate(page, step) {
    const exact = step.exact === true;
    let locator;
    if (step.role !== undefined) locator = page.getByRole(step.role, step.text !== undefined ? { name: step.text, exact } : {});
    else if (step.label !== undefined) locator = page.getByLabel(step.label, { exact });
    else if (step.text !== undefined) locator = page.getByText(step.text, { exact });
    else if (step.css !== undefined) locator = page.locator(step.css);
    else return null;
    return step.nth !== undefined ? locator.nth(step.nth) : locator;
}

/**
 * Logs the browser out: the session is Laravel's session cookie (Sanctum, src/resources/js/api.ts), so without
 * cookies /api/auth/me answers 401 and the router lets /register show its form (a player is sent to Home). The page's
 * storage goes too, so the next player starts with none of the last one's (localStorage only on the app's origin).
 */
async function logOut(page, origin) {
    await page.context().clearCookies();
    if (new URL(page.url()).origin === origin) {
        await page.evaluate(() => {
            localStorage.clear();
            sessionStorage.clear();
        });
    }
}

/** Runs one step; resolves with lines to print under it (the account of register), throws when it fails. */
async function run(page, step, timeout, origin) {
    const target = locate(page, step);
    switch (step.do) {
        case 'register': {
            const fallback = newPlayer();
            const player = {
                name: step.player ?? fallback.name,
                email: step.email ?? fallback.email,
                password: step.password ?? fallback.password,
            };
            await logOut(page, origin);
            await page.goto('/register', { timeout });
            // The labels and the button of src/resources/js/pages/Register.vue, filled as register() in support.ts.
            await page.getByLabel('Your name').fill(player.name, { timeout });
            await page.getByLabel('Email').fill(player.email, { timeout });
            await page.getByLabel('Password', { exact: true }).fill(player.password, { timeout });
            await page.getByLabel('Password again').fill(player.password, { timeout });
            await page.getByRole('button', { name: 'Create account' }).click({ timeout });
            await page.waitForURL((url) => url.pathname === '/', { timeout });
            return [`account: name="${player.name}" email=${player.email} password=${player.password}`];
        }
        case 'goto':
            await page.goto(step.path, { timeout });
            return [];
        case 'click':
            await target.click({ timeout });
            return [];
        case 'fill':
            await target.fill(step.value, { timeout });
            return [];
        case 'press':
            if (target) await target.press(step.key, { timeout });
            else await page.keyboard.press(step.key);
            return [];
        case 'see':
            await target.waitFor({ state: 'visible', timeout });
            // The screenshot shows the viewport: bring what was seen into it.
            await target.scrollIntoViewIfNeeded({ timeout });
            return [];
        case 'absent':
            await target.waitFor({ state: 'hidden', timeout });
            return [];
        case 'wait':
            await page.waitForTimeout(step.ms);
            return [];
    }
    throw new Error(`unknown action ${step.do}`);
}

const slug = (name) =>
    name
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 40)
        .replace(/-+$/, '') || 'step';

/** Waits until no request of the page has been in flight for QUIET_MS, at most SETTLE_MS. */
async function settle(page, inFlight) {
    const end = Date.now() + SETTLE_MS;
    let quietSince = null;
    while (Date.now() < end) {
        if (inFlight.size > 0) quietSince = null;
        else if ((quietSince ??= Date.now()) <= Date.now() - QUIET_MS) return;
        await page.waitForTimeout(50);
    }
}

// Playwright errors carry a call log after the first line; ANSI colours only in a terminal, stripped anyway.
const plain = (text) => String(text).replace(/\u001b\[[0-9;]*m/g, '');

const ERROR_LINES = 12;

/**
 * Whether a step failed: null when it passed, else the lines to print under it and the summary for the final
 * `walk: step NN ... failed:` line. The problems (an /api/* 5xx, an uncaught page error) come first, so an app fault
 * is never hidden behind the step's own error (e.g. a `see` that timed out because POST /api/games answered 500).
 */
function stepFailure(error, problems) {
    if (error === null && problems.length === 0) return null;
    const errorLines = error === null ? [] : error.split('\n').slice(0, ERROR_LINES);
    return { lines: [...problems, ...errorLines], summary: [...problems, ...errorLines.slice(0, 1)].join('; ') };
}

/**
 * Whether the walk fails on what arrived after the last step's screenshot or on an error of the wait for it (the page
 * closed or crashed): null when neither. The problems come first, as in stepFailure().
 */
function endFailure(problems, error = null) {
    if (error === null && problems.length === 0) return null;
    const errorLines = error === null ? [] : error.split('\n').slice(0, ERROR_LINES);
    return { lines: [...problems, ...errorLines], summary: `after the last step: ${[...problems, ...errorLines.slice(0, 1)].join('; ')}` };
}

async function main() {
    const args = process.argv.slice(2);
    if (args.length !== 2) fail(2, 'usage: browser-walk.cjs <steps.json> <out-dir>');
    const [stepsFile, outDir] = args;

    let source;
    try {
        source = fs.readFileSync(stepsFile, 'utf8');
    } catch (e) {
        fail(2, `walk: cannot read ${stepsFile}: ${e.message}`);
    }
    let walk;
    try {
        walk = JSON.parse(source);
    } catch (e) {
        fail(2, `walk: ${stepsFile} is not valid JSON: ${e.message}`);
    }
    const errors = validate(walk);
    if (errors.length > 0) {
        fail(2, [`walk: ${stepsFile} has ${errors.length} error${errors.length === 1 ? '' : 's'}:`, ...errors.map((e) => `  - ${e}`)]);
    }

    const baseURL = process.env.E2E_BASE_URL;
    if (!isText(baseURL)) fail(2, 'walk: E2E_BASE_URL is not set');
    const origin = new URL(baseURL).origin;
    try {
        fs.mkdirSync(outDir, { recursive: true });
        fs.accessSync(outDir, fs.constants.W_OK);
    } catch (e) {
        fail(2, `walk: cannot write to ${outDir}: ${e.message}`);
    }

    const { chromium, devices } = require(require.resolve('playwright', { paths: ['/var/www/html'] }));
    const device = walk.device ?? 'desktop';

    let browser;
    try {
        browser = await chromium.launch();
    } catch (e) {
        fail(2, `walk: the browser did not start: ${plain(e.message).split('\n')[0]}`);
    }
    const context = await browser.newContext({ ...devices[DEVICES[device]], reducedMotion: 'reduce', baseURL, ignoreHTTPSErrors: true });
    const page = await context.newPage();

    // What happened while a step ran: problems fail it, console errors are only printed. An event that arrives
    // between two steps counts for the next one.
    let problems = [];
    let consoleErrors = [];
    page.on('pageerror', (e) => problems.push(`page error: ${plain(e.message).split('\n')[0]}`));
    page.on('response', (r) => {
        const url = new URL(r.url());
        if (url.origin === origin && url.pathname.startsWith('/api/') && r.status() >= 500) {
            problems.push(`${r.request().method()} ${url.pathname} answered ${r.status()}`);
        }
    });
    page.on('console', (m) => {
        const where = m.location().url;
        if (m.type() === 'error') consoleErrors.push(`${plain(m.text()).split('\n')[0]}${where ? ` (${where})` : ''}`);
    });
    // The page's requests in flight, so a screenshot shows the page after its reads came back (settle()).
    const inFlight = new Set();
    page.on('request', (r) => inFlight.add(r));
    page.on('requestfinished', (r) => inFlight.delete(r));
    page.on('requestfailed', (r) => inFlight.delete(r));

    console.log(`walk: ${walk.steps.length} steps, ${device} (${DEVICES[device]}), ${baseURL}, screenshots in ${outDir}`);
    let code = 0;
    for (const [i, step] of walk.steps.entries()) {
        const nn = String(i + 1).padStart(2, '0');
        const timeout = step.timeout ?? DEFAULT_TIMEOUT;
        let notes = [];
        let error = null;
        try {
            notes = await run(page, step, timeout, origin);
        } catch (e) {
            error = plain(e.message).trimEnd();
        }
        let shot = null;
        try {
            await settle(page, inFlight);
            shot = await page.screenshot({ timeout });
        } catch (e) {
            error ??= `screenshot: ${plain(e.message).trimEnd()}`;
        }
        const failure = stepFailure(error, problems);

        const file = `${nn}-${slug(step.name)}${failure ? '-failed' : ''}.png`;
        if (shot) fs.writeFileSync(path.join(outDir, file), shot);
        console.log(`${nn} ${step.do.padEnd(8)} "${step.name}": ${failure ? 'failed' : 'passed'}${shot ? ` (${file})` : ' (no screenshot)'}`);
        for (const note of notes) console.log(`     ${note}`);
        for (const c of consoleErrors) console.log(`     console error: ${c}`);
        problems = [];
        consoleErrors = [];
        if (failure) {
            for (const line of failure.lines) console.log(`     ${line}`);
            console.log(`walk: step ${nn} "${step.name}" failed: ${failure.summary}`);
            code = 1;
            break;
        }
    }

    // A problem can arrive after the last step's screenshot (a slow /api/* 5xx): wait for the page once more and
    // fail the last step when one did, with a second screenshot that shows the page after it.
    if (code === 0) {
        const last = walk.steps.length - 1;
        const step = walk.steps[last];
        const nn = String(last + 1).padStart(2, '0');
        let error = null;
        try {
            await settle(page, inFlight);
        } catch (e) {
            error = plain(e.message).trimEnd();
        }
        const failure = endFailure(problems, error);
        if (failure || consoleErrors.length > 0) {
            let file = null;
            if (failure) {
                file = `${nn}-${slug(step.name)}-failed.png`;
                try {
                    fs.writeFileSync(path.join(outDir, file), await page.screenshot({ timeout: step.timeout ?? DEFAULT_TIMEOUT }));
                } catch {
                    file = null;
                }
            }
            const result = failure ? `failed${file ? ` (${file})` : ' (no screenshot)'}` : 'console errors';
            console.log(`${nn} ${step.do.padEnd(8)} "${step.name}": after the last step: ${result}`);
            for (const c of consoleErrors) console.log(`     console error: ${c}`);
            if (failure) {
                for (const line of failure.lines) console.log(`     ${line}`);
                console.log(`walk: step ${nn} "${step.name}" failed: ${failure.summary}`);
                code = 1;
            }
        }
    }
    if (code === 0) console.log(`walk: ${walk.steps.length} steps passed`);

    // A crashed page can make close() throw; the walk's result is decided already.
    await browser.close().catch(() => {});
    process.exit(code);
}

module.exports = { validate, slug, stepFailure, endFailure };

if (require.main === module) main().catch((e) => fail(2, `walk: ${plain(e.stack ?? e)}`));
