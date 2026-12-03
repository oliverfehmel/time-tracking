---
name: pr-review
description: Project review workflow for this repo (prefer it over the generic code-review skill) — review a pull request, branch or the current working-tree diff with one or more independent reviewer subagents that start with fresh context, compare with existing PR comments, post the review on request, and re-check fixes in a loop. Use when the user asks for a PR review, a second opinion, "review before merge", or a re-review after fixes — and as the review step of the feature and bugfix skills.
argument-hint: "[PR number | branch | (empty = current changes)]"
---

# PR review with fresh context

The point of this skill is **objectivity**: the review is done by the `reviewer` subagent (`.claude/agents/reviewer.md`), which does not see this conversation. Do not undermine that by passing along your own reasoning.

## 1. Determine the target

From `$ARGUMENTS`:

- A number (`12`, `#12`) → PR. Check it exists: `gh pr view 12 --json number,title,headRefName,baseRefName,state,headRefOid`. Note the full head SHA — the review covers exactly that commit — and make it available locally: `git fetch origin` (or `git fetch origin <sha>` if `git rev-parse --verify --quiet '<sha>^{commit}'` still fails). If the PR already has review comments (`gh pr view 12 --comments`, inline ones via `gh api repos/oliverfehmel/time-tracking/pulls/12/comments --paginate`), collect them **for yourself** (step 3) — they are not passed to the reviewer.
- A branch name → `git fetch origin`, then diff `origin/main...origin/<branch>` (or the local branch if it was never pushed). Note `git rev-parse <the ref you diffed>` as the reviewed head SHA. If the branch exists both locally and on `origin` (`git show-ref --verify --quiet refs/heads/<branch>` and `… refs/remotes/origin/<branch>`), say so when the local branch has commits that are not pushed (`git rev-list --count origin/<branch>..<branch>`): they are not part of the review. If it exists only locally, the review covers the local branch.
- Empty → current branch vs. `main` plus uncommitted changes (`git status`, `git diff main...HEAD`, `git diff`). If there is nothing to review, say so and stop. Uncommitted changes have no SHA: say in the report that the review covers an uncommitted state; a later re-review then covers the whole current diff again (commit only if the user asks).

## 2. Spawn the reviewer

Use the Agent tool with `subagent_type: "reviewer"`. The prompt contains **only**:

