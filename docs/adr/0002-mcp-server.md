# ADR 0002: MCP server with an embedded OAuth 2.1 authorization server

- Status: Accepted
- Date: 2026-12-01
- Deciders: Oliver Fehmel

## Context

Users want to control their time tracking from an AI assistant, including on the phone ("I forgot to stop the
timer, I left at 17:15"). The Model Context Protocol (MCP) is the way assistants such as Claude (claude.ai, the
mobile and desktop apps, Claude Code) reach external tools.

Requirements:

- The same capabilities and rules as the REST API (ADR 0001): own data for regular users, everything for admins,
  edit locks, half days, absence workflow. Admin tools exist, but only admins can see and use them.
- Works with claude.ai and the mobile apps. Their custom connectors connect to a remote MCP server over HTTP and
  authenticate with OAuth (discovery via RFC 9728/8414, dynamic client registration, authorization code + PKCE);
  a static API key cannot be entered there.
- The organisation decides whether the REST API and the MCP server may be used at all, and by whom.

## Decision

### 1. MCP endpoint inside the app (`/mcp`, `symfony/mcp-bundle`)

The MCP server is part of the Symfony app, built with `symfony/mcp-bundle` on the official PHP SDK (`mcp/sdk`),
streamable HTTP transport at `/mcp`. Tools are services in `src/Mcp/Tool/` with `#[McpTool]` attributes; they are thin
and call the same domain services as the UI and the API (`TimeEntryService`, `WorkLocationService`,
`AbsenceRequestService`, `UserYearReportBuilder`, …). `McpContext` holds the shared rules (current user, write scope,
admin check, `userId` resolution, edit locks = not admin) and converts `DomainRuleViolation`s into tool errors
(`isError: true` with the translated message and the rule code), so the model can explain or correct the request.

A separate MCP process that wraps the REST API was rejected: a second deployment, a second set of credentials and
no OAuth for claude.ai without building the authorization server anyway.

The bundle and SDK are pre-1.0 (`symfony/mcp-bundle` 0.15, `mcp/sdk` 0.9). The integration surface is small (tool
attributes, one registry decorator, the bundle config), which keeps upgrades cheap.

Tool input is tailored to language models: times as `HH:MM` relative to the obvious day (for `stop_timer` the day
the timer was started, so a timer forgotten overnight stops on its start day) or `YYYY-MM-DD HH:MM`, days as
`YYYY-MM-DD`/`today`/`yesterday`, locations and absence types by name, key or id. Output uses `H:MM` durations and
local `YYYY-MM-DD HH:MM` times; `get_status` tells the model the current date, time zone and permissions.

