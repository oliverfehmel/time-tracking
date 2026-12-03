# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

```bash
# Start dev server
symfony serve
# or
php -S localhost:8000 -t public

# Run all tests (requires a database; DATABASE_URL in .env.test.local, Doctrine appends "_test")
php bin/console doctrine:database:create --env=test --if-not-exists
php bin/console doctrine:migrations:migrate --env=test --no-interaction
php bin/phpunit

# Dump the generated OpenAPI document
php bin/console nelmio:apidoc:dump

# Coverage report (needs pcov, or Xdebug with XDEBUG_MODE=coverage; CI shows the summary on the run page and uploads the HTML report)
php bin/phpunit --coverage-text --show-uncovered-for-coverage-text
# CI fails below 97 % line coverage; check locally with
php bin/phpunit --coverage-clover var/coverage/clover.xml && php .github/check-coverage.php var/coverage/clover.xml 97

# Run a single test file
php bin/phpunit tests/Service/TimeTrackingCalculatorTest.php

# Database migrations
php bin/console doctrine:migrations:migrate

# Create a user
php bin/console app:create-user <email> <password> [ROLE_USER|ROLE_ADMIN] [--name="Display name"]

# Clear cache
php bin/console cache:clear
```

## Architecture

Standard Symfony 8 MVC: `src/Controller`, `src/Entity`, `src/Repository`, `src/Service`, `src/Form`, templates in `templates/`.

### Roles & Access Control

Two roles: `ROLE_USER` (all authenticated users) and `ROLE_ADMIN` (which implicitly includes `ROLE_USER` and `ROLE_ALLOWED_TO_SWITCH`). All `/admin/*` routes require `ROLE_ADMIN`. Admins can impersonate users via the `?_switch_user=email` query parameter.

Three firewalls: `api` (`^/api/v1`, stateless, bearer API tokens via `ApiTokenHandler`), `mcp` (`^/mcp`, stateless, OAuth access tokens or API tokens via `McpTokenHandler`, 401 points to the OAuth metadata via `McpSecurityResponder`) and `main` (form login, session, remember-me, user switching). `/api` (guide), `/api/docs` (Swagger UI) and the OAuth endpoints (`/oauth/*`, `/.well-known/oauth-*`) belong to `main`. The authenticated token is a `BearerCredential` request attribute (scope check via `allowsWrite()`). `ExternalAccessListener` enforces the settings `apiAccess`/`mcpAccess` (who may use API/MCP) right after the firewall. Object-level access ("own data, admins everything") is decided by `DataAccessVoter` (`DATA_ACCESS` on User, TimeEntry, AbsenceRequest, Holiday).

### REST API (`/api/v1`, see `docs/adr/0001-rest-api-v1.md`)

- Controllers in `src/Controller/Api/` extend `AbstractApiController` (envelope `{data, meta}`, pagination, `resolveUser()` for `userId`, `ensureAccess()` → 404 for foreign data, `enforceLocks()` = not admin). They stay thin and call the same services as the UI.
- Request DTOs in `src/Api/Dto` (`#[MapRequestPayload]`/`#[MapQueryString]`); PATCH is a merge patch via the injected `ApiPayload` (`$payload->merge($request, XInput::fromX($entity))`, e.g. `HolidayInput::fromHoliday()`); only sent fields (plus `Callback` cross-field rules) are validated (`InputValidator`, shared with the MCP admin tools), so legacy values created via the UI stay editable. Response classes in `src/Api/View` (`X::from()`), dates via `ApiDates` (RFC 3339 in the app time zone, `Y-m-d`).
- Errors: throw `DomainRuleViolation` (business rules) or `ApiProblem`; `ApiExceptionListener` renders RFC 9457 problems (`code` + translated `detail` from `api.problem.*`, language from `Accept-Language`). `ApiSecurityResponder` handles 401/403 of the firewall, `ApiRequestListener` sets the locale and rejects writes with read-only tokens.
- OpenAPI via NelmioApiDocBundle: document every operation with `OA\Get/Post/…` (summary), `#[DataResponse(View::class)]` and `#[ProblemResponse(status)]`; `ApiDocumentationTest` fails for undocumented routes, and `ApiTestCase` validates every response against the generated schema. `AccessDisabledDescriber` adds the 403 `api_disabled` to operations that document no 403 of their own and appends the reason to the description of existing ones (do not repeat `#[ProblemResponse(403)]` at class level — Nelmio rejects duplicates).

