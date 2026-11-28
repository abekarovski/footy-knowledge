// Prints the prototype's DATA object (docs/reference/artifact.html) as JSON, by evaluating the object literal itself,
// so every string stays exactly as written. Regenerate the seed file with:
//   docker compose run --rm -T --no-deps --entrypoint node npm -e "$(cat docs/reference/extract-data.cjs)" \
//     < docs/reference/artifact.html > src/database/seeders/data/prototype.json
const fs = require('fs');
const html = fs.readFileSync(process.argv[2] ?? 0, 'utf8');
const start = html.indexOf('const DATA={');
const end = html.indexOf('\n};', start);
if (start < 0 || end < 0) {
    throw new Error('DATA object not found');
}
const DATA = new Function(html.slice(start, end + 3) + '\nreturn DATA;')();
process.stdout.write(JSON.stringify(DATA, null, 2) + '\n');