`TimeEntryService::start()`/`stop()` gained an optional point in time for this ("I started at 8:00", "I left at
17:15"). Earlier times change recorded time, so the edit locks apply to regular users, exactly like editing an entry.
A time within a minute of now counts as "now" (models repeat the current time from `get_status`). If entries were
recorded inside the timer's period, an earlier stop keeps only the part before them and `stop_timer` reports
`adjusted: true`. The REST API v1 timer endpoints do not offer the earlier time yet; adding an optional field there
would be a non-breaking follow-up.

### 2. Tools

| Area | Tools |
|---|---|
| Status, timer | `get_status`, `start_timer` (optionally earlier start and work location), `stop_timer` (optionally earlier end) |
| Time entries | `list_time_entries`, `create_time_entry`, `update_time_entry`, `delete_time_entry` |
| Report | `get_time_report` (months, optionally the days of one month) |
| Work locations | `list_work_location_types`, `set_work_location`, `clear_work_location` |
| Absences | `list_absence_types`, `get_absence_quotas`, `list_absence_requests`, `request_absence`, `cancel_absence_request`, `list_holidays` |
| Admin | `admin_list_users`, `admin_list_pending_absence_requests`, `admin_approve_absence_request`, `admin_reject_absence_request` |

Admin tools carry the prefix `admin_`. `RoleAwareRegistry` decorates the bundle's registry and hides them from
regular users (not listed, not callable); each admin tool checks the role again. Tools carry MCP annotations
(`readOnlyHint`, `destructiveHint`) so clients can ask before deleting or cancelling.

### 3. Authentication: OAuth 2.1 authorization server in the app, plus API tokens

Firewall `mcp` (`^/mcp`, stateless) with `McpTokenHandler` accepts:

- **OAuth access tokens** (`tto_…`) issued to clients such as claude.ai;
- **personal API tokens** (`tt_…`, ADR 0001) for clients configured with a static header.

A 401 carries `WWW-Authenticate: Bearer resource_metadata=".../.well-known/oauth-protected-resource/mcp"`, from which
clients discover the authorization server.

The authorization server is a small implementation in `src/Security/OAuth/` instead of a library:
`league/oauth2-server` needs key pairs for JWTs and has no dynamic client registration, and MCP needs only a narrow,
well-specified subset:

| Endpoint | Spec | Notes |
|---|---|---|
| `GET /.well-known/oauth-protected-resource[/mcp]` | RFC 9728 | resource = `/mcp`, authorization server = the app |
| `GET /.well-known/oauth-authorization-server` | RFC 8414 | |
| `POST /oauth/register` | RFC 7591 | open registration; public (`none`) or confidential clients (secret shown once, hashed) |
| `GET/POST /oauth/authorize` | OAuth 2.1 | login + consent page; PKCE S256 required; `resource` (RFC 8707) must name this server; `iss` in the response (RFC 9207); errors are shown, never redirected |
| `POST /oauth/token` | OAuth 2.1 | `authorization_code`, `refresh_token` |
| `POST /oauth/revoke` | RFC 7009 | refresh token revokes the connection, access token only itself |

Security properties:

- Codes, access tokens, refresh tokens and client secrets are random (256 bit) and stored only as SHA-256 hashes.
- Codes live 5 minutes and are single-use (claimed with one conditional `UPDATE`, so parallel exchanges cannot both
  win); a replayed code revokes the connection created with it.
- Access tokens are opaque, live 1 hour and are only accepted by `/mcp` (not by `/api/v1`).
- Refresh tokens rotate on every use and expire after 90 days without use. Their plain value is an HMAC of a per-grant
  salt and a generation counter under `APP_SECRET`, so only the hash is stored, yet a parallel refresh with the
  previous token within 60 seconds receives the *current* token again instead of forking the rotation. The previous
  token after that window means reuse (possibly theft): the connection is revoked (OAuth 2.1 §4.3.1).
- Redirect URIs: https, http on loopback addresses (port may vary, RFC 8252) or private-use schemes; exact match
  otherwise. Because registration is open, no authorization error is redirected to the client (that would make the
  server an open redirector, RFC 9700 §4.11.2); only the user's decision on the consent page redirects.
- The consent page shows the (unverified, self-declared) client name and where the code is sent, and cannot be framed
  (`X-Frame-Options: DENY`, `frame-ancestors 'none'`). The user can grant read-only access by unticking "Allow
  changes". Connecting while impersonating is forbidden, like creating API tokens.
- Client registration is rate-limited per IP address (20 per hour, `config/packages/rate_limiter.yaml`).
- Re-authorising the same client replaces the previous connection.
- Every user sees and disconnects their connected apps under Profile → API tokens; admins on the user edit page.
- Housekeeping is opportunistic (expired access tokens on refresh, abandoned registrations on registration) and
  available as `app:oauth:purge` for a cron job.

The OAuth endpoints belong to the `main` firewall (the consent page needs the login session; the login redirect
returns to the authorization request). Token, registration and revocation endpoints are public and authenticate the
client; they answer with CORS headers for browser-based clients.

DNS rebinding protection of the SDK is switched off (`allowed_hosts: false`): it protects unauthenticated local
servers, while this endpoint is public under the app's host name and requires a bearer token on every request.

### 4. Organisation settings: who may use the REST API and the MCP server

`Settings` gets `apiAccess` and `mcpAccess` (`ExternalAccess`: `disabled`, `admins`, `all`), edited in the general
settings. Existing installations keep the REST API open for everybody (`all`); the MCP server starts `disabled` and
has to be switched on deliberately.

- `ExternalAccessListener` (after the firewall) answers `/api/v1` with a 403 problem `api_disabled` and `/mcp` with a
  403 JSON-RPC error. Every API operation documents the 403 (`AccessDisabledDescriber`).
- While MCP is `disabled`, discovery, registration, authorization and token endpoints answer 404. With `admins`,
  regular users cannot authorise and existing connections cannot be refreshed.
- API tokens can be created while either path is allowed for the user (tokens work for both).
- Tokens and connections are not deleted when access is switched off; they work again when it is switched back on.

## Consequences

- claude.ai, the Claude apps and Claude Code connect with the server URL alone; the user logs in once and allows
  access.
- New dependencies: `symfony/mcp-bundle`, `mcp/sdk` (+ `opis/json-schema`, `php-http/discovery`, PSR-7 via
  `nyholm/psr7`).
- The OAuth server is security-sensitive code maintained in this repository; it is limited to the flows MCP needs and
  covered by tests (`tests/Security/OAuth`, `tests/Controller/OAuthFlowTest.php`).
- MCP sessions are stored as files in `var/data/mcp-sessions` (outside the cache and in the Docker data volume, so
  deployments do not end them). Several app servers behind a load balancer would need a shared session store (bundle
  option `session.store: cache`).
- Registration is open by design (RFC 7591, required by claude.ai). It is rate-limited per IP, and abandoned
  registrations are cleaned up after 7 days.
- The issuer is the app's root URL. Running the app under a path prefix (`X-Forwarded-Prefix`) is not supported for
  MCP: clients look for the metadata at `/.well-known/oauth-authorization-server/<prefix>` on the host.
- Changing `APP_SECRET` does not invalidate connections, but a parallel refresh right after the change may fail once.
