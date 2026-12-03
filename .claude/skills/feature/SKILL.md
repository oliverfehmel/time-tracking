---
name: feature
description: End-to-end workflow for implementing a feature in this Symfony app — branch, data model and migration, shared service with tests, UI, REST API and MCP tool, translations, docs and changelog, fresh-context review, PR. Use when the user asks to build, add or change functionality, and for larger refactorings (skip the steps that do not apply). Not for bugs (bugfix skill) or one-line changes.
argument-hint: "<short description of the feature>"
---

# Feature workflow

Goal: a change that is complete the way the half-days feature (PR #4) or the REST API (ADR 0001) were — model, logic, UI, API/MCP, translations, tests, docs — and reviewable commit by commit.

## 0. Understand and plan

- Read `CLAUDE.md`, the ADRs in `docs/adr/` that the feature touches, and the affected code (entities, services, controllers, templates, existing tests).
- If requirements are ambiguous (e.g. how it interacts with half days, holidays, absences, time zones, roles, the settings toggles, API/MCP access), ask before building.
- For larger features, outline the steps and list the edge cases you will test. A decision that changes the architecture (new subsystem, new dependency, new external interface) gets an ADR in `docs/adr/` (same structure as 0001/0002).

## 1. Branch

Follow the `github` skill: `feature/<kebab-name>` (`chore/…` for refactorings) from up-to-date `main`.

## 2. Data model (if needed)

- Entity changes in `src/Entity` with Doctrine attributes; repository queries in `src/Repository` (`SortDirection` enum; DATE parameters with `Types::DATE_IMMUTABLE`).
- Generate and review a migration — see the `migration` skill.
- New global configuration goes into `Settings` (single row, `SettingsRepository::getOrCreate()`), with an admin form field.

## 3. Logic

- Business logic belongs in a service in `src/Service` that UI, API and MCP share (`TimeEntryService`, `AbsenceRequestService`, `WorkLocationService`, `TimeEditPolicy`, …). Controllers and tools stay thin.
- Rule violations are thrown as `DomainRuleViolation` (rule code, translation key, status, `propertyPath`); each entry point renders them itself.
- Reuse existing building blocks: `DayPortion` for any day fraction, `TimeTrackingCalculator`, `WorktimeSollCalculator`, `AbsenceDayCalculator`, `AbsenceRequestValidator`, `DayFormatter` / `|days`, `ClockInterface` for "now", `UserTimeZone` for a user's zone.
- Day counts are `float`. Soll is capped to today. Edit locks apply to regular users (`$enforceLocks`).
- Current PHP 8.4 / Symfony 8 style: `final` (`readonly` where possible) classes, constructor promotion, typed properties and constants, enums, attributes for routing/validation/security, `match`, first-class callables. Keep it short; no dead code, no speculative abstractions. Code must still run on PHP 8.4 (CI), even though local and production run 8.5.

## 4. Tests

Write them with the logic, not afterwards — the `testing` skill covers base classes, fixtures, time mocking and pitfalls. Every new service/entity logic gets tests mirroring `src/`; changed behaviour means updated tests. Cover the edge cases: weekends, user holidays (full and half), approved/pending/cancelled absences, half-day requests, year boundaries, running timers, time zones, empty data, the feature toggle on and off.

## 5. UI

- Twig templates in `templates/`, Bootstrap 5 classes, FontAwesome icons.
- JavaScript only as Stimulus controllers in `assets/controllers/`; new JS packages via `php bin/console importmap:require`.
- Controllers carry `#[IsGranted(...)]` at class level. Forms in `src/Form`. State-changing actions are POST with a CSRF token (`csrf_token('<action>_' ~ id)` + `isCsrfTokenValid`); render `DomainRuleViolation`s as flash or form errors via `trans()`.
- Links that log out, switch user or download get `data-turbo-prefetch="false"`.
- Functional tests for the pages and actions (`FunctionalTestCase`).

## 6. REST API and MCP

What users can do in the UI, they can usually do through the API and the MCP server too.

- New or changed `/api/v1` endpoint → `api-endpoint` skill (ADR 0001; breaking changes need `/api/v2`).
- New or changed MCP tool → `mcp-tool` skill (ADR 0002).
- If the feature is intentionally UI-only, say so in the PR's reviewer notes.

## 7. Translations

- Every user-facing string is a key in **both** `translations/messages.de.yaml` and `translations/messages.en.yaml` (validator messages in `validators.*.yaml`). This includes flash messages, mails, API problem details (`api.problem.*`) and MCP tool errors (`mcp.error.*`).
- `TranslationCompletenessTest` checks both languages, placeholders and that used keys exist — except its documented blind spots (keys in variables, `sprintf()` keys; see the `testing` skill), which you check by hand or with `php bin/console debug:translation de --only-missing` / `en --only-missing`. A new dynamic key prefix must be enumerated there.

## 8. Verify

- `php bin/phpunit` green, coverage ≥ 97 % (`testing` skill).
- `php bin/console lint:twig templates`, `lint:yaml config translations`, `lint:container`.
- If the UI changed: start the app (`symfony serve`, see `.claude/launch.json`) and look at the affected pages, with the relevant setting on and off. If you cannot, say so in the PR.

## 9. Docs

- `CHANGELOG.md`: entry under `## [Unreleased]` (create it if missing), grouped as **Added / Changed / Removed / Fixed**, written for admins/users of the app — bold lead-in, then what changes for them.
- `CLAUDE.md`: update the domain model / services / conventions sections if they changed.
- `README.md`: update if setup, configuration or user-facing features listed there changed. ADR tables for new endpoints/tools.

## 10. Review and PR

- Run the `pr-review` skill before opening the PR (fresh-context reviewer, never your own judgement), fix confirmed findings, and have the fix commits reviewed again until nothing new comes up (see "Ready to merge" in the `github` skill).
- Open the PR as described in the `github` skill — only when the user asks.
