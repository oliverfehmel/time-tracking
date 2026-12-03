---
name: github
description: GitHub conventions for this repo (oliverfehmel/time-tracking) — branches, commits, pull requests, review comments, updating a branch against main, CI failures, merging and issues via the gh CLI. Use whenever creating a branch (also for refactorings and chores), committing, opening or updating a PR, answering PR review comments and making the requested changes, reading CI results and finding out why a run failed (then: app bug or flaky test → bugfix skill, deterministic test or coverage problem → testing skill), merging, or creating/reading issues. For reviewing a PR use the pr-review skill.
---

# GitHub workflow

Repository: `oliverfehmel/time-tracking`, default branch `main`. Use the `gh` CLI for everything GitHub-related.

## Branches

- Work never happens directly on `main`. `main` is protected: every change, including the release commit, arrives through a pull request (a direct push fails with `GH013 … Changes must be made through a pull request`; see the `release` skill).
- Tracking: a branch created from `origin/main` tracks `origin/main` — push it explicitly the first time with `git push -u origin <branch>`, never with a bare `git push`.
- Naming: `feature/<kebab-name>` for features, `fix/<kebab-name>` for bug fixes, `chore/<kebab-name>` for dependency updates, refactoring, tooling, docs.
  Examples from history: `feature/half-days`, `chore/symfony-8.1-dependency-update`.
- Branch off an up-to-date `main` (`git fetch origin && git switch -c feature/x origin/main`).

## Commits

- English, imperative, sentence case, no prefix and no trailing period: `Add half-day data model and fractional day calculation`, `Fix Symfony 8.1 and Doctrine ORM 3.7 deprecations`.
- Subject ≤ ~72 characters; a body explains *why* when it is not obvious.
- One logical step per commit (data model → logic → UI → docs), so the PR can be read commit by commit.
- End with the attribution trailer given in the session's system reminder (if any).
- Commit or push only when the user asks for it.

## Pull requests

Create with `gh pr create --base main --title "<title>" --body-file <file>` (write the body to a scratch file to avoid quoting issues). Title: same style as commit subjects.

