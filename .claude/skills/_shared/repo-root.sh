#!/usr/bin/env bash
#
# repo-root.sh — print the root of the main footy-knowledge checkout this script belongs to.
#
# The issue skills are linked into ~/.claude/skills/ (see ../install.sh) and can start from any
# directory, so they never trust the current directory to be this repo. Every skill's step 0
# runs this script through its own link:
#
#   bash "$(readlink -f ~/.claude/skills/<skill>)/../_shared/repo-root.sh" 2>/dev/null \
#     || bash .claude/skills/_shared/repo-root.sh
#
# The answer comes from where this file lives, not from the current directory. Called from a
# worktree it still prints the main checkout (via the shared .git directory), so worktree paths
# derived from it stay the same for every run.

set -euo pipefail

here="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd -P)"
common="$(git -C "$here" rev-parse --path-format=absolute --git-common-dir)"
dirname "$common"
