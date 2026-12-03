---
name: api-endpoint
description: Checklist for adding or changing a REST endpoint under /api/v1 — request DTO, view, thin controller on AbstractApiController, access rules, problem responses, OpenAPI attributes, guide page and tests in tests/Api, following ADR 0001. Use whenever an /api/v1 route, its DTO or its view is added or changed. A change limited to the API uses this skill on its own; if the feature also needs model, service or UI changes, start with the feature skill, which calls this one. Not for UI controllers or MCP tools (mcp-tool skill).
argument-hint: "<method and path, e.g. GET /api/v1/users/{id}/absence-quotas>"
---

# New or changed `/api/v1` endpoint

Read `docs/adr/0001-rest-api-v1.md` (conventions, access table, status codes) and the "REST API" section of `CLAUDE.md` first. Use an existing controller of the same shape as the template (`WorkLocationApiController`, `HolidayApiController`).

## 0. Compatibility

v1 only grows: new endpoints, new optional input fields and new response fields are fine. Removing or renaming fields, changing types, status codes or semantics is a breaking change and needs `/api/v2` — stop and ask.

## 1. Logic first

- The rule lives in a service shared with the UI (and MCP): `TimeEntryService`, `WorkLocationService`, `AbsenceRequestService`, … If the UI controller still holds the logic, move it into a service first (with tests for the UI flow), then call it from both.
- Rule violations are `DomainRuleViolation` (rule code, translation key, status, `propertyPath`), never an API-specific exception inside the service.

## 2. Input and output

- **Query/body DTO** in `src/Api/Dto` with validator constraints (`#[MapQueryString]` / `#[MapRequestPayload(acceptFormat: 'json')]`). Lists take `PageQuery` (or a DTO extending it); date filters are `Y-m-d` strings and inclusive.
- **PATCH** is a merge patch: inject `ApiPayload $payload` as an action argument and call `[$input] = $payload->merge($request, XInput::fromX($entity))` (returns the input and the sent field names); the DTO gets a static factory such as `HolidayInput::fromHoliday()`. Only sent fields are validated (plus `Callback` cross-field rules), so legacy values created in the UI stay editable.
- **View** in `src/Api/View`, `final readonly`, built by a static `X::from()`. Dates and times only through `ApiDates` (RFC 3339 in the owner's zone, `Y-m-d`), durations as integer seconds, day counts as `float`.

## 3. Controller

Thin, in `src/Controller/Api/`, `final`, extends `AbstractApiController`, constructor-injected `private readonly` dependencies.

- Route name `api_v1_<resource>_<action>`, `requirements` for ids/dates (`{id<\d+>}`, `\d{4}-\d{2}-\d{2}`). The requirement only checks the shape: parse path dates with `ApiDates::tryParseDate()` and answer an impossible date (`2026-02-30`) with `ApiProblem::validation('date', …)` → 422 (see `WorkLocationApiController::parseDay()`). `ApiDates::parseDate()` throws and would become a 500.
- **Access**:
  - Objects in the path: `ensureAccess($repo->find($id))` → 404 for unknown *and* foreign objects (no id probing). `DataAccessVoter` decides; extend it if a new user-owned entity type needs object-level access.
  - Ids *referenced in the body* (e.g. `locationTypeId`, `typeId`) are input, not the resource: an unknown or inactive one is a 422 `DomainRuleViolation` with `propertyPath` (raised by the service, or by the controller where it resolves the id, as `AbsenceRequestApiController::create()` does), not a 404.
  - Users from the path: `findUser($id)`; `userId` filters/fields: `resolveUser($userId)` (403 `foreign_user` for regular users).
  - Admin-only operations: `#[IsGranted('ROLE_ADMIN')]` on the method (403).
  - Records of another user loaded by id: `switchToOwner($owner)` **before** loading their dates; DATE parameters in DQL with `Types::DATE_IMMUTABLE`.
  - Writes pass `$this->enforceLocks()` (admins bypass edit locks in the API). Call `$this->editPolicy->isEditingAllowed()` before touching entities: it loads the settings row, and `SettingsRepository::getOrCreate()` would otherwise flush mid-request (see the comment in `TimeEntryApiController`).
  - Read-only tokens are rejected for non-GET requests by `ApiRequestListener` — nothing to do in the controller (tests: step 5).
- **Semantics**: decide and document the edge cases explicitly — e.g. DELETE of something that does not exist answers 404 (`WorkLocationApiController::clear()`), PUT is idempotent.
- **Responses**: `item()`, `paginate($qb, $page, View::from(...))`, `paginateList()`, `noContent()`. Problems: throw `ApiProblem::notFound()` / `forbidden($code)` / `validation(...)` or let a `DomainRuleViolation` bubble up — `ApiExceptionListener` renders RFC 9457. New problem codes get `api.problem.<code>` in **both** `messages.de.yaml` and `messages.en.yaml`.

## 4. OpenAPI

Every operation is documented, otherwise `ApiDocumentationTest` fails:

- `#[OA\Get/Post/Put/Patch/Delete(summary: …, description: …)]` (description states access rules and side effects), `#[OA\Tag]` on the class.
- `#[DataResponse(View::class)]` (`collection: true` for lists) or `#[OA\Response(response: 204, …)]`.
- `#[ProblemResponse(status[, description])]` for each status the operation can return. Class-level for those shared by all operations (`400`, `401`). Do **not** add a class-level `ProblemResponse(403)` — `AccessDisabledDescriber` adds/extends the 403 (`api_disabled`) and Nelmio rejects duplicates.
- PATCH with `ApiPayload`: `#[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: XInput::class)))]`.
- Check the result: `php bin/console nelmio:apidoc:dump` and look at the operation in Swagger UI (`/api/docs`) if possible.

## 5. Tests (`tests/Api/<Resource>ApiTest.php`, `ApiTestCase`)

See the `testing` skill for the mechanics. Each endpoint needs:

- **own data** (regular user), **foreign data → 404** (by id) / **403 `foreign_user`** (`userId` filter), **admin** (all data, no edit locks), **403** for regular users on admin-only operations,
- **read-only token**: register every new writing route in `tests/Api/ReadOnlyTokenTest.php` (`scenario()`) — its completeness check fails otherwise, and the same call must pass with a read/write token,
- **validation** (`assertViolation($body, 'field', 'code')`), **domain rules** (`assertProblem(status, 'rule_code')`), merge-patch behaviour for PATCH; impossible dates/years in the path in `tests/Api/InputEdgeCaseTest.php`,
- pagination/filters incl. inclusive bounds, half-day matrix (toggle on/off) where relevant, mails (`assertQueuedEmailCount()`),
- time zone behaviour when the endpoint derives days from points in time or "today", or returns times (`tests/Api/TimeZoneTest.php`, `UserTimeZoneTest.php`).

Covered centrally, no per-endpoint test needed: 401 without a token (`AuthenticationTest`; `ApiDocumentationTest` requires the documented 401), the OpenAPI contract check on every response.

## 6. Docs

- `docs/adr/0001-rest-api-v1.md`: add the endpoint to the table in section 6 (and the access table if it changes).
- Guide page `templates/api/guide.html.twig` (+ `api_guide.*` keys in de/en) if it lists the affected area.
- `CHANGELOG.md` entry; `CLAUDE.md` if a new service or convention appears.
- Does the capability need an MCP tool too? Usually yes (`mcp-tool` skill) — otherwise say why not in the PR.
