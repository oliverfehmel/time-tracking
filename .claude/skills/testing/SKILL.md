---
name: testing
description: How to write and run PHPUnit tests in this app — test database setup, choosing the base class (DatabaseTestCase, FunctionalTestCase, ApiTestCase, McpTestCase), TestDataFactory, mockTime(), time zones, mails, the OpenAPI contract check, coverage gate. Use whenever writing, fixing or running tests, or when a test fails for unclear reasons. Not for deciding *what* to build (feature / bugfix skills).
---

# Testing

Every change to logic comes with tests; changed behaviour means changed tests. Tests mirror `src/` (`src/Service/Foo.php` → `tests/Service/FooTest.php`), are `final`, and their method names state the expected behaviour (`testFullDayAbsenceOnHalfDayHolidayCountsHalf`).

## Test database

Tests run against a real database; nothing is mocked at the persistence level.

- `DATABASE_URL` goes into the git-ignored `.env.test.local` (Doctrine appends `_test` to the database name). Never read or print that file — it is denied in `.claude/settings.json`; ask the user if the DB is not reachable.
- Once, and after every new migration:
  ```bash
  php bin/console doctrine:database:create --env=test --if-not-exists
  php bin/console doctrine:migrations:migrate --env=test --no-interaction
  ```
- `dama/doctrine-test-bundle` wraps every test in a transaction and rolls it back — no cleanup code, no `TRUNCATE`.
- The suite runs in **UTC** (`.env.test`, `phpunit.dist.xml`) and fails on deprecations, notices and warnings.

## Choosing the base class (`tests/Support`)

| You test … | Base class | Gives you |
|---|---|---|
| Pure logic without container/DB (value objects, `DayPortion`, formatters) | `PHPUnit\Framework\TestCase` | — |
| A service or repository against the DB | `DatabaseTestCase` | `$this->em`, `$this->factory`, `$this->service(Foo::class)`, `mockTime()` |
| A UI page, form or controller | `FunctionalTestCase` | `$this->client`, `loginAs()`, `reload()`, `assertFlash()`, `csrfTokenFor()`, `mockTime()` |
| A `/api/v1` endpoint | `ApiTestCase` | `actAs($user, $scope)`, `api()`, `apiRaw()`, `assertStatus()`, `assertProblem($status, $code)`, `assertViolation()`; the settings row exists |
| An MCP tool | `McpTestCase` | `actAs()`, `callTool()`, `toolError()`, `toolNames()`, `rpc()` |

Fixtures come from `TestDataFactory` (`user()`, `admin()`, `settings([...])`, `absenceType()`, `absenceRequest()`, `quota()`, `holiday()`, `timeEntry()`, `workLocationType()`, `workLocation()`, `oauthGrant()`, `oauthAccessToken()`, `save()`). Extend the factory instead of building entities by hand in several tests. Use unique emails/keys per test (the factory generates them when omitted).

## Pitfalls

- **Kernel reboot**: the test client reboots the kernel between requests, and `$this->em`/`$this->factory` always belong to the current kernel. After the second request `$this->em` is therefore a new, empty entity manager and entities created earlier are detached. Create all fixtures **before the first request**; afterwards read state with `reload($entity)` or a fresh query, not the object you hold.
- **"Now"**: services use `ClockInterface`. Pin it with `self::mockTime('2026-11-05 10:00:00')` (from `ClockSensitiveTrait`, already in the base classes), usually in `setUp()`, and name the weekday in the class docblock when it matters (edit locks: current + previous month). A test whose result depends on the real date or time of day (e.g. entries "today" ending later than now) is flaky — pin the clock. To investigate a test that already fails only sometimes, follow the "Flaky test" step of the `bugfix` skill.
- **Time zones**: switch zones with the `AppTimeZone` trait or a user's `setTimeZone()`. Call `self::useAppTimeZone('Europe/Berlin')` **before** `parent::setUp()` (the kernel must boot in that zone), and then pass `mockTime()` a `DateTimeImmutable` — a string is resolved against the saved UTC clock (see `tests/Api/TimeZoneTest.php`). Queries on DATE columns are tested in both `zonesAroundUtc()` (data provider) — a missing `Types::DATE_IMMUTABLE` only shows in one of them. Legacy aliases: `legacyZoneAlias()` (skips without tzdata-legacy).
- **Mails** are queued via Messenger: `self::assertQueuedEmailCount(n)` counts the mails of *all* requests of the test so far; `getMailerMessage($i)` returns them in order.
- **Locale**: the default locale is `de`. UI pages and flashes render in German — assert the German text, the translation key (`assertFlash()` takes the key) or a rule code. `/api/v1` and `/mcp` read `Accept-Language`: `Request::create()` sends `en`, so API problem details are English in tests, while `McpTestCase` sends `de` (other languages via `withLanguage()`), so MCP tool errors are German.
- **CSRF**: `FunctionalTestCase` sends `Sec-Fetch-Site: same-origin` (stateless form CSRF); for `csrf_token('<action>_' ~ id)` buttons read the token from the rendered page with `csrfTokenFor($pageUrl, $formActionUrl)`.
- **Session files**: the test browser keeps its session in `var/cache/test/sessions` (one file per session, replaced via rename). On Windows a scanner holding the file open makes that rename fail, which Symfony's `MockFileSessionStorage` only reports as a vendor warning — the request's session changes (CSRF tokens, flashes) were then silently lost. `config/services.yaml` (`when@test`) therefore uses `tests/Support/Session/RetryingMockFileSessionStorage`, which retries and throws if the file stays locked; keep it when touching the session config.
- **Translations**: `TranslationCompletenessTest` checks both languages, placeholders and that keys used in templates/code exist — except its documented blind spots (keys in variables, `sprintf()` keys, …; see its docblock), which you check by hand. A new dynamic key prefix (`'status.' . $x`) must be enumerated there.
- **API contract**: every JSON response in `ApiTestCase` is validated against the generated OpenAPI document, and `ApiDocumentationTest` fails for undocumented routes — a schema failure means the attributes or the view are wrong, not the test.
- **Completeness tests** fail when a new route or tool is not registered: `tests/Api/ReadOnlyTokenTest.php` (every writing `/api/v1` route) and `tests/Mcp/ToolAccessTest.php` (every writing tool, `userId`/id/admin tools).

## What to cover

The happy path is not enough. Typical cases here: weekends, full/half user holidays, approved/pending/cancelled absences, half-day requests with the toggle on and off, year and month boundaries, DST changes, running timers, empty data, regular user vs. admin, foreign data, read-only tokens. API and MCP specifics: see the `api-endpoint` and `mcp-tool` skills.

## Running

```bash
php bin/phpunit tests/Service/TimeTrackingCalculatorTest.php        # one file
php bin/phpunit --filter testHalfDay tests/Service/                  # one test / pattern
php bin/phpunit                                                      # everything, before every commit
```

CI fails below **97 % line coverage**. Check locally (needs pcov or Xdebug with `XDEBUG_MODE=coverage`):

```bash
php bin/phpunit --coverage-clover var/coverage/clover.xml && php .github/check-coverage.php var/coverage/clover.xml 97
php bin/phpunit --coverage-text --show-uncovered-for-coverage-text   # per class, incl. classes without any coverage
php bin/phpunit --coverage-html var/coverage/html                     # the uncovered lines themselves (open index.html)
```

New code should be covered by its own tests, not lifted over the line by unrelated ones. If the DB or a coverage driver is not available, say so instead of claiming the suite passed.
