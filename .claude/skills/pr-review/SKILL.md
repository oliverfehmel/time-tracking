---
name: pr-review
description: Review a pull request, branch or the current working-tree diff with an independent reviewer subagent that starts with fresh context. Use when the user asks for a PR review, a second opinion on a change, or "review before merge".
argument-hint: "[PR number | branch | (empty = current changes)]"
---

# PR review with fresh context

The point of this skill is **objectivity**: the review is done by the `reviewer` subagent (`.claude/agents/reviewer.md`), which does not see this conversation. Do not undermine that by passing along your own reasoning.

## 1. Determine the target

From `$ARGUMENTS`:

- A number (`12`, `#12`) → PR. Check it exists: `gh pr view 12 --json number,title,headRefName,baseRefName,state,headRefOid`. Note the head SHA — the review covers exactly that commit.
- A branch name → `git fetch origin`, then diff `origin/main...origin/<branch>` (or the local branch if it was never pushed). Note `git rev-parse <the ref you diffed>` as the reviewed head SHA. If the branch exists both locally and on `origin` (`git show-ref --verify --quiet refs/heads/<branch>` and `… refs/remotes/origin/<branch>`), say so when the local branch has commits that are not pushed (`git rev-list --count origin/<branch>..<branch>`): they are not part of the review. If it exists only locally, the review covers the local branch.
- Empty → current branch vs. `main` plus uncommitted changes (`git status`, `git diff main...HEAD`, `git diff`). If there is nothing to review, say so and stop. Uncommitted changes have no SHA: say in the report that the review covers an uncommitted state; a later re-review then covers the whole current diff again (commit only if the user asks).

## 2. Spawn the reviewer

Use the Agent tool with `subagent_type: "reviewer"`. The prompt contains **only**:

- how to get the diff (e.g. "Review PR #12: run `gh pr diff 12` and `gh pr view 12`" or "Review the diff `git diff main...HEAD` plus uncommitted changes from `git diff`"),
- the instruction to follow its checklist and output format.

Do **not** include: why the change was made, what you think is risky, what you already checked, or summaries of earlier discussion. If the user named a specific concern, pass it as one extra sentence ("Also pay special attention to: …").

For a large diff (> ~800 changed lines or clearly separate areas), spawn two or three reviewers in parallel, each scoped to a set of files, in a single message.

## 3. Check the findings

The reviewer can be wrong too. For each finding:

- Open the cited `file:line` and confirm the scenario is real.
- Drop findings that are clearly wrong; mark doubtful ones as "unconfirmed" instead of silently dropping them.
- Do not add findings of your own to the reviewer's list; if you notice something, list it separately as "additional note (main session)".

## 4. Report

Give the user the confirmed findings ranked by severity (file links as `[File.php:123](src/…/File.php:123)`), the reviewer's "not verified" list, the reviewed head SHA (the full 40 characters — `git fetch origin <sha>` does not accept short SHAs), and a one-line verdict: *ready to merge*, *merge after fixes*, or *needs rework*.

*Ready to merge* additionally requires green CI on that head SHA (`gh pr checks <n>`). A PR without a CI run — e.g. one whose base is not `main` — is never *ready to merge*.

## 5. Follow-ups

Posting and fixing happen only on the user's request. **Once fixes are made, the re-review is mandatory.**

- **Post to GitHub**: `gh pr review <n> --comment --body-file <file>` (or `--request-changes` / `--approve` only if the user says so). Never approve your own PR.
- **Fix**: apply fixes in the main session, then re-run this skill for a fresh review — not the same subagent. Until the fix commits are reviewed, the PR is not reviewed. Resolve the GitHub review threads only after the re-review found nothing new (or its findings are fixed and reviewed again).

  Scope of the re-review (`R` = reviewed SHA, `H` = new head, after `git fetch origin`; run the commands with the Bash tool — Windows PowerShell 5.1 has no `||`):
  1. Make sure `R` (full SHA) is known: `git rev-parse --verify --quiet 'R^{commit}'` (quoted, because PowerShell reads `{…}` as a script block); if not, `git fetch origin R`. If it cannot be fetched, review the whole PR again.
  2. Check for a rebase or force-push: `git merge-base --is-ancestor R H` (exit code 0 = `R` is still in the history, 1 = rebased). If rebased, give the reviewer `git range-diff origin/main R H`, or review the whole PR again.
  3. New commits that are not on `main` yet: `git log --no-merges --format=%h R..H --not origin/main` — one `git show <sha>` each. This excludes what a merge from `main` brought in, but keeps commits that came in through other merges (e.g. a review suggestion committed on GitHub and pulled into the local branch).
  4. Merges in that range (`git log --merges --format=%h R..H --not origin/main`): pass `git show --remerge-diff <sha>` each, which shows only what was changed by hand while merging (conflict resolutions).
  5. If `main` was merged in, the fix commits may no longer fit what `main` changed even without a conflict (renamed translation keys, changed signatures). Also pass `git diff R H -- <files>` for the files the fix commits touch (`git log --no-merges --name-only --format= R..H --not origin/main | sort -u`), and ask the reviewer to read what those changes depend on at `H` (`git show H:<path>`). CI does not catch everything here — it runs only PHPUnit — so also run `php bin/console lint:twig templates` and `debug:translation de --only-missing` / `en --only-missing` on `H`.
