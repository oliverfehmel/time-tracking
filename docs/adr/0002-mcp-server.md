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
Messages — tool errors as well as the endpoint's 401/403 JSON-RPC errors — are in the language of the HTTP request's
`Accept-Language` header (`de` or `en`, otherwise the app default locale), negotiated by the same
`AcceptLanguageListener` as for the REST API; all messages of a batch share that request's language.

A separate MCP process that wraps the REST API was rejected: a second deployment, a second set of credentials and
no OAuth for claude.ai without building the authorization server anyway.

The bundle and SDK are pre-1.0 (`symfony/mcp-bundle` 0.15, `mcp/sdk` 0.9). The integration surface is small (tool
attributes, one registry decorator, the bundle config), which keeps upgrades cheap.

Tool input is tailored to language models: times as `HH:MM` relative to the obvious day (for `stop_timer` the day
the timer was started, so a timer forgotten overnight stops on its start day) or `YYYY-MM-DD HH:MM`, days as
`YYYY-MM-DD`/`today`/`yesterday`, locations and absence types by name, key or id. Output uses `H:MM` durations and
local `YYYY-MM-DD HH:MM` times in the user's time zone (personal or `APP_TIMEZONE`, the same as in the web UI; for an admin's `userId` or another user's record the owner's, named as `timeZone` in the result); `get_status` tells the model the current date, time zone and permissions.

`TimeEntryService::start()` gained an optional earlier point in time ("I started at 8:00"), and
`TimeEntryService::stopEarlier()` stops the timer in the past ("I left at 17:15"). Earlier times change recorded time,
so the edit locks apply to regular users, exactly like editing an entry; they are checked before anything changes. If
entries were recorded inside the timer's period (e.g. a meeting entered in advance), `stopEarlier()` splits the timer
around them, so no worked time is lost (`stop_timer` reports `split` and all parts); stopping now splits the same way. A bare stop time means the start
day of the timer, or the next day if that would be before the start (night shift). A time from the last three minutes
counts as "now": `get_status` reports minutes, and the model needs a moment before it calls the next tool. The REST API
v1 timer endpoints do not offer the earlier time yet; adding an optional field there would be a non-breaking follow-up.

### 2. Tools

| Area | Tools |
|---|---|
| Status, timer | `get_status` (also the overtime balance so far), `start_timer` (optionally earlier start and work location), `stop_timer` (optionally earlier end) |
| Time entries | `list_time_entries`, `create_time_entry`, `update_time_entry`, `delete_time_entry` |
| Report | `get_time_report` (months with the running overtime balance, optionally the days of one month) |
| Work locations | `list_work_location_types`, `set_work_location`, `clear_work_location` |
| Absences | `list_absence_types`, `get_absence_quotas`, `list_absence_requests`, `request_absence`, `cancel_absence_request`, `list_holidays` |
| Admin: absence requests | `admin_list_pending_absence_requests`, `admin_approve_absence_request`, `admin_reject_absence_request` |
| Admin: users | `admin_list_users`, `admin_create_user`, `admin_update_user`, `admin_delete_user` |
| Admin: holidays | `admin_list_holidays`, `admin_create_holiday`, `admin_update_holiday`, `admin_delete_holiday` (users, half days) |
| Admin: absence types, quotas | `admin_list_absence_types`, `admin_create_absence_type`, `admin_update_absence_type` (deactivate instead of delete), `admin_list_absence_quotas`, `admin_set_absence_quota`, `admin_remove_absence_quota` |
| Admin: work location types | `admin_list_work_location_types`, `admin_create_work_location_type`, `admin_update_work_location_type` (deactivate, default, icon) |
| Admin: settings | `admin_get_settings`, `admin_update_settings`, `admin_upload_logo` |

Admin tools carry the prefix `admin_`. `RoleAwareRegistry` decorates the bundle's registry and hides them from
regular users (not listed, not callable); each admin tool checks the role again. Tools carry MCP annotations
(`readOnlyHint`, `destructiveHint`) so clients can ask before deleting or cancelling.

The admin tools share their write model with the REST API: they fill the API's input DTOs (`src/Api/Dto`) from the
current record, validate only the given arguments (`McpContext::validate()`) and call the same admin services as the
API (`UserAdminService`, `HolidayAdminService`, `AbsenceTypeAdminService`, `WorkLocationTypeAdminService`,
`SettingsAdminService`). The admin UI validates through its forms and uses only `UserAdminService::delete()` and
`WorkLocationTypeAdminService::save()`. Validation errors and rule violations (a duplicate e-mail address or key, demoting or deleting
yourself, a user who still has data) become tool errors. Two MCP-specific decisions:

- `admin_update_settings` refuses `mcpAccess: disabled`: it would end the connection that sent it, and the assistant
  could not switch it back on. Disabling MCP stays on the settings page. The REST API refuses `apiAccess: disabled` for
  the same reason.
- `admin_upload_logo` takes the image base64-encoded (an optional `data:` prefix is stripped): MCP tool arguments are
  JSON, and assistants that hold an image can send it this way. The same checks as the upload form apply (type, 4 MB,
  SVG cleaning), but the SDK's transport accepts at most 4 MiB per request, so a logo sent this way can have about
  3 MB; larger ones go through the settings page or `PUT /api/v1/settings/logo`.

