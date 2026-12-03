---
name: bugfix
description: Workflow for fixing a bug in this app — reproduce it with a failing test first, find the root cause, fix it minimally, look for the same mistake elsewhere, fix/ branch, CHANGELOG "Fixed", fresh-context review. Use when the user reports wrong behaviour, an exception, a flaky test, a CI failure already traced to app code, or a GitHub issue labelled bug. Not for new functionality (feature skill), for addressing review comments on an open PR (github skill), or for one-character typos.
argument-hint: "<issue number or short description of the bug>"
---

# Bug fix

## 1. Understand

- Read the report (`gh issue view <n>` if it is an issue) and restate the bug as *given state → action → actual vs. expected result*. If expected behaviour is unclear (e.g. how half days, holidays, time zones or roles should interact), ask before changing anything.
- Read `CLAUDE.md` for the domain rules involved, then the code path end to end (controller/API/MCP → service → repository/entity).
- Branch: `fix/<kebab-name>` from up-to-date `main` (`github` skill).

## 2. Reproduce with a failing test

- Write the test **before** the fix, at the lowest level that shows the bug (service test over functional test, unless the bug is in the controller, form, template or routing). The `testing` skill tells you which base class and fixtures to use.
- Run it and see it fail **for the reason in the report** — an error from a broken fixture does not count. Mention the failing output in the PR.
- If the bug can be reached through several entry points (UI, API, MCP), add a test for each entry point that has its own code (e.g. its own parsing or access check).
- **Flaky test**: the "failing test" already exists — find the condition that makes it fail.
  - *When and where*: on CI, the window between the timestamps of the progress line with the `F`/`E` and the line before it in `gh run view <id> --log-failed` (a line is stamped when it is complete; failure details are printed only after all tests) — check both ends if it crosses an hour or day boundary; and the CI-only causes in the `github` skill (PHP 8.4, MariaDB, UTC, test order; each job has its own database). Locally, estimate the time from the run — output files (`var/coverage/`) are written only by coverage runs, at their end — and check what else ran against the shared test database at that moment.
  - *Real clock*: does the test or the code read the real time (no `mockTime()`, `new DateTimeImmutable('today')` in fixtures, `new DateTimeImmutable('now')` in entities, `'now'|date` in Twig)? Often reading the code against the failure time is enough — and the only way for direct reads, which `mockTime()` does not reach (it only replaces `ClockInterface`).
  - *Force the condition* with temporary, uncommitted test changes: pin the clock to the failing time — a `DateTimeImmutable` in the test's zone, and fixtures derived from the same clock (`testing` skill, time zone pitfall). Flakes within one file (state carried between runs, randomness): `php bin/phpunit --repeat 50 <file>`. Order flakes: rerun the whole suite, or the failing test together with the files that ran before it, with coverage if it failed there. The default order is sorted by path and differs between Windows (`\`) and CI's Linux (`/`) where a directory name prefixes a sibling file (`php bin/phpunit --list-test-files` shows the local order, e.g. `OAuthFlowTest` before `OAuth\…`); to replay the CI order, pass the files explicitly in that order — they run as given. `--log-events-verbose-text <file>` records the order and the time since the start of the run.
  - Change nothing for good until the failure is reproduced or its cause is clear from the code. If the cause is in the test, fix the test (pin the clock, isolate the state); the red step is the forced condition, "same mistake elsewhere" means other tests with the same weakness, and there is no CHANGELOG entry unless app behaviour changes.
- If a reproduction is impossible (environment, data you cannot see, a flake that never recurs), say so and describe what you verified instead — that is a valid result; do not open a fix PR without a cause.

## 3. Fix the root cause

- Fix where the wrong decision is made, not where it shows (e.g. the service, not the template that displays its result). No workarounds that only make the test pass.
- Keep the change minimal and in the style of the surrounding code; refactor only what the fix needs — other findings go into the PR notes or a separate issue.
- Look for the **same mistake elsewhere** (`Grep` for the pattern — e.g. another DQL query without `Types::DATE_IMMUTABLE`, another tool without `assertCanWrite()`) and fix or list each hit.
- The new test is green, the whole suite is green (`php bin/phpunit`), coverage stays ≥ 97 %.

## 4. Docs, review, PR

- `CHANGELOG.md` under `## [Unreleased]` → **Fixed**: what users noticed and what happens now, not the code change.
- Commit test and fix together (`Fix <what was wrong>`), or test first if the PR should show the red step.
- Fresh-context review with the `pr-review` skill; fix confirmed findings and have the fix commits reviewed again.
- PR per the `github` skill, with `Closes #<n>`; the "Testing" section names the reproducing test.
