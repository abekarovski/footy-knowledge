# Which agent does what

For `footy-work-issue` and `footy-resume-issue`. The session running the skill is Sonnet and orchestrates: it splits
the work, dispatches, judges the results, walks the browser and talks to the user. Everything else goes to agents.

| Work | `subagent_type` | Model |
|---|---|---|
| The implementation and work plan of an issue | `footy-planner` | Fable 5.2, high effort, 30 minutes of planning time (`agent-clock.py`) |
| Finding out why something fails or how something behaves, when the output at hand doesn't show it | `footy-investigator` | Opus 5.5 |
| Code review | `footy-reviewer` | Opus 5.5 |
| Writing or fixing code and tests, resolving merge conflicts | `footy-coder` | Sonnet 5.5 |
| Running tests, checks and scripts, collecting output, web lookups and crawling, any other mechanical job | `footy-runner` | Haiku 5.5 |

Each definition (`.claude/agents/`) pins the model and effort: pass no `model` or `effort`. Never `fork`, never an
agent type that isn't in the table.

## Fast

- Everything that doesn't depend on something unfinished is dispatched at once: all its Agent calls in **one
  message**. There is no fixed limit: as many agents as there are independent pieces of work.
- Start a piece the moment what it depends on is done; don't wait for the rest of its wave.
- Dispatch every workstream on the plan's recommended answers at once and ask the open plan questions while the coders
  run. Hold back only a workstream the plan marks as depending on a question. An answer other than the recommendation
  goes to the coder of the affected workstream (SendMessage) with the exact change.
- Long commands of your own (the stack's `up`, `footy-deploy`'s script) run in the background while agents work.

## Cheap

- No agent for what one or two tool calls of your own settle (a `git` or `gh` read, one status script).
- Opus only for the two Opus rows. A failure whose cause is in its output goes straight to a coder.
- Prompts point to files (`issue.md`, `followups.md`, `plan.md`, a log) instead of pasting them. Name the sections the
  agent needs.
- Don't read into your own context what only an agent needs: not the whole plan, not full test logs, not the diff
  before the review.
- The planner plans only and has 30 minutes; a plan that did not get written is not planned a second time in the same
  run (`footy-work-issue` step 4a).
- A follow-up on an agent's own work (a fix in its files, a re-review of the fix, a revised plan) goes to that agent
  with SendMessage, which keeps its context. A new agent only when it is gone or the work is another's.
- Never two agents on the same file, never the same job twice, one runner per set of commands that can run side by
  side.
- Never a test, check or run beyond the written mapping, never the same one twice on unchanged code.
