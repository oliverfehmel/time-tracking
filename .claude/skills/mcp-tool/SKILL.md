---
name: mcp-tool
description: Checklist for adding or changing an MCP tool (#[McpTool] in src/Mcp/Tool) — McpContext guards (assertCanWrite, assertAdmin, targetUser, ensureAccess, run), admin_* naming, LLM-friendly input/output, annotations, tool errors and tests in tests/Mcp, following ADR 0002. Use whenever an MCP tool is added, renamed or its behaviour changes. A change limited to MCP uses this skill on its own; if the feature also needs model, service or UI changes, start with the feature skill, which calls this one. Not for the OAuth server or REST endpoints (api-endpoint skill).
argument-hint: "<tool name, e.g. list_absence_requests>"
---

# New or changed MCP tool

Read `docs/adr/0002-mcp-server.md` (section 1: input/output for language models, section 2: tool list) and the "MCP server" section of `CLAUDE.md` first. Template: a tool of the same shape in `src/Mcp/Tool/*Tools.php` (e.g. `WorkLocationTools`).

## 1. Logic first

The tool is thin and calls the same service as UI and API. If the capability is new, build it in a service (and usually as an `/api/v1` endpoint, `api-endpoint` skill) first. No business rules inside the tool.

## 2. The tool method

- Lives in the matching `final readonly class XTools` (constructor-injected `McpContext` + services); a new area gets a new `*Tools` class in `src/Mcp/Tool` (auto-registered via `config/packages/mcp.yaml`).
- `#[McpTool(name: 'snake_case_verb_noun', title: …, description: …, annotations: new ToolAnnotations(…))]`:
  - `description` is written for the model: what it does, an example utterance, which restrictions apply (edit locks, admin only). It is English and not translated.
  - Annotations: `readOnlyHint: true` for reading tools; writing tools set `readOnlyHint: false` plus `destructiveHint` (deletes, cancels) and `idempotentHint` honestly — `ToolAccessTest` treats every tool without `readOnlyHint: true` as writing.
  - Admin tools are named `admin_*` (`RoleAwareRegistry` hides them from regular users) **and** call `assertAdmin()` themselves.
- Parameters: scalar types with `#[Schema(description: …)]`; optional ones nullable with a default. Accept what a model says: dates via `$context->parseDate()` (`YYYY-MM-DD`, `today`, `yesterday`), times via `parseDateTime($value, $day)` (`HH:MM` on the obvious day or `YYYY-MM-DD HH:MM`; times in the DST gap are refused — `strict: false` only to compare candidate days, then parse strictly on the chosen day), types/locations by name, key or id — searching only active ones and answering an unknown value with a `ToolCallException` that lists the valid choices (see `WorkLocationTools::findType()`; reuse such lookups instead of copying them). Admins may pass `userId`.
- Guards, in this order before anything is loaded or changed:
  1. `$this->context->assertAdmin()` for admin tools (so a regular user always gets "admins only", as `ToolGuardTest` expects).
  2. `$this->context->assertCanWrite()` in **every** writing tool (read-only token / OAuth grant without "changes allowed").
  3. `$user = $context->targetUser($userId)` (switches to that user's time zone) or, for records by id, `$context->ensureAccess($repo->find($id))` + `switchToOwner($owner)` → "not found" for foreign records.
  4. Before entities are touched, writing tools call `$this->editPolicy->isEditingAllowed()` to load the settings row (`SettingsRepository::getOrCreate()` would otherwise flush mid-request; see the comment in `TimeEntryTools`).
  5. The service call inside `$context->run(fn() => …)` with `$context->enforceLocks()`, so `DomainRuleViolation`s become tool errors with the rule code.
- Other errors: throw `Mcp\Exception\ToolCallException` with a translated message (`$context->trans('mcp.error.…')`, keys in both `messages.de.yaml` and `messages.en.yaml`). Any other exception becomes an opaque internal error the model cannot act on.
- Return an array (becomes `structuredContent`): times via `McpContext::formatDateTime()` (`Y-m-d H:i`, local), durations via `duration()`/`signedDuration()` (`H:MM`), days `Y-m-d`. Results with times of another user's data carry `timeZone` (`McpContext::timeZoneName()`). Values loaded before a zone switch: `McpContext::local()`.
- Decide the edge cases for the model explicitly, e.g. clearing something that is not there is a success with `removed: false` (`clear_work_location`) rather than an error.

## 3. Tests (`McpTestCase`, in the test file of the tool's area, e.g. `tests/Mcp/WorkLocationToolsTest.php`; timer and time entries share `TimeToolsTest.php`)

See the `testing` skill for the mechanics (`actAs()`, `callTool()`, `toolError()`, `mockTime()`). Tool error messages follow `Accept-Language`; `McpTestCase` sends `de` (switch with `withLanguage()`) — assert on the German text or the rule code. Each tool needs:

- **own data** and the result shape, the loose input forms (key/name/id, `today`/`yesterday`, bare times, night shift where relevant),
- **foreign data**: register the tool in `tests/Mcp/ToolAccessTest.php` — writing tools in `writingCalls()` (read-only refusal; `testEveryWritingToolIsCoveredByTheReadOnlyChecks` fails otherwise), `userId` tools in `testRegularUsersCannotNameAnotherUser`, id-based tools in `testForeignRecordsAreNotFound`, admin tools in `testRegularUsersCannotCallAnyAdminTool`; new admin tools also in `tests/Mcp/ToolGuardTest.php` (direct service calls by a regular user),
- **admin**: may name another user, no edit locks, `timeZone` in results with times,
- **rule violations as tool errors** (`toolError()` contains the message and the rule code), nothing changed afterwards,
- time zone behaviour if the tool reads or writes days (`tests/Mcp/TimeZoneTest.php`, `UserTimeZoneTest.php`).

## 4. Docs

- `docs/adr/0002-mcp-server.md`: add the tool to the table in section 2.
- The server `instructions` in `config/packages/mcp.yaml` if the tool changes what the model should know up front (input formats, "call get_status first").
- `CHANGELOG.md` entry (users see new tools in their assistant); `CLAUDE.md` if a convention changes.
