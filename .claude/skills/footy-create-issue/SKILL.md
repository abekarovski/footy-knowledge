---
name: footy-create-issue
description: Turns a raw idea into a well-formed GitHub issue in the Footy Knowledge quiz repo (abekarovski/footy-knowledge) AND a full implementation plan posted as a comment on it, in one run — drafts title/description/acceptance criteria (Haiku), files the issue, adds it to project board 4 as To Do, then has the footy-planner agent (Opus) write the plan and posts it. Use whenever the user wants to file, open or create a new GitHub ticket/issue for a feature, bug or task in footy-knowledge / Footy Knowledge, or wants both a ticket and a plan for one at once. Not for North Plan Digital or Zoho Sprints tickets.
argument-hint: <description of what's needed>
---

# footy-create-issue

Turns a raw idea (`$ARGUMENTS`) into a GitHub issue in `abekarovski/footy-knowledge` **and** an
implementation plan posted as a comment on it.

**Never run `git checkout`/`switch`/`pull`/`stash`/`worktree` or `docker compose` as part of this
skill.** It only creates an issue and a comment through `gh`. A `footy-work-issue` run may have
the main checkout or a worktree mid-flight at the same time (`_shared/worktree-conventions.md`).

## Steps

0. **Locate the checkout.** The skill is linked into `~/.claude/skills/` and can start from any
   directory, but always works on `abekarovski/footy-knowledge`:
   ```bash
   bash "$(readlink -f ~/.claude/skills/footy-create-issue)/../_shared/repo-root.sh" 2>/dev/null \
     || bash .claude/skills/_shared/repo-root.sh
   ```
   If both fail, stop: this machine has no checkout (clone it, run `.claude/skills/install.sh` in
   it). Otherwise the printed path is `$REPO_ROOT`; write it out literally in every command and
   prompt (shell variables don't carry over). Every `gh` command takes
   `-R abekarovski/footy-knowledge`.

1. **Get real context.** Read `$REPO_ROOT/CLAUDE.md` and `$REPO_ROOT/README.md` if not read
   earlier in this conversation. Footy Knowledge is a football quiz in five games (Longest Word,
   Connections, Quickfire, Step by Step, Associations): Laravel 13 API + Vue 3 SPA, MySQL, Docker;
   accounts, leaderboards and 1v1 duels; `docs/reference/artifact.html` is the original
   single-file quiz and the source of truth for rules, texts and scoring, not for look and CSS.
   Pull concrete details (files, models, games, routes) into the draft so it is specific to this
   codebase.

2. **Draft the issue with one Agent call: `subagent_type: "general-purpose"`, `model: "haiku"`.**
   Don't draft it yourself. The prompt is self-contained and includes:
   - The raw request, verbatim: `$ARGUMENTS`.
   - A short summary of the project from `CLAUDE.md` and the concrete details from step 1.
   - When the request refers to a design worked out earlier in this conversation, the concrete
     decisions written out: the agent has no memory of this conversation.
   - Instructions to produce exactly:
     - A **concise, specific title**.
     - A **human-readable description**: the problem or capability, why it matters, context.
     - An **`## Acceptance Criteria`** section as a checklist (`- [ ] ...`) of objectively
       verifiable conditions. Player-facing behaviour is stated so it can become a Playwright
       spec; API behaviour so it can become a Pest test.
   - Output shape: `TITLE: ...` on its own line, the body below it.
   - The writing rules: plain and direct, no emojis, no AI attribution.

3. **File the issue.** Split title from body, write the body to a file in the scratchpad
   directory, then:
   ```
   gh issue create -R abekarovski/footy-knowledge --title "<title>" --body-file <file>
   ```
   The returned URL ends in `/issues/<number>`.

4. **Plan it with one Agent call: `subagent_type: "footy-planner"`.** (The agent is defined in
   `$REPO_ROOT/.claude/agents/footy-planner.md`, runs on Opus and is read only.) The prompt
   includes the issue's number, full title and body, and `$REPO_ROOT` written out, asking for the
   plan in the agent's structure (Context, Recommended approach, Critical files to modify, Tests
   (written first), Verification, Open questions).

5. **Post the plan** as an issue comment: write it to a scratchpad file, then
   `gh issue comment <number> -R abekarovski/footy-knowledge --body-file <file>`.

6. **Set the status.** Follow "How a skill moves the status" in
   `$REPO_ROOT/.claude/skills/_shared/issue-status-mapping.md` for the `footy-create-issue` row
   (`To Do`). Once, after step 5.

7. **Report**: the issue URL, the title, and the plan's open questions, if any.

## Notes

- Steps run in order: no issue before the draft, no plan before the issue, no status before the
  plan.
- If `gh issue create`/`comment` fails (auth, scope), stop and report it. A failed status move
  alone is not a reason to stop: use the label fallback in `issue-status-mapping.md`.
- Haiku drafts the text, Opus (footy-planner) plans: different classes of work, kept apart.
