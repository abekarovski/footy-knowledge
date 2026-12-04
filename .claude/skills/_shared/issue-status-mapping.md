# Issue status mapping

Four of the seven footy skills (`footy-create-issue`, `footy-work-issue`, `footy-resume-issue`,
`footy-deploy`) move the GitHub issue on the project board when they finish a stage. `footy-review-issue` and
`footy-qa-issue` are standalone, on-demand tools: they report but never move the status;
`footy-work-issue` and `footy-resume-issue` run the same review and QA inline and act on the
outcome. `footy-refine-issue` never moves the status either. The board's identity (owner, project
number, field and option IDs) lives only in `.claude/skills/_shared/github-project-config.json`.

The `gh project` commands need the `project` scope on the GitHub CLI token (`read:project` is not
enough). `.claude/skills/install.sh --check` reports a token without it; fix it with
`gh auth refresh -s project`. Without it, use the label fallback at the end of this file.

## The board's columns

Board: https://github.com/users/abekarovski/projects/4 (Status field).

```
To Do --(work starts)--> In progress --(review + QA pass)--> Ready for merge --(merge, footy-deploy)--> Done
                              |   ^
                              |   +--(footy-resume-issue starts)--+
                              |                                   |
                              +--(3 fix rounds fail)----> On hold -+
```

Not drawn: `In progress --(planning did not finish)--> To Do` (`footy-work-issue` step 4a).

Manual transitions:
- `Ready for merge -> Done`: a merge by hand. The PR body's `Closes #<id>` closes the issue, but the
  board's built-in workflows ("Item closed", "Pull request merged", "Auto-close issue") are disabled:
  nothing moves a closed issue to `Done`, so set `Done` by hand (steps below).
- A held ticket can always be picked up by hand instead of through `footy-resume-issue`.

## Mapping

| Skill | Trigger | Target status |
|---|---|---|
| `footy-create-issue` | issue created | `To Do` |
| `footy-work-issue` | worktree created, work is starting | `In progress` |
| `footy-work-issue` | planning did not finish within the 30-minute limit (worktree and stack removed) | `To Do` |
| `footy-work-issue` | PR opened, inline review + QA both pass | `Ready for merge` |
| `footy-work-issue` | still failing after 3 fix rounds, or the walk could not run (draft PR) | `On hold` |
| `footy-resume-issue` | existing branch picked back up | `In progress` |
| `footy-resume-issue` | fix pushed, inline review + QA both pass | `Ready for merge` |
| `footy-resume-issue` | still failing after 3 fix rounds, or the walk could not run (draft PR) | `On hold` |
| `footy-deploy` (also run by `footy-work-issue` and `footy-resume-issue` after `Ready for merge`) | PR merged and the staging deploy verified | `Done` (closes the issue when the PR did not; sets `Done`) |

## How a skill moves the status

1. Read `$REPO_ROOT/.claude/skills/_shared/github-project-config.json` for `owner`,
   `project_number`, `project_id`, `status_field_id` and the option id of the target status
   (`status_options`).
2. Find or add the issue's project item:
   ```
   gh project item-add 4 --owner abekarovski --url <issue-url> --format json
   ```
   Safe when the issue is already on the board: it returns the existing item. Save its `id`.
3. Set the status:
   ```
   gh project item-edit --id <item-id> --project-id <project_id> --field-id <status_field_id> --single-select-option-id <option-id>
   ```
4. Check it on the item itself (`gh project item-list` lags a few seconds behind an edit and can
   show the old status):
   ```
   gh api graphql -f query='query($i:ID!){node(id:$i){... on ProjectV2Item{fieldValueByName(name:"Status"){... on ProjectV2ItemFieldSingleSelectValue{name}}}}}' -f i=<item-id> --jq .data.node.fieldValueByName.name
   ```
   It prints the new status name.

If the config is missing, an id can't be resolved, or `gh project` fails for lack of the `project`
scope, fall back to labels instead of failing the skill: the status name lowercased and hyphenated.
`--add-label` fails on a label that doesn't exist, so create it first (`--force` makes that a
no-op when it exists):
```
gh label create "status:<new-status>" -R abekarovski/footy-knowledge --force
gh issue edit <id> -R abekarovski/footy-knowledge --add-label "status:<new-status>" --remove-label "status:<previous-status>"
```
e.g. `status:to-do`, `status:in-progress`, `status:on-hold`, `status:ready-for-merge`. Pass
`--remove-label` only for a label that is present (`gh issue view <id> -R abekarovski/footy-knowledge --json labels`).
Tell the user the fallback was used and why.

## Changing the board

Replace the values in `github-project-config.json`: `gh project list --owner <owner>` for the
number, `gh project view <number> --owner <owner> --format json --jq .id` for `project_id`, and
`gh project field-list <number> --owner <owner> --format json` for the Status field and option
ids. When the columns themselves change, update the diagram and the Mapping table above too.
