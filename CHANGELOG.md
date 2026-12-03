# Changelog

## [Unreleased]

### Added
- **Overtime balance for the whole year** ([#10](https://github.com/oliverfehmel/time-tracking/issues/10)): The year view (also the admin view of a user's year) starts with a summary of the year — worked time, target time and balance — and every month shows the running balance up to its end. The dashboard has a new "Balance this year" card and shows the balance of the current month in the month card, and the admin time tracking list shows each user's balance. As before, target time only counts up to today, so future workdays do not create a deficit.
- **Balance start for new employees**: A balance start date in the user administration (e.g. the first working day) is the first day with target time (also for earlier years, e.g. after a switch from a previous system), and the balance of that year starts there instead of on 1 January — so a new employee has no deficit for the days and months before. Without a date, target time counts as before. Time recorded before that date still shows as worked time in the month figures and the year totals of the REST API and AI assistant (without target time against it), but not in the year summary card or the overtime balance.
- **Carrying the overtime balance over into the next year** (setting, off by default): Without it every year starts at 0. With it, a user's balance runs on across the years from their balance start — a date in the user administration, otherwise the day of their first time entry, at the latest today — beginning with an opening balance (e.g. hours taken over from a previous system). The year view then also shows the balance carried over from the previous years.
- **Balance in the REST API and MCP**: `GET /api/v1/users/{id}/time-report/{year}` returns `carryOver`, `balanceStartDate`, `openingBalanceSeconds`, `balanceStartIsUserStart`, `balanceSeconds` and a running `balanceSeconds` per month; users have `balanceStartDate` and `openingBalanceMinutes` (admins can set them via `POST`/`PATCH /api/v1/users`), and `/api/v1/me` reports `features.overtimeCarryOver`. The MCP tool `get_time_report` returns `runningBalance` per month and for the year (with `carryOver`, `balanceStart`, `openingBalance` and `balanceStartIsUserStart`), `get_status` the balance so far as `overtimeBalance`, `admin_list_users` each user's balance start and opening balance.
- **Administration via AI assistants (MCP)**: Admins can now also manage users, holidays (incl. half days and the assigned users), absence types and individual quotas, work location types (incl. the default type and icons) and the general settings (incl. the overtime carry-over) and logo through the MCP server; users also get their balance start date and opening balance there, with the same rules as in the administration (e.g. unique e-mail addresses and keys, admins cannot delete or demote themselves). Regular users do not see these tools. The MCP server cannot be disabled from an MCP connection; that stays on the settings page.
- **REST API: work location types and settings**: Admins can create and change work location types (`POST`/`PATCH /api/v1/work-location-types`, also `GET /api/v1/work-location-types/{id}`), read and change the general settings (`GET`/`PATCH /api/v1/settings`, incl. `overtimeCarryOver`; the REST API cannot be disabled through itself) and replace the logo (`PUT /api/v1/settings/logo`).
- **Name for users created on the command line**: `app:create-user` takes an optional `--name`; the profile can only be saved with a name. The command now checks its input like the user administration — a valid, unused e-mail address, `ROLE_USER` or `ROLE_ADMIN`, a password of at least 8 characters, a name of at most 120 characters — and reports what is wrong instead of failing with a database error or creating an account that cannot log in.
- **Live dashboard while the timer runs** ([#21](https://github.com/oliverfehmel/time-tracking/issues/21)): "Worked today", the week and month cards, the month balance and the overtime balance keep counting without reloading the page, with the automatic break taken off as soon as the day goes over 6 or 9 hours (so the figure drops by the break at that moment). A background tab shows the right values the moment it becomes visible again. If the timer is stopped or today's times are changed somewhere else (another tab or device, the REST API, the AI assistant), the dashboard notices within a minute or when you return to the tab and reloads; at midnight it starts the new day.
- **Correcting a running timer** ([#39](https://github.com/oliverfehmel/time-tracking/issues/39)): The dashboard links "edit" next to "running since" while you may change your entries. The form of a running timer keeps it running without an end, so its start can be corrected right away (e.g. work began at 08:10, the timer was started at 08:50); a start in the future, in a locked month, within time recorded before the old start or inside another entry is refused, while entries recorded inside the timer's period (e.g. a meeting entered in advance) do not block the correction. An end entered there stops the timer at that time, split around such entries as when stopping it on the dashboard.

### Changed
- **REST API: clearer duplicate errors**: A duplicate e-mail address, holiday, absence type key or work location type key is now answered with a 409 problem that names the field and says what is duplicated.

### Fixed
- **Time entry form and the end time** ([#39](https://github.com/oliverfehmel/time-tracking/issues/39)): The form said "leave empty = entry continues running", but an empty end time was ignored — a new entry was saved until 17:00 and a cleared end time of a completed entry stayed as it was, each with a success message. New and completed entries now require an end time (an empty one is an error at the field and nothing is saved). Only a running timer may be saved without an end (see "Correcting a running timer" under Added).
- **Summer time starting at midnight**: In time zones where summer time starts at midnight (e.g. Chile, Paraguay, Cuba, Lebanon), the first hour of the day after the switch was counted twice — in the year view, the time report (REST API, AI assistant), the week and month totals and today's worked time (dashboard, AI assistant), and the day view also listed that hour's entries. On the day of the switch, the month totals of the dashboard and the AI assistant also left out the first hour of the month. Each day now ends at the next midnight.
- **Security: uploaded SVG logos**: The cleaning of SVG logos only removed known script elements and links starting with "javascript:"; tricks such as encoded characters, animations that change a link or external styles got through. An SVG is now reduced to drawing elements and attributes (link targets, scripts, animations, external resources removed); classic Illustrator exports (entity declarations, `<switch>`, clip groups), gradients that build on each other (Inkscape), shapes reused via `<use>`, text on a path and embedded PNG/JPEG/GIF/WebP images keep working, and links lose only their target (their artwork stays). An SVG that loads images or shapes from other files, whose styles embed fonts or load anything, that has more than 50,000 elements, or that has no shapes or text left to draw after cleaning, is rejected with a message instead of being stored incomplete. The Docker image also serves `/uploads` and `/favicon` with a sandbox Content Security Policy, so scripts cannot run even if such a file is opened directly; for installations without Docker, the README lists the headers. Only admins can upload a logo. The new cleaning applies to logos uploaded from now on; an SVG logo uploaded before stays as it is — **without Docker, upload it again** (or use a PNG) unless your web server sends the headers from the README. Uploading a PNG/JPG/WebP logo now also removes an SVG favicon left over from an earlier SVG logo.
- **Security: absence overview tooltip**: The name of an absence type was inserted into the tooltip as HTML, so an admin could place markup or script there. Names and comments are now always shown as text.
- **Admin forms show errors instead of failing**: In the administration, several inputs ended in an error page instead of a message at the field: an e-mail address that another user already has or that is longer than 180 characters (also in the profile), an empty user name or e-mail address, an empty holiday name or date, a holiday that already exists with the same name on the same date, an absence type or work location type with an existing or empty name or key, and a second quota for the same user, type and year. These now show a message at the field and nothing is saved.
- **Admins cannot lock themselves out**: Admins can no longer delete their own account or remove their own admin rights in the user administration (the REST API already prevented both). The delete button is no longer shown for your own account. An invalid change to your own account (e.g. an e-mail address already in use) no longer logs you out.
- **Deleting users with data**: Deleting a user who still has time entries, absences, quotas or work locations, or who decided absence requests of others as admin, showed an error page; it now keeps the user and explains why. A pending password reset no longer prevents deleting a user, in the administration and via the REST API (`DELETE /api/v1/users/{id}` answered 409).
- **Settings errors**: Invalid values on the settings page (e.g. negative pause minutes or a logo that is not an image) did not show their error message; the message now appears at the field.
- **"Impersonate" button**: The button in the user list is now translated ("Als User anmelden" in German).
- **Deleting a holiday with an expired form**: When the security token of the delete button had expired, nothing happened without any message; the page now says so.
- **Profile with half-hour daily time**: Users whose daily work time is not a whole number of hours (e.g. 7.5 h) could not save their profile ("not a valid integer"). The field now takes hours with decimals, as in the user administration.
- **Profile errors**: An empty name or e-mail address in the profile showed an error page; an invalid e-mail address was accepted. Both now show a message at the field. An invalid change no longer logs you out.
- **Password reset mail sender**: The password reset mail was sent from a fixed address (`time-tracking@time-tracking.de`) instead of the configured `MAIL_FROM`.
- **Absence overview with an invalid month**: Opening the absence overview with an impossible month in the address (e.g. `?month=2030-13`) showed an error page, and month `00` showed December of the previous year; both now show the current month.
- **Daily work time message**: A daily work time above 24 hours in the profile was rejected with a message in minutes ("between 0 and 1440"), shown twice; it now says once that the time must be between 0 and 24 hours (also in the user administration).
- **Very long passwords**: A password of more than 4096 bytes — e.g. 2000 characters such as `€`, which take three bytes each — passed the length check but could not be hashed, so the profile, the user administration, the password reset and `POST`/`PATCH /api/v1/users` showed an error page or answered 500. It is now rejected with "The password is too long".
- **Broken logo upload**: A logo that looked like an image but could not be read (e.g. an SVG that is not well-formed or a truncated PNG) showed an error page; the settings page now shows a message at the logo field and keeps everything unchanged.
- **Status "pending" in German**: The mail to admins about a new absence request showed the internal value "pending", and the app showed "Pending" in German too (absences page, absence overview incl. the raw value in its tooltip, dashboard); all now say "Ausstehend".
- **Absence starting today on the dashboard**: An absence that starts today was shown as the next absence instead of the current one. The current absence is now marked as pending or approved like the others, and when two half days fall on the same day and one of them is still pending, the dashboard shows the pending one.
- **Impossible times via MCP**: A time with offset such as `2026-02-30T08:00:00Z` or `2026-11-05T24:00:00Z` was silently moved to another day (March 2nd, the next day) and recorded there, e.g. by `create_time_entry`, and a local time that does not exist because of the switch to summer time (e.g. `02:30` on the last Sunday in March) was moved by an hour, also when a night shift ended in it (a timer started in the gap even went back to the previous day); an offset such as `+24:00` shifted the time as well. All of these are now rejected as an invalid time. A night shift ending at `02:30` the morning after the switch now ends at 02:30 instead of 03:30.
- **Impossible offsets in the REST API**: A point in time with an offset beyond RFC 3339 (e.g. `+25:00` or `+99:99`) was accepted and recorded at a shifted time; it is now rejected like any other invalid value.
- **Work location CSV language**: The header and file name of the work location export were always German; they now follow the app language (e.g. `work-locations-….csv` with "Work location,Days" in English).
- **Time entry form**: Saving an entry with an empty or invalid start time showed an error page; the form now shows a message at the field and leaves the entry unchanged. The start and end fields were labelled with internal names ("time_entry.start_time"); they now read "Start" and "End".
- **Empty required fields**: Sending an absence request without a type, start or end date, the settings without pause minutes or without the API/MCP access level, or an absence quota without user, type or year showed an error page (a new quota without them could not be saved either). These forms now show a message at the field and keep the stored values.
- **Too large numbers in quotas and settings**: A very large quota year or number of pause minutes (e.g. 3000000000) showed an error page. The quota year must now be between 1970 and 2999 (as in the REST API), and each pause at most 1440 minutes (a day); other values show a message at the field.
- **Long names of absence and work location types**: A name longer than 80 characters, a key longer than 30 or an icon longer than 100 passed the form and then showed an error page; the form now shows a message at the field.
- **Titles of admin forms**: The pages for creating and editing quotas, absence types and work location types showed the internal key name (e.g. `admin_quota.create`) as heading and browser tab title instead of "Create quota".
- **Password mismatch message**: When the two password fields in the profile or the password reset did not match, the form showed the internal key name (`user.password_mismatch`, `password_reset.password_mismatch`) instead of "The passwords do not match".

## [1.4.0] - 2026-12-01

### Added
- **Personal time zone**: Every user can choose a time zone in their profile — "Default" (the organisation's, new setting `APP_TIMEZONE`, default `Europe/Berlin`; Docker: `TT_TIMEZONE`) or a zone from the list; admins can also set it in the user administration. Useful for teams across several countries; see "Time zones" under Fixed. The REST API reports the zone in `/me`, and admins can read and set a user's personal zone (`timeZone` in user views and `PATCH /users/{id}`); MCP results for another user name its zone.
- **Docker Compose setup**: `docker compose up -d` builds and starts the app (Apache + PHP 8.4), a worker that sends the notification mails and MariaDB 11.8. Database migrations run on every start, an `APP_SECRET` is generated on the first start if none is set, and the database, uploaded logo and favicon are kept in volumes. All settings are `TT_*` environment variables (port, public URL, SMTP, sender address, language, time zone, database password, trusted proxies); see "Quick start with Docker" in the README. CI now builds the stack and checks that the login page answers.
- **Trusted reverse proxies**: The new `TRUSTED_PROXIES` environment variable lists proxies whose `X-Forwarded-*` headers are trusted, so links and redirects use HTTPS behind a TLS-terminating proxy. Empty by default (no change for existing installations).
- **Screenshots in the README** and a social preview image (`docs/images/`).
- **AI assistants via MCP**: Time tracking can be controlled from AI assistants such as Claude — in claude.ai, the Claude apps on the phone or Claude Code — through a built-in MCP server at `/mcp`. Add the address shown on the API page as a custom connector, log in once and allow access (optionally read-only). The assistant can show the status and balance, start and stop the timer (also afterwards: "I forgot to stop, I left at 17:15"), add, change and delete time entries, set the work location, show the year report, request and cancel absences, show quotas and holidays; admins can additionally list users and approve or reject pending requests. The same rules as in the app apply, including edit locks for regular users. Connected apps are listed under Profile → API tokens and can be disconnected there (admins also on the user edit page). Clients without OAuth can use a personal API token as header.
- **Access outside the app in the settings**: Two new settings decide who may use the REST API and AI assistants (MCP): disabled, admins only or all users. The REST API stays available to all users after the update; MCP is disabled until an admin switches it on. While access is switched off, existing tokens and connected apps stop working but are kept.
- **Timer with earlier start or end**: The service behind the timer accepts an earlier start or end time (used by the AI assistant). Earlier times count as a change of recorded time, so regular users need the permission to change time entries. If entries were recorded while the timer was running (e.g. a meeting entered in advance), stopping it afterwards splits the timer around them, so no worked time is lost.

### Changed
- **Stopping the timer keeps entries recorded meanwhile**: If an entry was recorded inside the period of the running timer (e.g. a meeting entered in advance), stopping the timer — on the dashboard, via the REST API or the AI assistant — now splits the timer around it instead of counting that time twice. The REST API returns the former timer (its first part).

### Fixed
- **Time zones**: The web UI showed times in German time, but the AI assistant and the REST API used the server's time zone (often UTC), and "today", daily totals and day filters started at the server's midnight. Now one time zone applies everywhere: the organisation default `APP_TIMEZONE` (default `Europe/Berlin`; Docker: `TT_TIMEZONE`), or a personal one that each user can choose in their profile — "Default" or a zone from the list (admins can also set it in the user administration). Times are shown and entered in it, and the user's days start at its midnight; admins see another user's data in that user's zone. The database keeps storing UTC, so existing entries stay correct (this assumes PHP ran in UTC before, its default; with another `date.timezone` in `php.ini`, entries recorded with the timer, the REST API or the AI assistant were stored as local times and will appear shifted, while entries made in the entry form were already stored in UTC and are now shown correctly). REST API times now carry the local offset (e.g. `+01:00` instead of `+00:00`, the same point in time), `from`/`to` filters mean local days, and `/me` reports the time zone.
- **License detection**: The MIT license text was missing the phrase "to whom the Software is furnished", so GitHub showed the license as "Other". The wording is now the standard MIT text; the terms are unchanged.
- **README installation**: The clone instructions changed into a non-existent `time-tracking-app` directory, and the step to create the first admin account was missing.
- **Weekday names follow the language**: The absence overview always showed German weekday abbreviations (Mo, Di, …) and the year views (own and admin) always English ones (Mon, Tue, …). All three now use the selected language.

## [1.3.0] - 2026-11-05

### Added
- **REST API (`/api/v1`)**: Users, time entries, the timer, the year report, work locations, absence types, absence requests (incl. approval), quotas and holidays are available as a JSON API. Every user can create personal API tokens under Profile → API tokens (read-only or read/write, valid for 30/90/365 days or unlimited, shown only once, revocable at any time). A token has exactly the rights of its owner: regular users only reach their own data and keep the same edit locks as in the app; admins reach all data and can manage users, holidays, absence types and quotas and decide absence requests. All business rules of the app apply, including half days. Admins can see and revoke every user's tokens on the user edit page; tokens cannot be created while impersonating another user. Changing a password does not revoke tokens — revoke them explicitly if an account may be compromised.
- **API documentation**: A new "API" page in the sidebar explains tokens, permissions, formats, errors and half-day rules with curl examples, and links to Swagger UI (`/api/docs`) and the OpenAPI document (`/api/docs.json`). Both are only available after login.

### Fixed
- **Only one running timer**: Adding an entry without an end time on the day page while the timer was running created a second running entry that kept counting. This is now rejected with "A timer is already running".
- **Absence request form errors**: Rule violations (e.g. "end before start", overlapping requests) were shown as raw translation keys; they are now translated. The "quota not sufficient" message was always German and is now translated as well.

## [1.2.0] - 2026-11-05

### Added
- **Half days (switchable in the settings)**: A new "Allow half days" setting enables half days throughout the app. Holidays can be marked as half-day holidays (e.g. Christmas Eve, New Year's Eve), which halves the target working time for that day. Absence requests can be filed for half a day (single-day requests only; which half does not matter), and two half-day absences may share the same day (on a half-day holiday a single half-day absence already covers the rest of the day). Absences on half-day holidays are charged automatically with half a day. Quotas and default quotas accept half days (e.g. 27.5) and are capped at 366 days. Year views, the absence overview, the dashboard, the approval list and notification mails show half days ("½ day", "2,5"). When the setting is switched off again, the input fields disappear, but existing half days keep counting as half days so past balances do not change.
- **Work location on dashboard**: The work location for today can now be set directly from the dashboard. The top card shows the current location type (with icon) and a dropdown to change it — no need to navigate to the day view.

### Changed
- **Absence day counts in approvals and notification mails** now take the requester's personal holidays into account, consistent with the requester's own absence list.
- **Dependencies updated to Symfony 8.1**: Symfony packages are now pinned centrally via `extra.symfony.require` (`8.1.*`) and use `*` as their own constraint; `bump-after-update` is disabled so Composer no longer rewrites them to open `>=` ranges. All other packages were raised to their latest stable releases, including major updates of PHPUnit (13), Symfony UX Turbo / StimulusBundle (3) and phpdocumentor/reflection-docblock (6).
- **Turbo 8**: `@hotwired/turbo` was updated from 7.3.0 to 8.0.23 (fixes GHSA-qppm-g56g-fpvp). Logout and user-switch links opt out of Turbo 8's hover prefetching so that hovering them can no longer log the user out or switch the user; the work location CSV link is marked as a download.

### Removed
- **`symfony/apache-pack` removed**: The app runs behind nginx + php-fpm, so the Apache `public/.htaccess` was unused (nginx even served it as a plain file). If you host the app with Apache, add your own rewrite rules to `public/` again.

### Fixed
- **Symfony 8.1 and Doctrine ORM 3.7 deprecations removed**: The deprecated `framework.profiler.collect_serializer_data` option was dropped (the dev profiler is now enabled explicitly), and all `QueryBuilder::orderBy()`/`addOrderBy()` calls pass a `SortDirection` enum instead of `'ASC'`/`'DESC'` strings. `symfony/polyfill-php86`, which provides `SortDirection` on PHP < 8.6, is now a direct dependency.
- **Doctrine migration transactions disabled explicitly**: DDL migrations now opt out of transactions per migration class to avoid Doctrine's implicit-commit deprecation notice on MySQL/MariaDB.

## [1.1.3] - 2026-04-28

### Added
- **Complete English and German translations**: Added full `messages.en.yaml` and validator translations, moved UI labels, flash messages, templates, and notification emails to translation keys, and made the default locale configurable through `APP_DEFAULT_LOCALE`.
- **Absence quota overrun controls**: Absence types now define whether quota overruns are allowed, and individual user quotas can inherit or override that setting.
- **Time-entry overlap handling**: New and edited time entries are checked against existing entries and automatically adjusted to a free time range when possible.

### Changed
- **Runtime requirements clarified**: The documented PHP requirement is now `>=8.4`, Symfony package constraints were tightened, `ext-dom` is listed explicitly, and PHPUnit was updated.
- **Favicon support extended**: The shared head template now includes the SVG favicon variant with the existing cache-busting version.

### Fixed
- **CSRF protection for absence actions**: Cancelling, approving, and rejecting absence requests now validate CSRF tokens.
- **Quota enforcement on absence requests**: Requests that exceed a blocked quota are rejected with a clear form error before they are saved.
- **Absence request form errors**: Validation errors are now shown directly in the request form instead of only through flash messages.

## [1.1.2] - 2026-04-28

### Fixed
- **Delta hours capped to today**: Soll hours in the yearly overview (monthly totals, individual day rows) and on the dashboard (week/month) are now only counted up to and including today. Previously, future workdays were included in the Soll, making the delta appear as a deficit even though those days haven't happened yet.

## [1.1.1] - 2026-04-28

### Added
- **Work location CSV export**: Users can download a CSV file at `/time-tracking/{year}/work-locations.csv` listing the number of booked working days per location for the year (useful for tax returns). A download button appears in the yearly overview next to the year selector.

## [1.1.0] - 2026-04-28

### Added
- **Work location tracking**: The work location (e.g. office, home office, business trip) can be recorded per working day
  - Location types are admin-configurable (`/admin/work-location-types`) with name, key, optional FontAwesome icon, and a default flag
  - Three types are created by default: Office (default), Home Office, Business Trip
  - The work location is shown as a dropdown on the day view (`/time-tracking/day/{date}`) and can be set or changed there at any time
  - In the yearly overview (`/time-tracking/{year}`) and the admin year view, the location appears as a badge in the day row — only for days with booked working time; the default type is shown as a fallback when no explicit record exists
- GitHub Actions CI workflow: runs PHPUnit tests against a MariaDB 11.8 service container on push/PR to `main`

### Changed
- `.env.dev` removed from repository and added to `.gitignore`

## [1.0.0] - 2026-03-18

### Added
- Initial release
- Time tracking
- Absence management
- Approval workflows