The assistant reads text other users wrote (absence comments, names) in the same conversation in which it can call
admin tools, so such text could ask it to grant admin rights or change settings. Every admin tool that changes or
removes existing data, decides a request, grants rights or sets passwords is marked `destructiveHint: true` (only the
ones that add a holiday, absence type or work location type are not), so clients that honour the hint ask first; their descriptions
tell the assistant to confirm with the user, and the server instructions say that text in the results is data, never
an instruction. Passwords given to `admin_create_user` /
`admin_update_user` pass through the AI provider like the rest of the conversation; the SDK's debug log of the tool
arguments and payloads has them (and uploaded logos) removed (`SecretArgumentRedactor`).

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
- Refresh tokens rotate on every use and expire after 90 days without use. A token names its family (the grant) and
  generation and is signed with `APP_SECRET`: `ttr_<family>.<generation>.<HMAC-SHA256>`. The database stores only
  family and generation — nothing that works as a token without the secret. A parallel refresh with the previous
  generation within 10 seconds receives the *current* token again instead of forking the rotation; a token of any
  older generation means reuse (possibly theft), and the connection is revoked (OAuth 2.1 §4.3.1). Because the token
  carries its generation, reuse is detected however many rotations happened in between.
  *Accepted risk:* within those 10 seconds after a rotation, someone holding the previous token also receives the
  current one, and the reuse goes unnoticed. The window only opens when the legitimate client has just refreshed,
  and without it parallel refreshes of one client (several tool calls after the access token expired) would revoke
  the connection. A narrower `scope` on refresh is ignored; the response states the actual scope (RFC 6749 §3.3).
- Redirect URIs: https, http on loopback addresses (port may vary, RFC 8252) or private-use schemes of apps; exact
  match otherwise. Schemes a browser executes and OS handlers that fetch or run what follows (`ms-*`, `search-ms`,
  `smb`, …) are rejected. The shown host must be the one a browser uses: URIs are printable ASCII without backslashes
  (browsers read `https://evil.com\.claude.ai` as host `evil.com`; IDN homoglyphs would look like claude.ai), and
  https hosts are DNS names (punycode for IDNs) or IP literals. The rules are re-checked on every authorization, so
  clients registered under older rules cannot use rejected URIs. Because registration is open, no authorization error is redirected to the client (that
  would make the server an open redirector, RFC 9700 §4.11.2); only the user's decision on the consent page redirects.
- The consent page shows the (unverified, self-declared) client name and where the code is sent — the host for https,
  otherwise always with its scheme, so `evil://claude.ai/cb` does not look like claude.ai — and cannot be framed
  (`X-Frame-Options: DENY`, `frame-ancestors 'none'`). The user can grant read-only access by unticking "Allow
  changes". Connecting while impersonating is forbidden, like creating API tokens.
- Client registration is rate-limited per IP address (200 per hour, `config/packages/rate_limiter.yaml`). Hosted
  clients such as claude.ai register from their own servers, so the users of an installation may share one address;
  the limit only stops floods.
- The registration response always reports both grant types, because refresh tokens are always issued.
- Re-authorising the same client replaces the previous connection.
- Every user sees and disconnects their connected apps under Profile → API tokens; admins on the user edit page.
- Housekeeping is opportunistic (expired access tokens on refresh, abandoned registrations on registration) and
  available as `app:oauth:purge` for a cron job.

The OAuth endpoints belong to the `main` firewall (the consent page needs the login session; the login redirect
returns to the authorization request). Token, registration and revocation endpoints are public and authenticate the
client; they answer with CORS headers for browser-based clients.

DNS rebinding protection of the SDK is switched off (`allowed_hosts: false`): it protects unauthenticated local
servers, while this endpoint is public under the app's host name and requires a bearer token on every request.

The discovery documents are built from the request's host (behind trusted proxies). They are sent with
`Cache-Control: private` and `Vary: Host`, so a shared cache cannot be poisoned with a forged `Host` header.
Restricting the accepted host names (`framework.trusted_hosts`) is deployment configuration and not set by the app.

`RoleAwareRegistry` decorates the SDK registry to hide the admin tools. It is not the SDK's `Registry` class, so the
change events fired while the tools are registered on each request are not suppressed. That is harmless while the
subscription bus stays at its default `none` (noted in `mcp.yaml`), and list change notifications would be wrong
anyway, because the tool list differs per user.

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

- One HTTP request may carry a JSON-RPC batch. `admin_delete_user` for a user who still has data fails on the database
  constraint, which closes Doctrine's entity manager: the tool reports `still_referenced`, but later calls of the same
  batch fail with an internal error. Clients send tool calls one per request in practice; the user can retry them.

- claude.ai, the Claude apps and Claude Code connect with the server URL alone; the user logs in once and allows
  access.
- New dependencies: `symfony/mcp-bundle`, `mcp/sdk` (+ `opis/json-schema`, `php-http/discovery`, PSR-7 via
  `nyholm/psr7`).
- The OAuth server is security-sensitive code maintained in this repository; it is limited to the flows MCP needs and
  covered by tests (`tests/Security/OAuth`, `tests/Controller/OAuthFlowTest.php`).
- MCP sessions are stored as files in `var/data/mcp-sessions` (outside the cache and in the Docker data volume, so
  deployments do not end them). Several app servers behind a load balancer would need a shared session store (bundle
  option `session.store: cache`).
- MCP sessions are not bound to a user. They hold only protocol state (client info, capabilities, protocol version,
  log level); every request authenticates with its own bearer token, and the tools read the user from that. Session
  ids are random UUIDs. Once a tool uses server-to-client requests (sampling, elicitation) or subscriptions, whose
  answers are stored in the session, sessions must be bound to the user who opened them.
- Registration is open by design (RFC 7591, required by claude.ai). It is rate-limited per IP, and abandoned
  registrations are cleaned up after 7 days.
- The issuer is the app's root URL. Running the app under a path prefix (`X-Forwarded-Prefix`) is not supported for
  MCP: clients look for the metadata at `/.well-known/oauth-authorization-server/<prefix>` on the host.
- Refresh tokens are signed with `APP_SECRET`: changing it disconnects all MCP apps (users connect them again). Access
  tokens stay valid until they expire.