**Every PR targets `main` — no stacked PRs.** If a change depends on an unmerged PR, add it to that PR or wait until it is merged and then branch off `main`. Reason: GitHub only retargets a stacked PR when its base branch is deleted on merge; otherwise the stacked PR merges into a dead branch and never reaches `main` (this happened with #25/#27, which needed the catch-up PR #28). A PR against another branch also gets no CI run.

Body structure (as in the half-days PR):

```markdown
## What
User-visible behaviour, as bullets.

## Why
The motivation in one or two sentences.

## How
Key implementation decisions, new classes/services, formulas.

## Reviewer notes
Migrations, behaviour changes, intentional omissions, known drift.

## Testing
Number of tests (new/total) and what they cover, manual checks done —
and explicitly what was *not* checked (e.g. "not checked visually in the browser").
```

End with the attribution line from the system reminder (if any).

Before opening the PR, make sure:
- `php bin/phpunit` is green locally and coverage is ≥ 97 % (or say why it could not run),
- the branch was reviewed with the `pr-review` skill and confirmed findings are fixed and re-reviewed,
- `CHANGELOG.md` has an entry for user-visible changes,
- `CLAUDE.md` / `README.md` are updated if the domain model, services or setup changed.

## Working on an open PR

- **Follow-up commits, no force-push.** Fixes, review changes and updates go on top as new commits. Rewriting pushed history breaks the delta re-review (`pr-review` skill, step 5) and the links of existing review comments. Only rewrite history if the user asks (e.g. a secret was committed).
- **Updating against `main`**: merge, don't rebase — `git fetch origin && git merge origin/main`, resolve conflicts, run `php bin/phpunit`, push. The merge and its conflict resolutions are part of the next re-review. (`gh pr update-branch <n>` does the same on GitHub, but then nothing ran locally before the push.)
- **Review comments**: read them all before changing code —
  ```bash
  gh pr view <n> --comments                                          # conversation and review summaries
  gh api repos/oliverfehmel/time-tracking/pulls/<n>/comments --paginate --jq '.[] | {id, path, line, user: .user.login, body, in_reply_to_id}'
  ```
  Check each point against the code like a review finding (it can be wrong). Fix confirmed ones in follow-up commits; for the others, reply with the reason. Reply in the thread, in English, naming the fixing commit:
  ```bash
  gh api repos/oliverfehmel/time-tracking/pulls/<n>/comments/<comment-id>/replies -f body='Fixed in <sha>: …'
  ```
  Posting replies is outward-facing — only on the user's request or with their OK. Resolve threads only after the fix commits were re-reviewed (see "Ready to merge").

## CI

- The only workflow is `.github/workflows/tests.yml` with two jobs:
  - `tests`: PHP **8.4**, MariaDB 11.8, migrations, `php bin/phpunit` with coverage; fails below **97 % line coverage** (`.github/check-coverage.php`).
  - `docker`: `docker compose up --build --wait`, a request to `/login`, and a check that `/uploads` and `/favicon` send a sandbox CSP and `nosniff`.
- Local PHP is 8.5 and production runs 8.5 — code and `composer.lock` must still work on 8.4.
- Status: `gh pr checks <n>`. Failures: `gh run view <run-id> --log-failed`.
  - Test failure: reproduce locally with the failing test before fixing (`php bin/phpunit --filter <name>`). A failure only on CI usually means PHP 8.4, MariaDB, UTC vs. local zone, or test order.
  - Coverage below the minimum: the per-class summary is only in the run's step summary in the browser (`gh run view <run-id> --web`), not in the logs. The uncovered lines are in the HTML report: run the coverage locally (`testing` skill) or download the `coverage-html` artifact (`gh run download <run-id> -n coverage-html -D <scratch dir>`). Add tests for the new code instead of lowering the threshold.
  - Never re-run a failed job just hoping it passes; find out why it failed first.

## Ready to merge

Only call a PR ready (or hand it to the user to merge) when all of these hold for its **current head commit**:

- CI is green on exactly that commit (`gh pr checks <n>`; `gh pr view <n> --json headRefOid`). No CI run (e.g. base ≠ `main`) means not ready.
- The review covers exactly that commit. Commits pushed after a review — including fixes for its findings — get a fresh review (`pr-review` skill) before the PR counts as reviewed; resolve review threads only after that.
- Several open PRs touching the same files: say which merge order you tested and that the combined state was not tested (or test it).

When reporting, name the reviewed head SHA and list what was *not* checked.

## Merging

- Only when the user asks. Use a merge commit: `gh pr merge <n> --merge`.
- **Never delete branches** — not after a merge, not on GitHub, not locally — and don't offer to clean them up (no `--delete-branch`, no `git push --delete`, no "Automatically delete head branches" setting). Merged branches stay; this is also why stacked PRs are never retargeted automatically (see "Pull requests").
- Never enable auto-merge or force-push to `main` unless explicitly told to.
- After every merge (also when the user merged), check that the change is on `main` and that CI on `main` is green. Use the commit GitHub created, which works for merge, squash and rebase merges and still catches a PR that merged into another branch:
  ```bash
  gh pr view <n> --json state,baseRefName,mergeCommit --jq '[.state, .baseRefName, .mergeCommit.oid]'
  git fetch origin && git merge-base --is-ancestor <mergeCommit.oid> origin/main && echo on-main
  ```
  State must be `MERGED` and base `main`. If the base is another branch, the change did not reach `main`: tell the user and open a PR against `main` that brings it over (as #28 did).

## Issues

- `gh issue list`, `gh issue view <n> --comments`. Reference issues in PR bodies with `Closes #<n>` when the PR resolves them fully, `Refs #<n>` when it covers only part (then tick the covered task-list items in the issue, with the user's OK).
- Create issues only on request (`gh issue create --title … --body-file <file> --label …`). In English; title in sentence case without a trailing period.
- Labels (existing ones only): `bug`, `enhancement`, `documentation`; `question` for open decisions.
- Body structure:
  - **Bug**: *Steps to reproduce*, *Expected*, *Actual*, environment (version/commit, PHP, DB) if relevant.
  - **Enhancement / documentation**: *Idea* (what and why), *Current state*, the work as a task list (`- [ ] …`), *Done when* (checkable acceptance criteria).
- Follow-up work found during a PR that is out of its scope goes into a new issue (on request) instead of growing the PR.
