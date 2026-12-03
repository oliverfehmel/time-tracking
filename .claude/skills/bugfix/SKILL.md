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
- **Flaky test**: the "failing test" already exists — find the condition that makes it fail. Note when the failing run happened (file times of `var/coverage/`, position in the run), what ran in parallel against the test database, and whether the test depends on the real clock (no `mockTime()`, "today" in fixtures). Then try to force the condition: pin the clock to the failing time, run the class in a loop, rerun the suite in the same order (with coverage if the failure happened there). Do not change code or tests until the failure can be reproduced or the cause is clear from the code.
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
