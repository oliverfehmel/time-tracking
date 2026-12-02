---
name: github
description: GitHub conventions for this repo (oliverfehmel/time-tracking) — branches, commits, pull requests, CI checks and issues via the gh CLI. Use whenever creating a branch, committing, opening or updating a PR, checking CI or working with issues.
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
- `php bin/phpunit` is green locally (or say why it could not run),
- `CHANGELOG.md` has an entry for user-visible changes,
- `CLAUDE.md` / `README.md` are updated if the domain model, services or setup changed.

## CI

- The only workflow is `.github/workflows/tests.yml` with two jobs: `tests` (PHP **8.4**, MariaDB 11.8, `composer install`, `php bin/phpunit`) and `docker` (`docker compose up --build --wait`, then a request to `/login`). Local PHP is 8.5 and production runs 8.5 — code and `composer.lock` must still work on 8.4.
- Check status with `gh pr checks <n>`; read failures with `gh run view <run-id> --log-failed`.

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

- `gh issue list`, `gh issue view <n>`. Reference issues in PR bodies with `Closes #<n>` when the PR resolves them.
- Create issues only on request; include steps to reproduce for bugs.