### MCP server (`/mcp`, see `docs/adr/0002-mcp-server.md`)

- `symfony/mcp-bundle` (config `config/packages/mcp.yaml`, registry `App\Mcp\`). Tools are `#[McpTool]` methods in `src/Mcp/Tool/*Tools.php`, thin, calling the same services as UI/API; return arrays (become `structuredContent`). Use `McpContext` for the caller (`user()`, `targetUser(?userId)`, `ensureAccess()` → "not found"), `assertCanWrite()` in every writing tool, `assertAdmin()`, `enforceLocks()` = not admin, `run()` to turn `DomainRuleViolation` and `ValidationFailedException` into a tool error, and the loose LLM date/time parsing (`parseDate()`, `parseDateTime()`, output `Y-m-d H:i`, durations `H:MM`; times in the summer-time gap are refused — `strict: false` only serves to compare candidates while a tool still chooses the day of a bare time, the result must then be parsed strictly on the chosen day). Throw `Mcp\Exception\ToolCallException` for other tool errors — any other exception becomes an opaque internal error.
- Admin tools are named `admin_*` (`Admin*Tools.php`); `RoleAwareRegistry` hides them from regular users, and each checks `assertAdmin()` itself. Writing admin tools fill the API input DTO from the record (`XInput::fromX()`), set the given arguments with `McpContext::overlay()` (returns the set property names), validate only those with `validate($input, $given)` and call the shared admin service inside `run()`; `pick()` resolves an absence/work location type by id, key or name, `parseQuotaDays()` takes a number or `unlimited`. `admin_update_settings` refuses `mcpAccess: disabled` (the API refuses `apiAccess: disabled`; `SettingsAdminService::update()` takes the caller's `AccessChannel`); `admin_upload_logo` takes base64. Admin tools that change or remove existing data, decide a request, grant rights or set passwords carry `destructiveHint: true` (only the ones that add a holiday or type do not). `SecretArgumentRedactor` removes `password` and `content` at any depth from what the SDK logs on channel `mcp` (tool arguments, the raw JSON-RPC payload, request objects); a new tool argument holding a secret goes into its list.
- OAuth 2.1 authorization server in `src/Security/OAuth/` (`OAuthServer`: registration, code + PKCE S256, rotating refresh tokens, revocation; `OAuthMetadata`: RFC 9728/8414 documents), controllers in `src/Controller/OAuth/`. Entities `OAuthClient`, `OAuthGrant` ("connected app", owns the refresh token), `OAuthAccessToken` (`tto_`, 1 h, only for `/mcp`), `OAuthAuthorizationCode` (5 min, single use); codes, access tokens and secrets are stored only as SHA-256 hashes. Refresh tokens are `ttr_<family>.<generation>.<HMAC under kernel.secret>` (the grant stores family + generation): a parallel refresh with the previous generation within the grace period gets the current token, any older generation revokes the grant. Authorization errors are never redirected (open registration → open redirect); redirect URIs must be printable ASCII without backslashes (https hosts: DNS names or IP literals), reject OS handler schemes (re-checked on every authorization), and the consent page always shows non-https schemes. Registration is rate-limited (`limiter.oauth_register`). `app:oauth:purge` cleans up.
- Tests: `McpTestCase` (`actAs()` with an API token, `callTool()`, `toolError()`, `toolNames()`), `OAuthFlowTest` for the HTTP flow.

### Domain Model

- **TimeEntry**: Open interval (`stoppedAt = null`) means a timer is currently running. One user can only have one running entry at a time.
- **AbsenceRequest**: Workflow entity with statuses `pending → approved/rejected` or `cancelled`. The `approve()`/`reject()` methods on the entity handle state transitions and record which admin acted.
- **AbsenceType**: Admin-configured absence categories (e.g. vacation, sick leave).
- **AbsenceQuota**: Per-user, per-type, per-year day allowance. `quotaDays = null` means unlimited.
- **Holiday**: Named dates assigned to specific users via a many-to-many join (`holiday_user`). These are personal non-working days (e.g. regional public holidays) that reduce Soll-time. `halfDay = true` marks a half-day holiday (only half the Soll-time is waived).
- **AbsenceRequest.halfDay**: Half-day absence; only valid for single-day requests (`startDate == endDate`). Two half-day requests may share one day unless it is a half-day holiday (holiday + absences must not exceed one day; `DayPortion::fitsAlongside()`); every other overlap is rejected. Date/overlap validation for new requests lives in `AbsenceRequestValidator`.
- **AbsenceQuota.quotaDays / AbsenceType.defaultYearlyQuotaDays**: Stored as `NUMERIC(5,1)` (string property, float getters) so quotas can be half days.
- **Settings**: Single-row global config (auto-pause thresholds, branding, `halfDaysEnabled`, `overtimeCarryOver`, `apiAccess`/`mcpAccess` as `ExternalAccess` enum `disabled|admins|all` — checked via `ExternalAccessPolicy`). Use `SettingsRepository::getOrCreate()` to retrieve it. `halfDaysEnabled` only controls whether half-day inputs are offered (holiday/absence forms, 0.5 quota steps); existing half-day records are always calculated as half days, regardless of the toggle.
- **User.timeZone**: Personal IANA time zone, `null` = the organisation default (`APP_TIMEZONE`); chosen in the profile or by admins in the user forms and `PATCH /api/v1/users/{id}` (`PersonalTimeZoneType`, pass the stored value as `current` so a legacy alias stays selectable), effective zone via `UserTimeZone::zoneOf()` (see "Time zone"). Legacy aliases (e.g. `Europe/Kiev`) stay valid: validity is `UserTimeZone::isIdentifier()` / `#[TimeZoneIdentifier]` (any identifier PHP knows), not `listIdentifiers()`, whose legacy entries differ between PHP builds. Whether an alias exists at all depends on the tzdata in use (Debian/Ubuntu: package `tzdata-legacy`); without it the user falls back to the default, and the alias tests skip (`AppTimeZone::legacyZoneAlias()`).
- **User.balanceStartDate / User.openingBalanceMinutes**: Start (DATE, 1970–2999, e.g. the first working day; no Soll before it, also in earlier years; `null` = no Soll limit, balance from 1 January, with carry-over from the day of the first time entry, at the latest today — Soll before that day still counts) and opening value (signed minutes, ±10,000 h, only used when `Settings.overtimeCarryOver` is on) of the user's overtime balance; there is no Soll before the start date, and without carry-over the balance of its year starts on it with 0. Admin user forms (`UserBalanceType`, embedded with `inherit_data`, hours in the view), `POST`/`PATCH /api/v1/users`.
- **ApiToken**: Personal REST API token of a user (`onDelete: CASCADE`). Stores only the SHA-256 hash and a display prefix of `tt_<64 hex>`; `scope` is `read` or `read_write`; optional `expiresAt`; `lastUsedAt` is written at most once per minute. Created/revoked via `ApiTokenManager`; never created while impersonating. Also accepted by the MCP endpoint.
- **OAuthClient / OAuthGrant / OAuthAccessToken / OAuthAuthorizationCode**: OAuth data of the MCP server (see "MCP server" above). A grant is a user's connected app (one per user and client, `onDelete: CASCADE` from user and client); revoking it deletes all its tokens.
- **WorkLocationType**: Admin-configured work location categories (e.g. Büro, Home Office, Geschäftsreise). Has `name`, `keyName`, `isActive`, `isDefault`, and optional `icon` (FontAwesome class string). Exactly one type should carry `isDefault = true`; `WorkLocationTypeAdminService::save()` clears the flag on the others (UI, API, MCP).
- **WorkLocation**: Per-user, per-day location record. Unique constraint on `(user_id, date)`. Absence of a record means the default type is used as a display fallback (only on days with actual time entries). Users can export a yearly location summary as CSV via `GET /time-tracking/{year}/work-locations.csv` (`_time_locations_csv`). Today's location can also be set directly from the dashboard via `POST /time/work-location` (`_time_location_dashboard`).

### Core Calculation Services

All day-based calculations work with **day fractions** (1.0 = full day, 0.5 = half day) via the static helper **`DayPortion`**: remaining Soll fraction of a workday = `max(0, 1 − holiday − absence)`, chargeable absence = `min(absence, 1 − holiday)` (so a full-day absence on a half-day holiday counts 0.5 days). Day counts are therefore `float`; render them in Twig with the `|days` filter (`DayFormatter`: `2,5` in German, `2.5` in English, whole numbers without decimals).

- **`TimeTrackingCalculator`**: Computes net worked seconds from `TimeEntry[]` (the per-day methods also take the plain intervals of `TimeEntryRepository::findIntervalsForUserBetween()`, which the balance uses so a whole history is not hydrated). Clips entries to date ranges, then applies daily break deductions per `Settings` (>6 h worked → subtract configured pause minutes, >9 h worked → subtract a larger pause; `breakRule()` lists the steps, the live dashboard applies them on the client). `sumNetSecondsPerDay()` buckets entries per day (`workedSecondsPerDay()`), linear in the entries, so it also suits ranges of several years.
- **`WorktimeSollCalculator`**: Computes target (Soll) seconds for a date range for a given user. Skips weekends, user-assigned holidays, approved absences, and every day before the user's `balanceStartDate` (`isBeforeBalanceStart()`; the year report's day rows use the same rule).
- **`OvertimeBalanceCalculator`**: The overtime balance beyond one year. `startOfYear()` returns where a year's running balance starts (`BalanceStart`: day + seconds, `isUserStart` = the user's own balance start with the opening balance): 1 January with 0 — or, with carry-over, with the balance carried over from the previous years — or on the user's balance start inside the year (with carry-over with the opening balance, without it with 0); `null` if it starts after the year. `currentBalance()` = the balance so far (dashboard, admin list), the same number the current year's report ends with. Soll capped to today; Ist counts every entry, also ones entered in advance (like the year view).
- **`AbsenceDayCalculator`**: Counts chargeable absence days (float), excluding weekends, user-assigned holidays (half-day holidays count half), and (optionally) global public holidays via `HolidayProviderInterface`. Prefer `countForRequest()`, which uses the requester's holidays and the request's half-day flag.
- **`AbsenceRequestService`**: The absence workflow shared by UI and API — `create()` (active type, half-day toggle, `AbsenceRequestValidator`, quota via `AbsenceQuotaService::checkRequestWithinQuota()`, auto-approval, admin mail), `cancel()`, `assertDecidable()`, `approve()`, `reject()`.
- **`TimeEntryService`** / **`WorkLocationService`** / **`TimeEditPolicy`**: Timer start (optionally earlier) and stop; `stop()` (now) and `stopEarlier()` (in the past — an edit: locks checked first) split the timer around entries recorded meanwhile and return all parts; time-entry create/update/delete with overlap resolution — `update()` of a running timer (no end in the database) checks the start like an earlier `start()` but only the added part (moved earlier) for overlaps — a start moved later must not lie inside another entry — and with an end stops it like `stopEarlier()` (the entry form: `TimeEntryType` option `running`, end time required otherwise), setting/clearing a day's work location. `TimeEditPolicy` holds the edit locks for regular users (setting `usersAreAllowedToChangeTimeEntries`, current + previous month); services take `$enforceLocks` (UI: always, API: not for admins). Services use `ClockInterface` (tests: `mockTime()`).
- **`DomainRuleViolation`**: Exception for violated business rules (`rule` code, translation key + parameters, HTTP status, `propertyPath`, translation `domain`, default `messages`). UI: flash/form error via `trans()`; API: problem response; MCP: tool error.
- **Admin services** (shared by the API and MCP, input = the API DTOs; the admin UI validates through its forms and uses only `UserAdminService::delete()` and `WorkLocationTypeAdminService::save()`, so a rule changed in a service must be changed in the form as well): `UserAdminService` (`create()`, `update()` refuses demoting yourself (`cannot_demote_self`), `delete()` refuses yourself and users who still have data (`still_referenced`)), `HolidayAdminService` (`save()`: `half_days_disabled`, `unknown_user`; `delete()`), `AbsenceTypeAdminService` (`save()`, `setQuota()`, `removeQuota()`), `WorkLocationTypeAdminService` (`update()`, `save()`), `SettingsAdminService` (`update(input, via)` refuses disabling the caller's own channel (`would_lock_out`); `replaceLogo(bytes, filename)` with the form's `SettingsType::logoConstraint()`; `logoUrl()`). `UniqueEntityGuard::assertUnique()` checks an entity's `#[UniqueEntity]` constraints before the flush and throws `duplicate` (409, validators domain, path mapped to the input field). `QuotaDaysValidator` (`src/Service`) checks quota days and throws `ValidationFailedException`.
- **`AbsenceNotifier`**: Sends Twig-templated emails — to the requester on approval/rejection, and to all admin email addresses when a new request is created.
- **`UserYearReportBuilder`**: Assembles the full year report for a user. Each day row includes `workLocationName` and `workLocationIcon` — resolved from an explicit `WorkLocation` record or (for real workdays with entries) from the default `WorkLocationType`. All work locations for the year are loaded in a single query via `WorkLocationRepository::buildTypeMapForUser()`. Soll seconds are capped to today (exclusive: tomorrow 00:00) so that future workdays do not create a phantom deficit in the delta. `report()` returns `{months, total}`: the year total (plus `sinceStart`: Ist/Soll/Δ from the balance start, for the year summary card) and per month `balanceSeconds`/`balance`, the running balance at the month's end (from `OvertimeBalanceCalculator::startOfYear()`, `null` before it starts); `build()` returns only the months (CSV).
- **`BrandingManager`** / **`SvgSanitizer`**: Logo upload (settings) and the favicons generated from it. SVG logos are cleaned with an allow-list (drawing elements and presentation attributes in the SVG namespace only, plus `xml:space`, `href`/`xlink:href="#id"` on gradients, patterns, `<use>` and `<textPath>`, and raster `data:` images on `<image>`; links stay without their target (an `<a>` without `href` is a plain group); text on a path counts as drawn only directly in `<text>` (or a link in it) along a `<path>`; `url()` only as `url(#id)`; no foreignObject, animations, `@import`; a DOCTYPE is removed before parsing; its internal subset may only contain comments and simple text entities (read in one pass, expanded beforehand, first declaration wins, declarations of predefined entities are ignored); anything else, including a further `<!DOCTYPE` anywhere in the file, is rejected; libxml never expands entities). Unreadable files raise `settings.logo.unreadable`; an SVG with an unsafe `<style>`, an `<image>`/`<use>`/`<textPath>` pointing elsewhere, more than 50,000 elements, or nothing drawn left raises `settings.logo.svg_unsupported` (both `DomainRuleViolation`s from `LogoViolation`, shown at the logo field). The rendering cost of an SVG is not limited (admin-only upload). Only new uploads are cleaned; existing logos are left as they are. `handleLogoUpload()` takes any `File` (an `UploadedFile` from the form, a temp file from API/MCP); tests write branding files into `%kernel.cache_dir%/branding` (`config/services.yaml`).
- **`DashboardDataBuilder`**: Assembles all dashboard template variables. Includes the month balance and the running overtime balance (`balanceSeconds`, `OvertimeBalanceCalculator::currentBalance()`), `locationTypes` (active types), `todayWorkLocation` (today's explicit record or `null`), and `defaultLocationType` — the latter two are only queried when active location types exist. `runningEditable` says whether the running timer may be corrected in the entry form (`TimeEditPolicy`: editing allowed and its start month editable; the "edit" link next to "since 08:50"). While a timer runs, `live` holds what the Stimulus controller `live_timer_controller.js` needs to keep the figures counting: the running entry's start, render time and the user's next local midnight (Unix ms), today's raw seconds, the break rule (`TimeTrackingCalculator::breakRule()`), and each figure's value without today's net time (`balanceBaseSeconds` `null` when today is before the balance start); the client applies that rule, reloads at midnight and when `GET /time/running` (`_time_running`, session JSON from `liveStatus()`: running entry id, server time, today's raw seconds, break rule) differs from its extrapolation; that answer also corrects the client clock.

### Frontend

Assets are managed with **Symfony AssetMapper** (no Webpack/Encore). JavaScript lives in `assets/` and uses **Stimulus.js** controllers (`assets/controllers/`). Bootstrap 5 and FontAwesome are bundled as static files. Turbo (Hotwire) is enabled for page transitions.

### Time zone

The app computes and displays in the PHP default time zone: "today", day boundaries, Twig dates, forms, the API and MCP all use it. `Kernel::boot()` sets it to the organisation default `APP_TIMEZONE` (default `Europe/Berlin`, parameter `app.timezone`); `UserTimeZoneListener` switches it per request to the authenticated user's zone (`User.timeZone`, null = default), again before every MCP JSON-RPC request (`Mcp\Event\RequestEvent`, also each message of a batch), and back on `kernel.terminate`. `UserTimeZone::apply()` (also sets Twig's zone) switches to the user whose data a request handles — API `findUser()`/`resolveUser()` and time entries or absence requests by id (`switchToOwner()`), MCP `targetUser()` and `McpContext::switchToOwner()` for records by id, the admin year report — so a user's days are always their own local days; switch before loading their data, and convert values loaded earlier (`McpContext::local()`, `setTimezone()`): hydrated values keep the zone they were read in. MCP results with times of another user's data carry `timeZone`. `App\Clock\CurrentZoneClock` decorates `clock` so `now()` always answers in the current zone (Symfony's static `NativeClock` keeps the zone of its first call, which on API/MCP requests happens in the firewall). Mails are rendered by the Messenger worker in the organisation zone: print calendar days there with `|date('d.m.Y', false)` (no conversion). The database stores points in time in UTC: `App\Doctrine\UtcDateTimeImmutableType` replaces `datetime_immutable` (converts on write, reads into the current zone). DATE columns are calendar days — DQL parameters compared with them must pass `Types::DATE_IMMUTABLE` explicitly, otherwise a DateTimeImmutable is inferred as `datetime_immutable` and shifted to UTC (local midnight becomes a time on the previous day ahead of UTC, a later time on the same day behind it). The test suite runs in UTC (`.env.test`); tests for other zones use the `AppTimeZone` trait or a user's `setTimeZone()` (`tests/*/TimeZoneTest.php`, `tests/*/UserTimeZoneTest.php`). Tests of queries on DATE columns run in a zone ahead of and one behind UTC (`AppTimeZone::zonesAroundUtc()`): a missing `Types::DATE_IMMUTABLE` shifts `<=`/`>` bounds only in the one and `>=`/`<` bounds only in the other.

### Environment & Configuration

Copy `.env.example` to `.env.local` for local development. Required variables:
- `DATABASE_URL` — MariaDB/MySQL/PostgreSQL connection string
- `MAILER_DSN` — SMTP transport
- `DEFAULT_URI` — absolute base URL used in outgoing emails
- `MAIL_FROM` — sender address for notification emails
- `DEV_MAIL_RECIPIENT` — overrides all recipients in `dev` environment
- `APP_TIMEZONE` — optional, default time zone of the organisation (default `Europe/Berlin`); users can pick their own

Tests use `.env.test` (+ git-ignored `.env.test.local` for `DATABASE_URL`) and require a real database (not mocked). The CI workflow spins up a MariaDB 11.8 service container, creates the test database and runs the migrations. `dama/doctrine-test-bundle` rolls every test back. Base classes in `tests/Support`: `FunctionalTestCase` (browser + `TestDataFactory`, same-origin header for stateless CSRF), `DatabaseTestCase` (services against the DB), `ApiTestCase` (`actAs()`, `api()`, `assertProblem()`, OpenAPI contract check). Notes: the kernel reboots between requests, so create fixtures before the first request of a test; `Request::create()` sends `Accept-Language: en` by default; queued mails are asserted with `assertQueuedEmailCount()`.

Docker: `Dockerfile` (Apache + PHP 8.4, `docker/app/` holds `php.ini`, the vhost and the entrypoint) and `compose.yaml` (services `app`, `worker` for Messenger mails, `db` MariaDB 11.8). The entrypoint runs every console command as `www-data`, generates `APP_SECRET` into the `app_data` volume if it is unset, waits for the database and runs the migrations only in `app` (`RUN_MIGRATIONS=1`). Compose settings use the prefix `TT_` because Compose also reads the app's `.env`. `variables_order = "EGPCS"` is required so Symfony sees the container environment under mod_php. The vhost serves `/uploads` and `/favicon` with a sandbox CSP and `nosniff` (uploaded logos share the app's origin). The `docker` CI job runs `docker compose up --wait`, requests `/login` and checks that CSP header. `docker/public` and `docker/local` are only database containers for local development.

PHP versions: CI runs PHP **8.4**, local development and production (`deploy.sh`) run 8.5. Code and `composer.lock` must stay compatible with 8.4.

## Conventions

- **Language**: code, comments, commits, PRs and `CHANGELOG.md` are in English. All user-facing text is a translation key present in both `translations/messages.de.yaml` and `messages.en.yaml` (validators in `validators.*.yaml`) — no hard-coded strings in templates, controllers, flash messages or mails.
- **Thin controllers**: business logic goes into `src/Service`; controllers carry `#[IsGranted(...)]` at class level (only the public `SecurityController`, `ResetPasswordController` and the client-facing `OAuthController`/`OAuthMetadataController` do not, nor the API controllers, which rely on `access_control` for `^/api/v1` plus method-level `#[IsGranted('ROLE_ADMIN')]`). State-changing actions are POST with a CSRF token (`csrf_token('<action>_' ~ id)` / `isCsrfTokenValid`).
- **Day maths** always via `DayPortion`; day counts are `float` and rendered with `|days`.
- **Doctrine**: `orderBy()`/`addOrderBy()` take the `SortDirection` enum; every migration declares `isTransactional(): false` and a working `down()`.
- **Symfony versions** are pinned centrally via `extra.symfony.require`; individual `symfony/*` constraints stay `*`. `bump-after-update` is off on purpose.
- **Frontend**: Stimulus controllers only (no inline scripts); JS packages via `importmap.php`. Links that log out, switch user or download need `data-turbo-prefetch="false"`.
- **Tests** for every new service/entity logic in `tests/`, mirroring `src/`; every API endpoint gets functional tests in `tests/Api` (own data, foreign data → 404, admin, validation, rules).
- **API**: new endpoints follow `docs/adr/0001-rest-api-v1.md`; breaking changes need `/api/v2`.
- **MCP**: new capabilities that the API offers usually get a tool, too (`docs/adr/0002-mcp-server.md`); every tool gets tests in `tests/Mcp` (own data, foreign data, admin, read-only scope, rule violations as tool errors).
- **Docs**: user-visible changes get an entry under `## [Unreleased]` in `CHANGELOG.md` (Added / Changed / Removed / Fixed); changes to the domain model or services are reflected in this file.

## Claude Code setup (`.claude/`)

- `skills/feature` — end-to-end workflow for features (model, shared service, UI, API/MCP, docs).
- `skills/bugfix` — failing test first, root-cause fix, same mistake elsewhere, CHANGELOG "Fixed".
- `skills/testing` — test DB setup, base classes, `TestDataFactory`, time mocking, pitfalls, coverage gate.
- `skills/api-endpoint` — checklist for a new or changed `/api/v1` endpoint (ADR 0001).
- `skills/mcp-tool` — checklist for a new or changed MCP tool (ADR 0002).
- `skills/github` — branch, commit, PR, review comments, CI, merge and issue conventions.
- `skills/pr-review` + `agents/reviewer.md` — review with one or more fresh-context subagents against the project checklist, re-check loop after fixes.
- `skills/migration` — creating and checking Doctrine migrations.
- `skills/dependency-update` (`/dependency-update`, manual only) — Composer, Symfony and importmap updates.
- `skills/release` (`/release`, manual only) — release PR with the finalized changelog, tag after the merge, GitHub release (`main` is protected).
- `settings.json` — shared permissions; personal overrides go into the git-ignored `settings.local.json`.
