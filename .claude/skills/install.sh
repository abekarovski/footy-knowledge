#!/usr/bin/env bash
#
# install.sh — make this repo's footy-* issue skills and their agents available on this machine.
#
# Claude Code already loads .claude/skills/ and .claude/agents/ while it runs inside this checkout.
# This script also links each skill folder into ~/.claude/skills/ and each footy-*.md agent into
# ~/.claude/agents/, so /footy-work-issue, /footy-create-issue etc. work from any directory. Other
# agents in .claude/agents/ (e.g. investigator) stay project-only: they load inside this checkout
# and are never linked, so a generic name doesn't leak into every other project. The
# skills always target abekarovski/footy-knowledge and find this checkout through the link,
# whatever the current directory is.
#
# Links are symlinks, so a `git pull` here updates the installed skills with no reinstall.
# It also checks that the GitHub CLI token has the `project` scope the skills need to move
# issues on the project board.
#
# Usage:
#   .claude/skills/install.sh           # link every skill and agent
#   .claude/skills/install.sh --list    # show what would be linked, do nothing
#   .claude/skills/install.sh --check   # verify links + gh scope (exit 1 on any problem)
#
# Run it from the main checkout, not a git worktree (it refuses, exit 2): links into a worktree
# break when the worktree is removed.
#
# Re-running is safe. Anything already at a target that isn't a link to this checkout is moved
# to ~/.claude/skill-backups/<name>.bak-YYYYmmddHHMMSS first. Links into this checkout whose
# skill was deleted or renamed are removed.

set -euo pipefail

SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
DEST_DIR="${CLAUDE_SKILLS_DIR:-$HOME/.claude/skills}"
BACKUP_DIR="${CLAUDE_SKILLS_BACKUP_DIR:-$(dirname "$DEST_DIR")/skill-backups}"
AGENTS_SRC_DIR="$(cd "$SRC_DIR/../agents" 2>/dev/null && pwd -P || true)"
AGENTS_DEST_DIR="${CLAUDE_AGENTS_DIR:-$(dirname "$DEST_DIR")/agents}"

MODE="link"
for arg in "$@"; do
  case "$arg" in
    --list) MODE="list" ;;
    --check) MODE="check" ;;
    -h|--help) sed -n '2,/^$/p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "unknown option: $arg" >&2; exit 2 ;;
  esac
done

# Links must point into the main checkout: a worktree's copy disappears with the worktree and
# would take every installed skill on this machine with it.
git_dir="$(git -C "$SRC_DIR" rev-parse --path-format=absolute --git-dir 2>/dev/null || true)"
common_dir="$(git -C "$SRC_DIR" rev-parse --path-format=absolute --git-common-dir 2>/dev/null || true)"
if [ "$MODE" != "list" ] && [ "$git_dir" != "$common_dir" ]; then
  echo "This is a git worktree. Run $(dirname "$common_dir")/.claude/skills/install.sh instead." >&2
  exit 2
fi

mkdir -p "$DEST_DIR" "$AGENTS_DEST_DIR"
problems=0
link_problems=0

# link_one <name> <src> <target>
link_one() {
  local name="$1" src="$2" target="$3"
  case "$MODE" in
    list)
      echo "$name  ->  $target" ;;
    check)
      if [ -L "$target" ] && [ "$(readlink "$target")" = "$src" ]; then
        echo "ok      $name"
      else
        echo "PROBLEM $name: $target is not a link to $src"
        problems=$((problems+1)); link_problems=$((link_problems+1))
      fi ;;
    link)
      if [ -L "$target" ] && [ "$(readlink "$target")" = "$src" ]; then
        echo "ok      $name (already linked)"
        return
      fi
      if [ -e "$target" ] || [ -L "$target" ]; then
        mkdir -p "$BACKUP_DIR"
        backup="$BACKUP_DIR/$name.bak-$(date +%Y%m%d%H%M%S)"
        mv "$target" "$backup"
        echo "backup  $name -> $backup"
      fi
      ln -s "$src" "$target"
      echo "linked  $name" ;;
  esac
}

for skill_path in "$SRC_DIR"/*/; do
  name="$(basename "$skill_path")"
  [ -f "$skill_path/SKILL.md" ] || continue   # _shared/ and anything else without a SKILL.md
  link_one "$name" "${skill_path%/}" "$DEST_DIR/$name"
done

if [ -n "$AGENTS_SRC_DIR" ]; then
  for agent in "$AGENTS_SRC_DIR"/footy-*.md; do
    [ -f "$agent" ] || continue
    name="$(basename "$agent")"
    link_one "agent ${name%.md}" "$agent" "$AGENTS_DEST_DIR/$name"
  done
fi

# Links into this checkout whose skill or agent no longer exists.
for link in "$DEST_DIR"/* "$AGENTS_DEST_DIR"/*; do
  [ -L "$link" ] && [ ! -e "$link" ] || continue
  case "$(readlink "$link")" in
    "$SRC_DIR"/*|"${AGENTS_SRC_DIR:-/nonexistent}"/*)
      if [ "$MODE" = "check" ]; then
        echo "PROBLEM $(basename "$link"): stale link, no longer in this checkout"
        problems=$((problems+1)); link_problems=$((link_problems+1))
      elif [ "$MODE" = "link" ]; then
        rm "$link"
        echo "removed $(basename "$link") (no longer in this checkout)"
      fi ;;
  esac
done

[ "$MODE" = "list" ] && exit 0

# The status moves (gh project item-add / item-edit) need the `project` scope; read:project
# is not enough.
echo
if ! command -v gh >/dev/null 2>&1; then
  echo "PROBLEM gh: GitHub CLI not installed"
  problems=$((problems+1))
elif ! scopes="$(gh auth status 2>&1)"; then
  echo "PROBLEM gh: not logged in. Run: gh auth login -s project"
  problems=$((problems+1))
elif ! grep -Eq "Token scopes:.*[ ,']project('|,|$)" <<<"$scopes"; then
  # Matches 'project' (current gh quotes the list) and a bare project (older gh), never
  # read:project.
  echo "PROBLEM gh: token lacks the 'project' scope. Run: gh auth refresh -s project"
  problems=$((problems+1))
else
  echo "ok      gh token has the 'project' scope"
fi

echo
if [ "$problems" -gt 0 ]; then
  echo "$problems problem(s)."
  [ "$MODE" = "check" ] && [ "$link_problems" -gt 0 ] && echo "Run .claude/skills/install.sh to fix the links."
  exit 1
fi
if [ "$MODE" = "check" ]; then
  echo "All footy skills and agents are installed and gh is ready."
else
  echo "Done. Start a new Claude Code session so it picks up the skills and agents."
fi
