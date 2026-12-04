## What and why

<!-- What changes, and the issue it closes (Closes #...). -->

## Checks

- [ ] `docker compose run --rm artisan test` passes
- [ ] `./e2e.sh` passes and the flow was walked in the browser
- [ ] `bash deploy/tests/run.sh` passes (when `deploy/` or `.github/` changes)

## Content (only when `src/database/content/` changes)

Reviewer checklist and source rules: [src/database/content/README.md](https://github.com/abekarovski/footy-knowledge/blob/main/src/database/content/README.md).

- [ ] Every changed hand-written item has two independent sources, one of them tier 1 or tier 2, and the reviewer opened it (generated items: see "Generated items" in the pack README)
- [ ] Quickfire: exactly one option is right
- [ ] Aliases reviewed like answers; none is broad enough to accept someone else
- [ ] Clues written fresh in English; nothing copied from Wikipedia or other sites
- [ ] `facts_as_of` set on facts that can change
- [ ] `docker compose run --rm artisan content:sync --dry-run` passes and shows only the expected changes