- how to get the diff, always pinned to the reviewed commit: for a PR "Review PR #12 at head `<full sha>`: `gh pr view 12` for the description, `git diff origin/<baseRefName>...<sha>` for the changes" (the PR's real base; not `gh pr diff`, which shows whatever the head is when the reviewer runs it); for a branch the same with `origin/main`; for the working tree "Review `git diff main...HEAD` plus uncommitted changes from `git diff`",
- if the working tree is not at that commit (`git rev-parse HEAD`, uncommitted changes): "read files with `git show <sha>:<path>`; lints and tests only reflect the working tree",
- the instruction to follow its checklist and output format,
- only where this skill says so: a focus (below) or, in the re-check loop, the earlier findings (step 5).

Do **not** include: why the change was made, what you think is risky, what you already checked, or summaries of earlier discussion. If the user named a specific concern, pass it as one extra sentence ("Also pay special attention to: …").

Spawn several reviewers in parallel (one message, each with its own fresh context) when it helps:

- **Large diff** (> ~800 changed lines or clearly separate areas): two or three reviewers, each scoped to a set of files.
- **Security-relevant diff** — it touches `src/Security/`, `src/Controller/OAuth/`, `config/packages/security.yaml`, API tokens, voters, `ExternalAccess*`, `SvgSanitizer`/`BrandingManager` or uploads: one extra reviewer with "Focus: security — authentication, authorization, token handling, injection, open redirects", on the whole diff.

## 3. Check the findings

The reviewer can be wrong too. For each finding:

- Open the cited `file:line` and confirm the scenario is real.
- Drop findings that are clearly wrong; mark doubtful ones as "unconfirmed" instead of silently dropping them.
- Merge duplicates from parallel reviewers.
- Do not add findings of your own to the reviewer's list; if you notice something, list it separately as "additional note (main session)".
- If the PR has existing review comments: mark each finding as *new* or *already raised* (link the comment), and list earlier comments the head commit still does not address, after checking them against the code.
- If the PR is already merged: check each confirmed finding against `origin/main` and mark it *still open* or *fixed on main* — only the open ones need follow-up (a new issue or `fix/` branch, on request).

## 4. Report

Give the user the confirmed findings ranked by severity (file links as `[File.php:123](src/…/File.php:123)`), the reviewer's "not verified" list, the reviewed head SHA (the full 40 characters — `git fetch origin <sha>` does not accept short SHAs), and a one-line verdict: *ready to merge*, *merge after fixes*, or *needs rework*.

*Ready to merge* additionally requires green CI on that head SHA (`gh pr checks <n>`). A PR without a CI run — e.g. one whose base is not `main` — is never *ready to merge*.

## 5. Follow-ups

Posting and fixing happen only on the user's request. **Once fixes are made, the re-review is mandatory.**

- **Post to GitHub**: as one review, never as loose comments. Summary only: `gh pr review <n> --comment --body-file <file>`. With inline comments, write a JSON file and send it:
  ```json
  {"commit_id": "<reviewed head SHA>", "event": "COMMENT", "body": "Summary, verdict, not verified …",
   "comments": [{"path": "src/Service/Foo.php", "line": 123, "side": "RIGHT", "body": "**major** – scenario … suggestion …"}]}
  ```
  `gh api repos/oliverfehmel/time-tracking/pulls/<n>/reviews --input <file>`. Inline comments only work on lines inside the diff; put the others in the body. `REQUEST_CHANGES` / `APPROVE` only if the user says so; never approve your own PR.
- **Fix**: apply fixes in the main session as follow-up commits (no force-push, `github` skill), then run the **re-check loop**:
  1. Spawn a **new** reviewer — never resume the previous one — with the delta (scope below) and the list of earlier confirmed findings (severity, `file:line`, one-line summary; no explanation of how you fixed them).
  2. Check its result as in step 3; earlier findings must come back *fixed*.
  3. Anything new or not fixed → fix, commit, back to 1. Stop when a re-check confirms all earlier findings fixed and finds nothing new; if the loop does not converge after three rounds, stop and report to the user.

  Until the fix commits are reviewed, the PR is not reviewed. Resolve the GitHub review threads only after the loop ended.

  Scope of the re-review (`R` = reviewed SHA, `H` = new head, `B` = the base: `origin/<baseRefName>` for a PR, `origin/main` for a branch; after `git fetch origin`; run the commands with the Bash tool — Windows PowerShell 5.1 has no `||`). Pass the reviewer the *output* of these commands, or the commands themselves pinned to `R`/`H`:
  1. Make sure `R` (full SHA) is known: `git rev-parse --verify --quiet 'R^{commit}'` (quoted, because PowerShell reads `{…}` as a script block); if not, `git fetch origin R`. If it cannot be fetched, review the whole PR again.
  2. Check for a rebase or force-push: `git merge-base --is-ancestor R H` (exit code 0 = `R` is still in the history, 1 = rebased). If rebased, give the reviewer `git range-diff B R H`, or review the whole PR again.
  3. New commits that are not on the base yet: `git log --no-merges --format=%h R..H --not B` — one `git show <sha>` each. This excludes what a merge from the base brought in, but keeps commits that came in through other merges (e.g. a review suggestion committed on GitHub and pulled into the local branch).
  4. Merges in that range (`git log --merges --format=%h R..H --not B`): pass `git show --remerge-diff <sha>` each, which shows only what was changed by hand while merging (conflict resolutions).
  5. If the base was merged in, the fix commits may no longer fit what the base changed even without a conflict (renamed translation keys, changed signatures). Also pass `git diff R H -- <files>` for the files the fix commits touch (`git log --no-merges --name-only --format= R..H --not B | sort -u`), and ask the reviewer to read what those changes depend on at `H` (`git show H:<path>`). CI does not catch everything here — it runs only PHPUnit — so also run `php bin/console lint:twig templates` and `debug:translation de --only-missing` / `en --only-missing` on `H`.
