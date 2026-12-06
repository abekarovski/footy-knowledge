/**
 * The Step by Step puzzle on screen, named by its pack key. Many generated puzzles share a first clue ("Born in
 * 1987"), so the clue alone does not name the puzzle. The local-only GET /api/dev/steps gives the pack key and the
 * first clue of the player's newest plays; the key names one puzzle of the content files.
 *
 * Plain ESM with no import: Playwright loads it from support.ts, and deploy/tests/step-lookup.test.mjs runs it in
 * Node without a browser over the committed content files.
 */

/**
 * @template {{ key: string, steps: string[] }} T
 * @param {T[]} puzzles the Step by Step puzzles of the content files
 * @param {{ game_id: number, key: string | null, clue: string }[]} entries the `data` of GET /api/dev/steps
 * @param {string} clue the trimmed text of the first clue on screen
 * @returns {T} the element of `puzzles` the clue on screen belongs to
 */
export function identifyStep(puzzles, entries, clue) {
    const shown = entries.filter((e) => e.clue === clue);
    if (shown.length === 0) {
        throw new Error(`No play of GET /api/dev/steps starts with the clue "${clue}"`);
    }

    const keys = [...new Set(shown.map((e) => e.key))];
    if (keys.length > 1) {
        throw new Error(`The clue "${clue}" starts ${keys.length} different puzzles among the player's plays: ${keys.join(', ')}`);
    }
    if (keys[0] === null) {
        throw new Error(`The puzzle starting "${clue}" has no pack key`);
    }

    const found = puzzles.filter((p) => p.key === keys[0]);
    if (found.length !== 1) {
        throw new Error(`${found.length} Step by Step puzzles of the content files have the key "${keys[0]}"`);
    }
    if (found[0].steps[0] !== clue) {
        throw new Error(`Step by Step "${keys[0]}" starts "${found[0].steps[0]}" in the content files, not "${clue}"`);
    }

    return found[0];
}
