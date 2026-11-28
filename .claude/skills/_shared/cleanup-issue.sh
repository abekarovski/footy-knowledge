#!/usr/bin/env bash
#
# cleanup-issue.sh — remove everything the footy issue skills left behind for one issue.
#
# For issue <id> it finds, under <parent-of-repo>/footy-knowledge-worktrees/:
#   <id>-<slug>   the footy-work-issue / footy-resume-issue worktree (stack footy-<10000+id>)
#   qa-<id>       a footy-qa-issue worktree that was left behind   (stack footy-<20000+id>)
# and for each: stops and removes its Docker stack (issue-stack.sh down), removes the worktree,
# and deletes the local branch. A branch whose PR is merged on GitHub is deleted with -D (a
# squash merge never looks merged to git); any other branch only with -d, so unmerged work stays.
# A worktree with uncommitted changes is left alone and reported.
#
# Usage: bash .claude/skills/_shared/cleanup-issue.sh <issue-id> [--dry-run]
# Log:   ~/.local/state/claude-runs/footy-cleanup-issue-<timestamp>.log

set -euo pipefail
log=~/.local/state/claude-runs/footy-cleanup-issue-$(date +%Y%m%d-%H%M%S).log; mkdir -p "${log%/*}"; exec > >(tee -a "$log") 2>&1

id="${1:-}"; dry=0
[ "${2:-}" = "--dry-run" ] && dry=1
[[ "$id" =~ ^[0-9]+$ ]] || { echo "usage: cleanup-issue.sh <issue-id> [--dry-run]" >&2; exit 2; }

here="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd -P)"
repo_root="$(dirname "$(git -C "$here" rev-parse --path-format=absolute --git-common-dir)")"
worktrees_dir="$(dirname "$repo_root")/$(basename "$repo_root")-worktrees"
repo="$(python3 -I -c 'import json,sys; print(json.load(open(sys.argv[1]))["repo"])' "$here/github-project-config.json")"
run() { if [ "$dry" = 1 ]; then echo "dry-run: $*"; else "$@"; fi; }
say() { [ "$dry" = 1 ] || echo "$@"; }

found=0; problems=0
while IFS=$'\t' read -r path branch; do
  name="$(basename "$path")"
  case "$name" in
    "$id"-*) port=$((10000 + id)) ;;
    "qa-$id") port=$((20000 + id)) ;;
    *) continue ;;
  esac
  [ "$(dirname "$path")" = "$worktrees_dir" ] || continue
  found=1
  echo "== $name (stack footy-$port, branch ${branch:-detached})"

  if [ -n "$(git -C "$path" status --porcelain 2>/dev/null)" ]; then
    echo "SKIP    $path has uncommitted changes; nothing removed"
    git -C "$path" status --short | sed 's/^/        /'
    problems=$((problems+1)); continue
  fi

  run bash "$here/issue-stack.sh" down "$path" "$port"
  run git -C "$repo_root" worktree remove "$path"
  say "removed worktree $path"

  if [ -n "$branch" ]; then
    merged="$(gh pr list -R "$repo" --head "$branch" --state merged --json number --jq 'length' 2>/dev/null || echo 0)"
    if [ "$merged" != "0" ]; then
      run git -C "$repo_root" branch -D "$branch" && say "deleted branch $branch (PR merged)"
    elif run git -C "$repo_root" branch -d "$branch"; then
      say "deleted branch $branch"
    else
      echo "KEPT    branch $branch: not merged and its PR is not merged"
      problems=$((problems+1))
    fi
  fi
done < <(git -C "$repo_root" worktree list --porcelain | awk '
  /^worktree /{ if (p) print p "\t" b; p=substr($0,10); b="" }
  /^branch /{ b=substr($0,8); sub("^refs/heads/","",b) }
  END{ if (p) print p "\t" b }')

[ "$found" = 1 ] || echo "no worktree for issue $id under $worktrees_dir"
echo
echo "log: $log"
[ "$problems" = 0 ]
