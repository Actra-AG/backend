# Upgrade Guide

Changes of `actra/backend`, newest first. ⚠️ marks breaking changes. Older versions: [v1](docs/upgrade/v1.md).

## v9.1.0 (2026-12-28)

### ⚠️ Requires `actra/yuf` `~13.1.0`

Run `composer update actra/yuf actra/backend` and follow the `UPGRADE.md` of yuf (v13.1.0). The backend itself does not
change; check your own code:

- Generated XML (also SVG, XHTML, RSS, Atom) now has a `Content-Security-Policy` that blocks styles, stylesheets, images
  and scripts in it.
- `HttpResponse::createResponseFromString()` refuses `htm` and `shtml`, like `html`.
- Files shown in the browser (e.g. PDFs) can now have a file name: `individualFileName:` for files, `inlineFileName:`
  for generated content.

## v9.0.1 (2026-12-27)

- Shared login: a refused step without the browser cookie of the shared login (bots that drop cookies) goes to
  `error_log()` only and no longer counts towards the message of `SharedLoginSettings::$refusedStepAlarm`. No changes
  in the project needed.

## v9.0.0 (2026-12-23)

### ⚠️ Requires PHP 8.6 and `actra/yuf` `~13.0.0`

Follow the `UPGRADE.md` of yuf (v13.0.0). Projects that skip versions also read the yuf notes of every version in
between.

- Switch the web server, the scheduled tasks that call PHP by path, CI and DDEV to PHP 8.6 before the update.
- A content file on the backend route (`app/view/backend/html/`) without view class is now a 404: add a view based on
  `BackendView`.
- Add `#[Override]` above `protected const int MAX_ALLOWED_PATH_VARS` of your views (reported by PHPStan).

## v8.7.2 (2026-12-23)

- Fix for MariaDB 10.11: setting, changing or removing the own password in the profile and changing the own email
  address on the user page no longer end with an error (1175, safe update mode). The password change is now saved
  completely or not at all. No changes in the project needed.

## v8.7.1 (2026-12-20)

- Requires `actra/yuf` `~12.6.0` (`composer update actra/yuf`, see its `UPGRADE.md`). No changes in the project needed.

## v8.7.0 (2026-12-20)

- New audit action `AuditActionEnum::CONTENT_DELETED` ("Content deleted") with the details
  `AuditDetailEnum::CONTENT_TYPE`, `CONTENT_ID` and `CONTENT_TITLE`: projects log deleted content of their own (news,
  media files, ...) in the audit log of the backend, e.g. in the view that deletes it:

  ```php
  $this->backendContext->auditLog->log(
      action: AuditActionEnum::CONTENT_DELETED,
      target: null,
      details: [
          AuditDetailEnum::CONTENT_TYPE->value => 'News',
          AuditDetailEnum::CONTENT_ID->value => (string) $id,
          AuditDetailEnum::CONTENT_TITLE->value => $title,
      ],
  );
  ```

  These entries have no target user, so a user with a restricted user scope does not see them. The title stays in
  the audit log until its retention ends: do not log sensitive text as title. Every detail value of the audit log is
  now cut to `AuditEntry::MAX_DETAIL_LENGTH` (1000) characters, invalid UTF-8 is replaced. New texts in
  `LogMessages`: `$auditContentDeleted`, `$auditDetailContentType`, `$auditDetailContentId`, `$auditDetailContentTitle`.
  No changes in the project needed.

## v8.6.0 (2026-12-18)

- ⚠️ `ActraBackendSettings::$impersonationFallbackPath` is renamed to `$noBackendPagePath`: it now also applies to a
  logged-in user without a page in the backend after the login without requested page and on the backend path
  itself (before: `UnauthorizedException`, error page). The user scope of the user now also applies when the first
  page is chosen. `ActraBackend::create()` refuses a `noBackendPagePath` into the backend (it would redirect back
  endlessly). Projects that set it rename the argument:

  ```php
  // before
  new ActraBackendSettings(/* ... */, impersonationFallbackPath: '/de/members.html');
  // after
  new ActraBackendSettings(/* ... */, noBackendPagePath: '/de/members.html');
  ```

- New `MyAuthUser::getFirstPage()`: the first page of the navigation for the user, or `$noBackendPagePath`.
- Since v8.5.0, users who manage users can also impersonate members who only use the website: give that right only to
  people who need it. Pages that show `ActraBackend::getCancelSessionChangeHref()` answer with `Cache-Control:
  private, no-store` ([docs/users.md](docs/users.md)).

## v8.5.0 (2026-12-18)

- "Impersonate user" of a user without a page in the backend (e.g. a member of the website) no longer throws a
  `LogicException`: it redirects to the new `ActraBackendSettings::$impersonationFallbackPath` (default `/`). Pages
  outside the backend show the link to end the impersonation with the new
  `ActraBackend::getCancelSessionChangeHref()` ([docs/users.md](docs/users.md)). No changes in the project needed.

## v8.4.1 (2026-12-17)

- Requires `actra/yuf` `~12.5.0` (`composer update actra/yuf`, see its `UPGRADE.md`). No changes in the project needed.

## v8.4.0 (2026-12-14)

- IP whitelist email: the list of addresses follows after a blank line and the new label
  `EmailMessages::$ipWhitelistNowReads` ("It now reads:"), one address per line. `$ipWhitelistChangedIntro` ends
  after the request IP and no longer has the placeholder `[ipWhitelist]`: projects that override it with `with()`
  remove the placeholder and the label text from their override.

## v8.3.1 (2026-12-13)

- Requires `actra/yuf` `~12.4.0` (v8.3.0 still required `~12.3.0` and could not be installed with yuf 12.4).

## v8.3.0 (2026-12-13)

- Security notice emails: the API key email no longer claims that a previous key stops working (keys stay valid since
  v8.0.0), and the closing sentence (`EmailMessages::$securityNoticeContact`) now reads "If you made this change,
  there is nothing else to do. Otherwise, please contact the administration immediately." in all languages. Projects that want another text override it with `with()`.
- New `db/updates/0.8.7-missing-tables.sql` for databases of the old framework or of backends before 0.6.0
  ([README.md](README.md#3-database-setup)).
- Docs: the confirmation dialogs need `connect-src 'self'` in the CSP
  ([docs/views.md](docs/views.md)); without it they open the confirmation page instead.

## v8.2.0 (2026-12-13)

- Requires `actra/yuf` `~12.3.0` (`composer update actra/yuf`, see its `UPGRADE.md`).
- `ActraBackend::fromApp()` also takes yuf's `CliApp` (any `AppServiceProvider`), so the cron jobs of the project
  (`purgeLogs()`, `sendQueuedNotifications()`) create the backend like `public/index.php`. Move the `fromApp()` call of
  `public/index.php` into a factory of the project and add the cron jobs ([README.md](README.md#cron-jobs)).

## v8.1.1 (2026-12-12)

- `db/updates/7.0.0.sql` no longer fails on `auth_tokens` rows whose client data is not JSON (e.g. `''`, written by
  old versions); it leaves them unchanged. No migration needed. Projects that have not run 7.0.0.sql yet use the fixed
  script; projects where it stopped at the first `UPDATE auth_tokens` run it again from that statement.
- The token log (page `tokens`) shows such client data as stored instead of failing.

## v8.1.0 (2026-12-12)

### Requires `actra/yuf` `~12.2.0`

Run `composer update actra/yuf` and follow yuf's `UPGRADE.md` (v12.2.0). `App::getSmtpMailer()` now returns one mailer
per `App`, so `ActraBackend::fromApp()` and the project share it.

### ⚠️ One `ActraBackend` per mailer; the log of sent emails holds every mail of the project

A second `ActraBackend` with the same mailer (two calls of `create()` or `fromApp()`) now throws a `LogicException`:
it would log every mail twice, without masking its own login codes. Create the backend once per request.

With `fromApp()` the log of sent emails (`sent_emails`, page "Sent emails") holds sender, recipients and subject of
every mail of the project (contact forms, orders, newsletters), for 90 days, visible to every user with the right
`view_sent_emails`. Name it in the privacy policy and grant the right sparingly
([docs/users.md](docs/users.md#log-of-sent-emails)).

## v8.0.1 (2026-12-12)

Documentation only: a note in v8.0.0 for projects with their own bearer check.

## v8.0.0 (2026-12-12)

### ⚠️ Several API keys per user, each with a name and its own rights

Run [db/updates/8.0.0.sql](db/updates/8.0.0.sql) before deploying: `auth_api_keys` gets the columns `id` (new primary
key) and `name`, and the new table `auth_api_key_rights` holds the rights of each key. Existing keys keep working
unchanged (same bearer token, expiry and last use), get the name "API key" and exactly the rights their user has today.

A user can now have up to 10 keys; generating one no longer replaces the others. A key gets only the rights ticked on
its confirmation page (a subset of the user's), and a request with it has only those the user still has
(`ActraBackend::authenticateBearerOrThrow()`). A project that checks bearer tokens itself (e.g. its own copy in a REST
view) must call `authenticateBearerOrThrow()` instead: an own check ignores the rights of the key, the expiry, the
limit per client IP and the audit log, and PHPStan does not find it. Changed API:

- `DbAuthApiKeyRepository`: `createForUserId()` → `create(userId:, name:, rightNames:, expiresAt:)`;
  `selectByUserId()` returns a `DbAuthApiKeyCollection`; new `findOfUser()`, `countByUserId()`, `delete()`.
- `DbAuthApiKey`: new `id`, `name` and `rightNames`; `describe()` returns only expiry and last use (no `*** (…)`).
- `BackendPaths::userRemoveApiKey(id:, publicId:)` and `profileRemoveApiKey(publicId:)`: one key per remove page.
- Texts in `CommonMessages`: `apiKeyLabel` is plural, `removeApiKeyConfirm` has a `[name]` placeholder, new
  `apiKeyNameLabel`, `apiKeyNameRequired`, `apiKeyRightsLabel`, `apiKeyRightsRequired`, `apiKeyRights`,
  `apiKeyLimitReached`; projects that override these texts adapt them.
- HTML of the user and profile pages: the keys are a list (`<ul>` in the `dd` of the API keys) with a remove link per
  key.

### Requires `actra/yuf` `~12.1.1`

Run `composer update actra/yuf` and follow yuf's `UPGRADE.md` (v12.1.0, v12.1.1): the new optional `.env.php` key
`csp` (`enforce` by default; `off` only with `'debug' => true`, else `Core` stops). No migration needed otherwise.

### Send limits of login codes and reset links per client IP address and per day

Login codes and password reset links are now also limited per user and client IP address (IPv6 per /64), before the
limit per user is counted: by default 3 per 15 minutes and 10 per day (`TokenSendLimit::$clientLimits`). Above it
nothing is sent and the answer stays the same; a stranger can no longer use up the codes of a user alone. Counted
with the rate limiter of `loginRateLimit:` (no such limit without it). No migration needed; to change or turn it off:
`new TokenSendLimit(clientLimits: [])` ([docs/users.md](docs/users.md#send-limit-of-login-codes-and-reset-links)).

A user also gets at most 30 tokens of each type within 24 hours (`TokenSendLimit::$maxTokensPerDay`), besides the 5
per 15 minutes: requests from many addresses can no longer flood a user with mails. Above it, the user gets no new code
until the oldest of the day is 24 hours old; raise it with `new TokenSendLimit(maxTokensPerDay: …)`. So that others
cannot block the codes of a user this way, requests from an address (IPv6 per /64) of a successful login of the user
within 90 days skip both per-user limits, the per-client limits still apply (`TokenSendLimit::$knownClientDays`, from
`auth_logins`; `null` turns it off).

## v7.0.0 (2026-12-10)

### ⚠️ Requires `actra/yuf` `~12.0.1`

Migrate the project's own code with yuf's `UPGRADE.md` (v12.0.0) first (v12.0.1 masks the login hand-over
parameters in logs); it changes, among others, the session cookie name (users log in once again), routes and the
login lock-out. For the backend:

- **Database:** run `db/updates/7.0.0.sql` once (new column `auth_users.last_wrong_login_attempt`; the logs keep a short
  hash of the session ID instead of the ID, the update hashes the existing rows). A user locked out by
  wrong passwords is unlocked again after 15 minutes; a successful password check resets the counter.
- **Login required on the whole backend route:** `configure()` and `createRoutes()` set yuf's `requiresLogin`; only
  the login, password reset and hand-over pages of the backend (`ActraBackend::PUBLIC_FILE_TITLES`) are public.
  Project views of the backend route that need no login go into the new `publicFileTitles:` of `configure()` or
  `createRoutes()`.
- **Login targets:** `createRemoteLoginTarget(url:, rateLimiter:)` and `createSharedLoginTarget(rateLimiter:)` take
  the rate limiter of the redirects to the login host (`$app->getRateLimiter()`, `null` = no limit):
  `grep -rn "createRemoteLoginTarget\|createSharedLoginTarget" public/ app/`.
- **User scope:** an actor restricted by a `UserScope` can no longer change, invite, impersonate or delete a user of
  its scope who has a group outside `filterGroups()` or a right the actor lacks, nor create or remove that user's API
  key (404, no actions on the user page). The same holds for a user who manages users without being restricted by the
  scope (`UserScope::restrictsActor()`). It can give only groups whose rights it has itself
  (`UserScopeGuard::assignableGroups()`). Views of the project that change a user given by the request use the new
  `BackendViewContext::requireManageableUser()` instead of `requireUserInScope()`.
- **Security notices:** a user gets an email (new texts in `EmailMessages`) when an API key is created for them or
  their IP whitelist changes, by themselves or by a manager. Projects with own `EmailMessages` texts add the new ones
  (`apiKeyCreated*`, `ipWhitelistChanged*`, `ipWhitelistEmpty`, `securityNoticeContact`) for every language.
- **Login codes:** a requested login code or password reset link no longer ends the open login code of another
  session; a reset link is still valid only as the newest link of its user. No migration needed.
- **One-click links** (language switch, impersonation): they carry a token for their path instead of the CSRF token
  of the session. Project views based on `BackendView` pass the path to `hasValidCsrfLinkToken(path:)`.
- **Audit log:** new table `auth_audit_log` (in `db/updates/7.0.0.sql`) and page `auditLog` (right `manage_users`, under
  "Users"; a restricted actor sees the entries about the users of its scope). It records created, changed (email,
  active, groups, IP whitelist) and deleted users, impersonations, created and removed API keys and failed API logins
  (once per hour per IP address, IPv6 per /64, and user), with actor, impersonating user and IP address; a restricted
  actor sees actors outside its scope without name and address, and cannot search for them. `auditLog` is a new reserved
  page name on the backend route. `UserController` takes `auditLog:`; project code that writes such actions itself calls
  `$backendContext->auditLog->log()`.
- **API keys:** keys created before v1.11.0 no longer work; `db/updates/7.0.0.sql` deletes them and the column
  `auth_api_keys.salt`. Before the update, list their users (`SELECT user_id FROM auth_api_keys WHERE salt<>''`) and
  ask them to create a new key. API requests are limited per client IP address before the key is checked (new
  `ActraBackendSettings::$apiClientLimits`, default 600 per minute, with the rate limiter of `loginRateLimit`).
  Keys get an optional expiry (new `ActraBackendSettings::$apiKeyValidDays`; a "valid until" field on the
  confirmation page) and their last use (columns `expires_at`, `last_used_at`). The "Generate" links of `user.html`
  and `profile.html` open the confirmation page directly (no `data-action` dialog): projects with their own copies of
  these templates do the same. `DbAuthApiKeyRepository::createForUserId()` takes `expiresAt:`.
- **Log retention:** new `ActraBackend::purgeLogs()` deletes login attempts, tokens, sessions without action, sent
  emails, notification recipients (90 days each) and audit log entries (365 days) older than
  `ActraBackendSettings::$logRetention`. Add a
  daily cron job of the project that calls `$actraBackend->purgeLogs()`. The update adds indexes for it.
- **Notifications:** the page `notificationSend` queues the recipients (`auth_user_notification_recipients.sent_at`
  `NULL` until sent) instead of sending in the request. Add a cron job (e.g. every 5 minutes) that calls
  `$actraBackend->sendQueuedNotifications()`; without it, no notification is sent. It sends to the current address
  of active users. A failing mail ends the run and is tried again after 1, 2, 4 and 8 hours (five tries in all).
  Texts `sendInfo` and `sentSuccess` of `NotificationMessages` changed, `notSentYet` is new.
- **Deleting users:** a user who sent or received notifications can be deleted again (the foreign keys refused it).
  The notification history keeps such entries without the user (`sent_by_user_id` and `user_id` become `NULL`,
  changed by `db/updates/7.0.0.sql`); queued mails to the user are dropped. `DbAuthUserNotification::$sentById` is
  `?int`.
- **Confirmation pages:** `ConfirmationView` has the new hooks `createFields()` and `validateFields()`.
- **Removed:** `DbAuthApiKeyRepository::createKeyHash()`; `DbAuthApiKey::$key` is a `SecretTokenHash` only.
  `CommonMessages::$generateApiKeyConfirmLabel` and the replacements `generateApiKeyConfirm` and
  `generateApiKeyConfirmLabel` of `user.html` and `profile.html`.
  `DbAuthUserRepository::releaseWrongPasswordAttempt()`; use `resetWrongPasswordAttempts()`.
  `registerWrongPasswordAttempt()` takes `lockedBefore:` and `attemptTime:`.

## v6.1.1 (2026-12-07)

### Supports `actra/yuf` `~11.0.0`

The constraint is now `~10.0.0 || ~11.0.0`. The backend uses no spam protection, so the breaking change of yuf
v11.0.0 (`SpamBlocklist`, yuf's `UPGRADE.md`) does not affect it. Projects that use `SpamProtection` or `SpamCheck`
themselves migrate as described there before updating. No migration needed otherwise.

## v6.1.0 (2026-12-07)

### New: `ActraBackend::fromApp()`

Creates the backend with the services of yuf's `App`: languages, logger, the database of `withRepositories()`
(`dbName:`, default `main`), the SMTP mailer (`App::getSmtpMailer()`) and, with `loginRateLimit: null` in the
settings, a login rate limit with `App::getRateLimiter()` that fails closed. The front controller passes only the
settings, the path and the sender ([README](README.md#with-app)). No migration needed: `create()` stays for other
services.

## v6.0.0 (2026-12-07)

### ⚠️ Requires `actra/yuf` `~10.0.0`: path variables as class constant

`BackendView` no longer takes `maxAllowedPathVars:`. A view that takes path variables sets
`protected const int MAX_ALLOWED_PATH_VARS = 1;` instead (yuf's `UPGRADE.md`, v10.0.0). Find the calls:
`grep -rn "maxAllowedPathVars" app/`. A constructor that only passed the context on can be removed.

### Views without constructor arguments

With yuf 10, views read the services of the project with `$this->repositories()` and `$this->projectContext()`
(`App::withRepositories()`, `App::withProjectContext()`); the `create` closure of `configure()` is then no longer
needed ([docs/views.md](docs/views.md#project-services)). No migration needed: `create` still works.

## v5.14.3 (2026-12-07)

### Requires `actra/yuf` `~9.5.0`: `App::getRepositories()`

Projects can pass the connection of yuf's `Repositories` to the backend:
`connectDb: static fn(): FrameworkDb => $app->getRepositories()->db(name: 'main')`. No migration needed.

## v5.14.2 (2026-12-07)

### Requires `actra/yuf` `~9.4.0`: `Repositories` for the views

Projects can use yuf v9.4.0: `App::withRepositories()` opens the databases of `.env.php` (`db.<name>.*`), views read
them with `BaseView::repositories()`. No migration needed.

## v5.14.1 (2026-12-06)

### After the login, the backend itself leads to the first allowed page

A return path to the backend itself (`ActraBackend::$path`, e.g. `/`, also with a query string) or to its default page
(`defaultFileTitle`) leads to the first navigation item the user may see, like a login without return path. Before, a
user without the rights of the default page got "Unauthorized" (e.g. a user of a group with one page only who opened
the root URL). No migration needed.

## v5.14.0 (2026-12-05)

### ⚠️ Requires `actra/yuf` `~9.3.0`

Migrate along yuf's `UPGRADE.md`, v9.3.0: the allowlist of `HtmlSanitizer` refuses `base`, `meta`, `srcdoc`,
`http-equiv` and `archive` (`InvalidArgumentException`). The backend itself does not use `HtmlSanitizer`.

## v5.13.1 (2026-12-05)

### Requires `actra/yuf` `~9.2.0`: `HtmlSanitizer` with `srcset` and `allowedUrlPrefixes:`

Projects can use yuf v9.2.0: `HtmlSanitizer` accepts `srcset` and the new argument `allowedUrlPrefixes:`. No migration
needed.

## v5.13.0 (2026-11-30)

### ⚠️ Requires `actra/yuf` `~9.1.0`

Migrate along yuf's `UPGRADE.md`, v9.0.0 and v9.1.0: `SessionSettings` has `sameSiteMode:` (`SameSiteModeEnum`)
instead of `isSameSiteStrict:`; form posts from other sites are refused (routes that receive them need
`acceptsCrossSitePost: true`). The backend itself has no such routes.

### ⚠️ The backend route is guarded

`configure()` and `createRoutes()` add the backend route with `requiresStrictContext: true`: a link from another site
gets yuf's "Continue" page; only the hand-over page of the shared login (`loginShared`) is reached directly. A session
with `SameSiteModeEnum::LAX` is a configuration error (`LogicException` on every request): use
`LAX_WITH_STRICT_COMPANION` (recommended) or `STRICT`. Optional: `continue.html` in the error docs of the project
(frontend review).

### Shared login: refused steps only alarm when repeated

A refused step of the shared login (link or mail scanners, double clicks, back button) goes to `error_log()` only, no
longer to the logger. A client IP with 10 refused steps within 1 hour writes one message to the logger, once per hour,
counted with the `RateLimiter` of `loginRateLimit:` (no alarm without it). New optional
`SharedLoginSettings::$refusedStepAlarm` (yuf `RateLimit`) changes the limit. No migration needed.

## v5.12.1 (2026-11-26)

### `UserScope`: groups outside the scope are not shown

A user restricted by a `UserScope` no longer sees the names of groups outside `filterGroups()` on the user page and in
the "Groups" column of the user list (not sortable for such a user). The user query has the new column
`right_group_ids`. No migration needed.

## v5.12.0 (2026-11-26)

### ⚠️ Requires `actra/yuf` `~8.22.0`

Migrate along yuf's `UPGRADE.md`, v8.21.0 and v8.22.0: `DbSettings` has the required `timeZone:`
(`$environmentSettings->timeZone`, `null` keeps the zone of the database server), `allowedDomains` is a
`HostPatterns`, `RequestHandler` takes `hostPolicy:`.

### API keys without IP whitelist (opt-in)

New `ActraBackendSettings::$apiKeyIpPolicy` (`ApiKeyIpPolicyEnum`), default `WHITELIST_REQUIRED`: no migration
needed. `WHITELIST_OPTIONAL` lets API keys work without IP whitelist of their user
([docs/users.md](docs/users.md#api-key-authentication)). New text `CommonMessages::$apiKeyWithoutIpWhitelistInfo`.
New `IpWhitelistField::createFieldInfo()`.

### Page notices

New `PageNoticeProvider` (`ActraBackendSettings::$pageNoticeProvider`, default none) and
`BackendView::addPageNotice()`: notices above the content of every page after login, also on `ConfirmationView`
pages ([docs/views.md](docs/views.md#page-notices)). Projects that override `execute()` to inject a notice switch to
the provider. Projects with an own copy of `default.html` add the `pageNotices` loop at the start of `<main>`.

### ⚠️ `ActraBackendSettings`: required `footerLinks:`

Further links of the page footer (imprint, privacy policy) in the language of the request, after the link to the
website ([docs/views.md](docs/views.md#footer-links)). Pass `null` for none:

```php
// Before
new ActraBackendSettings(/* … */, sharedLogin: null, /* … */);
// After
new ActraBackendSettings(/* … */, sharedLogin: null, footerLinks: null, /* … */);
```

### ⚠️ `ActraBackendSettings`: required `userScope:`

Restricts the built-in user management to the users an actor may manage (multi-tenant projects,
[docs/users.md](docs/users.md#restricting-user-management-multi-tenant)). Pass `null` to keep managing all users:

```php
// Before
new ActraBackendSettings(/* … */, footerLinks: null, /* … */);
// After
new ActraBackendSettings(/* … */, footerLinks: null, userScope: null, /* … */);
```

- ⚠️ `DbAuthUserRepository::countActiveWithRight()` takes the required `userScopeGuard:`
  (`$backendContext->userScopeGuard`).
- ⚠️ `BackendViewContext` and `UserController` take the required `userScopeGuard:` (created by
  `ActraBackend::createContext()`; only test doubles construct them).
- Project views that load a user given by the request switch from `repositories->users()->selectById()` to
  `$backendContext->requireUserInScope(userId:)`.
- Adding a user runs in a transaction now.

### ⚠️ `backendName:` and `frontendHref:` are text

The backend escapes them. Remove your own HTML encoding (otherwise `&amp;` is shown); HTML in `backendName:` is shown
as text. `frontendHref:` must be an http(s) URL or a path starting with `/`, otherwise `ActraBackendSettings` throws an
`InvalidArgumentException`. The template replacement `backendTitle` is removed: projects with own copies of
`default.html` or `authentication.html` use `backendName` in `<title>`, and take over the new footer markup.

## v5.11.2 (2026-11-25)

### Requires `actra/yuf` `~8.20.0`: directories are created race-safe

yuf v8.20.0 creates directories (template cache, file cache, rate limits, uploads, logs, sessions) race-safe: parallel
requests no longer end in a `PhpException` "mkdir(): File exists". No migration needed.

## v5.11.1 (2026-11-18)

### Lists of IP addresses and groups: the comma stays at the end of a wrapped line

The comma between the items of `.user-group-list` (user page: IP whitelist, user groups) is now set after each item
(`li:not(:last-child)::after`) instead of before the next one, so a wrapped line no longer starts with ", ". Projects
with an own copy of `blocks/_details.css` can take over the rule. No other changes.

## v5.11.0 (2026-11-09)

### ⚠️ Requires `actra/yuf` `~8.19.0`: wrong login codes are limited per IP address and logged

Every entered login code (`BackendLogin::logInWithCode()`, `LoginTokenForm`) is counted per client IP address with the
`codeLimits:` of yuf's `LoginRateLimit` (default 30 per hour), before the code is checked. Above the limit the code is
not checked and the form shows `AuthMessages::$tooManyAttempts`. Wrong codes are logged on the page "Visits" (yuf's
`AuthResultEnum::ERROR_WRONG_CODE`). This is on by default with a `loginRateLimit:`. To change the limit, pass
`codeLimits: [new RateLimit(maxHits: …, windowSeconds: …)]` to the `LoginRateLimit`. Projects that use
`logInWithCode()` themselves handle the new case ⚠️ `LoginCodeResultEnum::RATE_LIMITED` (in an exhaustive `match`).
Migrate your own code along yuf's `UPGRADE.md`, v8.19.0: the new `AuthResultEnum::ERROR_WRONG_CODE` breaks exhaustive
`match` expressions on it.

### Login by code only: `ActraBackendSettings::$passwordLogin`

No migration needed: the default `true` keeps the login as before. `passwordLogin: false` turns the passwords off,
every user logs in with the login code by email ([docs/users.md](docs/users.md#login-by-code-only)):

- The password pages answer 404 on the backend path, for GET and for a sent form, also a project view with one of
  these names (`BackendPaths::PASSWORD_FILE_TITLES`): `loginPassword`, `loginPasswordToken`, `passwordForgotten`,
  `passwordForgottenRes`, `passwordReset`, `passwordResetRes`, `profileChangePassword`, `profileCreatePassword`,
  `profileRemovePassword`. The profile hides its password section.
- Stored passwords and the counter of wrong passwords (`wrong_login_attempts`) are ignored, not deleted:
  `BackendLogin::requestCode()` sends the code to a user with a password (no `ERROR_NO_PASSWORD`), a user at the limit
  of wrong passwords is not locked out, and `requestCodeWithPassword()` (also yuf's `passwordLogin()` and
  `verifyPassword()` of the backend's authenticator) verifies no password: `CREDENTIALS_INVALID`, logged as
  `ERROR_NO_PASSWORD_LOGIN_ACTIVE`, no exception. To remove them:
  `UPDATE auth_users SET password_salt = NULL, password_hash = NULL, wrong_login_attempts = 0;`
- A project with its own login page calls only `requestCode()` and `logInWithCode()`: search its code for
  `requestCodeWithPassword`, `LoginPasswordForm`, `PasswordForgottenForm`, `PasswordResetForm` and links to the pages
  above (`BackendPaths::loginPassword()`, `passwordForgotten()`, …) and remove them.
- The login code mail uses `EmailMessages::$loginTokenIntroPasswordLogin` (it mentions no password) instead of
  `$loginTokenIntroPasswordless`.

`MyAuthUser` has a new optional constructor argument `passwordLogin:` (default `true`), set by the backend's
authenticator.

### Default subject of the welcome email

`UserMessages::$inviteDefaultSubject` mentions no password: "Access to the protected area", "Zugang zum geschützten
Bereich", "Accès à l’espace protégé", "Accesso all’area protetta". Projects that want the former text set it with
`messages:` ([docs/languages.md](docs/languages.md#texts)).

## v5.10.0 (2026-11-08)

### ⚠️ Requires `actra/yuf` `~8.18.0`

The backend's API is unchanged. yuf v8.18.0 adds `TemplateCache::remove()` and `TemplateEngine::removeCompiled()`;
projects with their own `TemplateCache` implementation add `remove()` (yuf's `UPGRADE.md`, v8.18.0).

## v5.9.2 (2026-11-08)

No migration needed. Documentation only: the examples in `README.md`, `docs/login.md` and `docs/testing.md` pass the
arguments that yuf v8.16.0 requires (`clock:`, `queryLog:` of `FrameworkDb`). The examples in older entries below
show the yuf versions of their release.

## v5.9.1 (2026-11-08)

No migration needed. Documentation only.

## v5.9.0 (2026-11-08)

### ⚠️ Requires `actra/yuf` `~8.17.0`

The backend passes no new arguments and its API is unchanged. Projects migrate their own code along yuf's
`UPGRADE.md`: v8.16.0 makes the `Clock` a required argument (`clock: new SystemClock()` for `FileCache`,
`FileLogger`, `RateLimiter`, `LoginHandOver`, `SharedLogin`, the mailers, …, and `queryLog: new DbQueryLogList(clock:
…)` for `FrameworkDb`); `App` and `Core` are unchanged. v8.17.0 adds `HtmlSanitizer::isAllowedUrl()`. Development
tooling: `actra/coding-standard` ^2.4.

## v5.8.0 (2026-11-08)

### ⚠️ Requires `actra/yuf` `~8.15.0`

With the shared login, a site checks at the login host at every GET without login of its login page
(`checkSharedLogin()`) and of a page that needs a login (`createSharedLoginTarget()`), no longer once per browser
session; only the login page that returns from a check (`loginChecked=1`) shows its form without a check. yuf removes
`SharedLogin::CHECKED_COOKIE_NAME` and `CHECKED_LIFETIME_IN_SECONDS` (yuf's `UPGRADE.md`, v8.15.0); the backend used
neither, projects that did remove them.

## v5.7.0 (2026-11-08)

### ⚠️ `ActraBackendSettings`: `frontendName:` removed

The text of the link to the website (`frontendHref:`) follows the language of the request:
`LayoutMessages::$frontendLink` ("Go to website", "Zur Website", "Vers le site web", "Al sito web"). It is text, no
longer HTML. Another text per language: `messages:` ([docs/languages.md](docs/languages.md#texts)).

Before: `new ActraBackendSettings(…, frontendHref: 'https://example.com', frontendName: 'Zur Website', …)`.
After: `new ActraBackendSettings(…, frontendHref: 'https://example.com', …)`.

### ⚠️ `MailerSettings`: `signature:` removed

The signature of the emails follows the language of the email: `EmailMessages::$signature`, by default the sender name
(`[senderName]`), below the closing greeting `CommonMessages::$closingGreeting` ("Freundliche Grüsse", …), which the
emails had before already. Another signature (several lines, per language): `messages:`
([docs/languages.md](docs/languages.md#texts)); leave out the closing greeting, it would appear twice.

Before: `new MailerSettings(…, senderName: 'Example', signature: "Freundliche Grüsse\nExample", mailer: …)`.
After: `new MailerSettings(…, senderName: 'Example', mailer: …)`.

### ⚠️ `BackendLogin::findHandOverUrl()` is private

Login pages of the project on a login host of the one-way hand-over call `redirectAfterLogin(myAuthUser:,
loginRequestId:, returnPath:)` after the code form; it continues to the site without being blocked by the CSP (below).

### ⚠️ Own templates: refresh in `authentication.html`

The hand-over page `loginShared` continues to another host with `<meta http-equiv="refresh">` (replacement
`refreshUrl`). A project with own page templates (`ActraBackend::create(templateDirectory:)`) adds it to the head of its
`authentication.html`, as in `src/view/backend/templates/authentication.html`; without it the visitor continues with
the link of the page ([docs/login.md](docs/login.md#forms-and-csp)).

### Fixed: the push of the shared login after the code form

Browsers apply yuf's CSP `form-action 'self'` to all redirects after a form, so the redirect from the code form to the
login host was blocked and the login stayed on the site. After a login form (POST), `redirectAfterLogin()` now
redirects to the hand-over page of the own host, which continues to the login host with a refresh (new texts
`AuthMessages::$loginContinueHeading`, `$loginContinueStatus`, `$loginContinueLink`). The same for the one-way
hand-over of a login host to a site. Projects need no CSP change; login pages of the project that call
`redirectAfterLogin()` need no change. Pages with the template `authentication` no longer need a page of the backend
navigation for a logged-in user (before: `UnauthorizedException`), so users with rights of the project only continue
as well.

## v5.6.0 (2026-11-08)

### ⚠️ Requires `actra/yuf` `~8.14.1`

yuf v8.14.1 adds the shared login (`SharedLogin`), the view test helpers (`ViewTestClient`) and the French and Italian
texts of forms, tables and login results (yuf's `UPGRADE.md`). The backend needs no further change for it.

### ⚠️ `ActraBackend::create()`: `connectDb:` replaces `dbSettings:`

The backend uses the database connection of the project (one per request), opened on first use:

Before: `ActraBackend::create(…, dbSettings: $dbSettings, …)`.
After: `ActraBackend::create(…, connectDb: $connectDb, …)` with a closure that returns the project's `FrameworkDb`
(e.g. `static function () use (&$db, $dbSettings): FrameworkDb { return $db ??= new FrameworkDb(connectionParameters:
DbConnectionParameters::forMysql(dbSettings: $dbSettings)); }`, [README.md](README.md#with-app)).

The class `actra\backend\libs\db\DB` and `ActraBackend::$dbSettings` are removed: use yuf's `FrameworkDb`
(`BackendRepositories::fromDb(db:)` and the repositories take a `FrameworkDb`, [docs/testing.md](docs/testing.md)).

### ⚠️ `ActraBackendSettings`: required `sharedLogin:`

The login shared by several hosts of the server
([docs/login.md](docs/login.md#shared-login-the-visitor-stays-on-the-site)). Pass `null` to keep the login on the host:

Before: `new ActraBackendSettings(…, loginHandOver: null, …)`.
After: `new ActraBackendSettings(…, loginHandOver: null, sharedLogin: null, …)`.

### ⚠️ French and Italian texts

Languages `fr` and `it` get French and Italian texts (formal address, Swiss usage) instead of English:
`BackendMessages::french()`, `italian()`, chosen by `forLanguageCode()` ([docs/languages.md](docs/languages.md#texts)).
Visible output changes for these languages: all pages, the form and table texts, the emails (e.g. the subject of the
login code mail, `[token] est votre code de confirmation`), the "no results" of Tom Select (`backend.js`). Own
`ActraBackendSettings::$messages` for `fr` or `it` stay as they are; remove those that only translated the English
texts. The scroll hint of wide tables (`backend.js`) follows the language of the page: before, it was German in every
language, now also English pages show it in English.

### New: shared login, the visitor stays on the site

The visitor logs in on the login page of the site; invisible redirects over the new backend page `loginShared`
(reserved name, `BackendPaths::loginShared()`) share the login with the login host and its other sites, logout ends it
on all hosts ([docs/login.md](docs/login.md#shared-login-the-visitor-stays-on-the-site)):

- `SharedLoginSettings` (`ActraBackendSettings::$sharedLogin`): yuf's `SharedLogin`, on the login host the allowed
  hosts, on a site its `SharedLoginSite`.
- `ActraBackend::createSharedLoginTarget()`: the login target of a site (pages that need a login check first).
- `BackendLogin::checkSharedLogin()` (login page of a site), `redirectAfterLogin()` pushes the login on a site (also
  for login pages of the project), new `redirectLoggedInUser()`, `handOverSharedLogin()`; `logOut()` ends a shared login
  on all hosts.

The one-way hand-over of v5.5.0 (`loginHandOver:`) keeps working.

### New: built assets

`dist/backend.min.css`, `dist/backend.min.js` (a classic script that runs `initBackend()`, functions as
`window.actraBackend`) and `dist/tom-select.min.css`: projects copy them after an update instead of building
`src/assets/` ([docs/assets.md](docs/assets.md)). Projects with an own bundle keep importing `src/assets/`.

### Tests of project code

[docs/testing.md](docs/testing.md) names the limits of a rolled-back transaction (code with an own transaction, e.g.
`BackendLogin::requestCode()`) and how to test the login and views (a separate test database, `tokenSendLimit: null`,
yuf's `ViewTestClient`).

### Development

Requires `actra/coding-standard` `^2.3` (no findings).

## v5.5.0 (2026-11-08)

### ⚠️ Requires `actra/yuf` `~8.12.0`

yuf v8.10.0 adds the HTML part and the attachments of `ReceivedMail`; v8.11.0 types the login page as `LoginTarget`,
v8.12.0 adds the login on another host of the same server (yuf's `UPGRADE.md`). Projects with `Core` pass the login
page of the backend as `LoginTarget`:

Before: `new RouteCollection(routes: [...], loginPath: $actraBackend->getLoginPath())`.
After: `new RouteCollection(routes: [...], loginTarget: LoginTarget::local(path: $actraBackend->getLoginPath()))`.

Projects with `App` and `configure()` need no change for it; own `$app->withLoginPath(loginPath: …)` calls become
`withLoginTarget(loginTarget: LoginTarget::local(path: …))`.

### ⚠️ `ActraBackendSettings`: required `loginHandOver:`

The login on another host of the same server ([docs/login.md](docs/login.md#one-login-host-for-several-sites)). Pass
`null` to keep the login on the host:

Before: `new ActraBackendSettings(…, loginRateLimit: $loginRateLimit, …)`.
After: `new ActraBackendSettings(…, loginRateLimit: $loginRateLimit, loginHandOver: null, …)`.

### New: login on a page of the project or on another host

Projects can log the backend users in on a page of their own, e.g. in the layout of the frontend, and sites on one
server can share the login of one host ([docs/login.md](docs/login.md)):

- `ActraBackend::createLogin(viewContext:)`: `BackendLogin` for any route with a session, with `requestCode()`,
  `requestCodeWithPassword()`, `logInWithCode()`, `getCurrentUser()`, `logOut()`, `findReturnPath()`,
  `createNextStepUri()` and, for the hand-over, `isLoginHost()`, `findLoginRequest()`, `findHandOverUrl()`,
  `redirectAfterLogin()`, `logInWithTicket()`; results `LoginCodeRequestResultEnum`, `PasswordLoginResultEnum`,
  `LoginCodeResultEnum`.
- `LoginForm` and `LoginTokenForm` are public: `new LoginForm(login: $login)`, `getReturnPath()`,
  `getLoginRequestId()`.
- `configure(app:, loginTarget: LoginTarget::local(path: '/login.html'))` sends visitors without login to the page of
  the project (default: the backend login page, which stays available).
- `LoginHandOverSettings` (`ActraBackendSettings::$loginHandOver`): the shared directory (yuf's `LoginHandOver`) and,
  on the login host, the sites it logs in. A site configures `loginTarget: $actraBackend->createRemoteLoginTarget(url:
  'https://login.example.net/backend/login.html')`; the new backend page `loginTicket` (reserved name) is its
  hand-over page. The subject of the hand-over is the user ID: all hosts share the user database.

The backend login pages use `BackendLogin`; their HTML is unchanged. On a login host, the login forms have one more
hidden field (`loginRequest`).

## v5.4.0 (2026-11-07)

No migration needed. New, optional: searchable selects with Tom Select. `initTomSelect(TomSelect)` (`backend.js`)
enhances every `select.chosen` (yuf `renderAsChosenEnhancedField: true`), `src/assets/css/tom-select.css` styles it.
Projects install the npm package `tom-select` ([docs/assets.md](docs/assets.md#searchable-selects-tom-select-optional));
projects with an own Tom Select setup for `select.chosen` may replace it.

## v5.3.0 (2026-11-06)

### ⚠️ Requires `actra/yuf` `~8.9.0`

The backend needs no change. `ZipCodeValidator` and `ZipCodeField` of projects now accept only 9485–9498 for
Liechtenstein (`LI`); before, every LI postcode was accepted (yuf's `UPGRADE.md`, v8.9.0).

## v5.2.0 (2026-11-05)

### ⚠️ Requires `actra/yuf` `~8.8.0`

The backend needs no change. Code that reads mailboxes with yuf: `ReceivedMail::$textBody` of HTML-only mails
now writes links as `text <url>`. Adapt patterns or stored texts that match this text (yuf's `UPGRADE.md`, v8.8.0).

## v5.1.2 (2026-10-31)

No migration needed. The backend follows `actra/coding-standard` v2.0.0 (development dependency): named arguments in
the order of the parameters. Behaviour and HTML are unchanged.

## v5.1.1 (2026-10-31)

### ⚠️ Security: login codes in the log of sent emails

The log of sent emails of v5.1.0 stored the subject of the login code mail with the code (`EWOYS5 ist Ihr
Bestätigungscode`): users with `view_sent_emails` could read the valid codes of other users. The log now shows
`•••••• ist Ihr Bestätigungscode`; the mail itself is unchanged.

- Apply `db/updates/5.1.1.sql`: it masks the codes in the logged subjects of the default texts (English, German).
  With own texts for the subject (`loginTokenSubject` in `ActraBackendSettings::$messages`), empty the log instead:
  `TRUNCATE sent_emails`.
- Project mails with a secret in the subject: send them with `Mailer::sendTextMail(secrets: [$code])` (and
  `sendTextMailAfterResponse()`), so the log masks it ([docs/users.md](docs/users.md#log-of-sent-emails)).

## v5.1.0 (2026-10-31)

### ⚠️ Requires `actra/yuf` `~8.7.0`

No migration needed for yuf v8.7.0 (yuf's `UPGRADE.md`): it adds `SentMailListener`, used for the log of sent emails.

### ⚠️ Database: `db/updates/5.1.0.sql`, log of sent emails

Apply `db/updates/5.1.0.sql` before deploying: every mail of the mailer of the `MailerSettings` is written to the new
table `sent_emails` (time, sender, recipients, subject; [docs/users.md](docs/users.md#log-of-sent-emails)). Without
the table, sending works, but every mail logs a database error.

The new page "Sent emails" (`sentEmails.html`, navigation below "Users") needs the new right `view_sent_emails`; the
update gives it to every group with `manage_users`. `sentEmails` is a reserved page name on the backend path.

### ⚠️ `ActraBackend::create()`: required `logger:`

Pass the logger of the application, so a failed entry of the log of sent emails lands in its tickets:
`logger: $app->getLogger()` (with `Core`: the logger of `prepareHttpResponse()`, e.g. `$core->createFileLogger()`).
`null` is the explicit opt-out (PHP's `error_log()`).

## v5.0.0 (2026-10-31)

### ⚠️ Requires `actra/yuf` `~8.6.0`

No migration needed for yuf v8.6.0 (yuf's `UPGRADE.md`); the backend uses its routes with the language of the request.

### ⚠️ One route for the whole backend, one path for all languages

The backend has one route (`usesRequestLanguage`) for its own pages and the project views of its view group
(`app/view/backend/`), instead of one library route per language plus project routes. The language of a request is the
profile language of the logged-in user, else the language of the session (language switcher), of the browser, the
first language of the `App` ([docs/languages.md](docs/languages.md)). Its languages are those of the `App`.

Before (a project that is only a backend: project views at `/` and `/en/`, library pages at `/auth/` and `/en/auth/`):

```php
$app = $app
    ->withHtmlRoute(path: '/', viewGroup: 'backend', defaultFileTitle: 'overview', viewFactory: $viewFactory)
    ->withHtmlRoute(path: '/en/', viewGroup: 'backend', defaultFileTitle: 'overview', languageCode: 'en',
        viewFactory: $viewFactory);
$actraBackend = ActraBackend::create(
    path: '/auth/',
    isDefaultForLanguage: false,
    actraBackendSettings: new ActraBackendSettings(
        language: $app->getLanguage(code: 'de'),
        …,
        messages: BackendMessages::german()->with(…),
        additionalRoutes: [new BackendRoute(path: '/en/auth/', language: $app->getLanguage(code: 'en'))],
    ),
    …
);
$viewFactory = $actraBackend->createViewFactory(create: $create);
$actraBackend->configure(app: $app)->run();
```

After (`/overview.html`, `/users.html`, `/login.html`, … in every language):

```php
$actraBackend = ActraBackend::create(
    path: '/',
    languages: $app->core->availableLanguages, // with Core: $core->availableLanguages
    actraBackendSettings: new ActraBackendSettings(
        …,
        messages: ['de' => BackendMessages::german()->with(…)], // optional, per language code
    ),
    …,
    defaultFileTitle: 'overview', // the page of "/", default: 'login'
);
$actraBackend->configure(
    app: $app, // without the project routes of the backend views
    create: $create, // was createViewFactory(create:)
    formerPaths: ['/auth/', '/en/auth/', '/en/'], // optional: 301 to the same page under "/"
)->run();
```

A project with a frontend (fixed languages at `/de/`, `/fr/`, `/it/`) puts the backend and its project views at
`/backend/` (`path: '/backend/'`); the frontend routes stay as they are.

- `ActraBackend::create()`: new `languages:`, `viewGroup:` (default `backend`) and `defaultFileTitle:` (default
  `login`); `isDefaultForLanguage:` removed (`App` makes the route the target of "/" unless a route with a fixed
  language is).
- With `Core`: `createRoutes(viewDirectory: $core->viewDirectory, isDefaultForLanguage: …, create: …)` and
  `requestLanguageProvider: $actraBackend->createRequestLanguageProvider()` for `Core::prepareHttpResponse()`; former
  paths with `createFormerPathRoute()`.
- Move the project views of the backend layout to the view group of the backend route; drop their own routes.
  `BackendView::__construct(requiredViewGroupName:)` defaults to that view group (`ActraBackend::VIEW_GROUP` removed).
  The page names of the backend (`login`, `users`, `profile`, …, [docs/views.md](docs/views.md#pages-of-the-backend))
  are reserved on the backend path: a project view with such a name replaces the page of the backend.
- `BackendPaths::LOGIN_FILE_NAME` → `LOGIN_FILE_TITLE`.
- Removed: `BackendRoute`, `BackendRouteCollection` (`translatePath()`), `ActraBackendSettings::$language` and
  `$additionalRoutes`, `ActraBackend::$backendRouteCollection`, `getRouteOfRequest()`, `getRouteForLanguage()`.
- `BackendViewContext::$route` → `$language` (yuf's `Language`) and `$dateFormatter`; `$messages` follows the language
  of the request. Texts of a language outside a view: `$actraBackend->getMessages(languageCode:)`.
- `BackendNavigation::addNavigationItems(navigationItemCollection:, language: Language)` replaces `backendRoute:`.
- The language switcher links to the new page `language.html` of the backend path, which sets the session language
  and, for a logged-in user, the profile language. Its template markup is unchanged.
- After the login the user stays on the requested path (before: moved to the route of the profile language).
- Users without language: the session or the browser decides (`CommonMessages::$languageDefault` is "Automatic …"
  without the `[language]` placeholder); their welcome email is in the first language.

## v4.2.0 (2026-10-31)

### ⚠️ Requires `actra/yuf` `~8.5.0`

No migration needed for yuf v8.5.0 (yuf's `UPGRADE.md`). Its new `App::withFileLogger()` and `getLogger()` replace
the own `FileLogger` of the front controller (README, "Usage").

## v4.1.0 (2026-10-29)

### ⚠️ Requires `actra/yuf` `~8.4.0`

No migration needed for yuf v8.4.0 (yuf's `UPGRADE.md`): it adds `actra\yuf\mailbox`, a reader for IMAP mailboxes.

## v4.0.0 (2026-10-29)

### ⚠️ Requires `actra/yuf` `~8.3.0`

No migration needed for yuf v8.2.0 and v8.3.0 (yuf's `UPGRADE.md`); they add `App`, the short front controller.
Development only: `phpunit/phpunit` ^13.4.4 (security fix), `actra/coding-standard` ^1.34.0.

### ⚠️ `ActraBackend::create()` replaces `ActraBackend::init()`

The backend no longer adds its routes to a `RouteCollection`: `create()` takes the same arguments without
`routeCollection:`, then add the routes, the login path and the navigation to yuf's `App` with `configure()`, or to
`Core` with `createRoutes()`, `getLoginPath()` and `createNavigationProvider()` (README, "Usage").

Before:

```php
$routeCollection = new RouteCollection(loginPath: '/backend/login.html');
$actraBackend = ActraBackend::init(routeCollection: $routeCollection, path: '/backend/', …);
$core->prepareHttpResponse(
    …,
    routeCollection: $routeCollection,
    navigationProvider: $actraBackend->createNavigation(...),
);
```

After, with `App` (the languages of the backend are the `Language` objects of the `App`):

```php
$actraBackend = ActraBackend::create(
    path: '/backend/',
    isDefaultForLanguage: false,
    actraBackendSettings: new ActraBackendSettings(language: $app->getLanguage(code: 'en'), …),
    …
);
$actraBackend->configure(app: $app)->run();
```

After, with `Core`:

```php
$actraBackend = ActraBackend::create(path: '/backend/', …);
$core->prepareHttpResponse(
    …,
    routeCollection: new RouteCollection(
        routes: [...$projectRoutes, ...$actraBackend->createRoutes()],
        loginPath: $actraBackend->getLoginPath(),
    ),
    navigationProvider: $actraBackend->createNavigationProvider(frontendNavigation: null),
);
```

The navigation provider gives the backend navigation to routes with the view factory of the backend only (the backend
routes and project routes with `createViewFactory()`); other routes get the navigation of `frontendNavigation:` or an
empty one (before: the backend navigation on every route).

## v3.1.2 (2026-10-28)

### Changes

- Confirmation dialog (`data-action="confirm-deletion"` with `data-form`): a new API key (`profileGenerateApiKey.html`,
  `userGenerateApiKey-<id>.html`) is shown again after the confirmation. Since v3.1.1 the script posted the form with
  `fetch`, which followed the redirect and loaded the target page once in the background, so the key stored in the
  session for one display was used up before the browser showed the page. The script now submits the form natively
  (a hidden form). Rebuild the assets; projects with their own copy of the dialog script replace the second `fetch`
  (POST) and `navigate(response.url)` the same way (see `src/assets/js/modules/dialog.js`).

## v3.1.1 (2026-10-27)

### Changes

- Confirmation dialog (`data-action="confirm-deletion"` with `data-form`): the confirm button submits the form of the
  confirmation page again instead of opening that page. The script sent the form as `multipart/form-data`, which yuf
  rejects since v7.0.0 for forms without `acceptUpload`; it now sends it URL-encoded. Projects with their own copy of
  the dialog script send `new URLSearchParams(formData)` instead of the `FormData` as `body`.

## v3.1.0 (2026-10-25)

### ⚠️ Requires `actra/yuf` `~8.1.0`

Migrate your own code with yuf's `UPGRADE.md` (v8.0.0, v8.1.0): `captcha:` for every `SpamProtection` (`null` keeps
the output), and the `CspPolicySettings` default `defaultSrc: "'self'"` (no `data:` and host): set directives that
need `data:` explicitly (e.g. `mediaSrc: "'self' data:"`). The backend has no `SpamProtection` and needs no `data:`
beyond `img-src`, so its output does not change.

## v3.0.1 (2026-10-23)

### Changes

- Requires `actra/yuf` `~7.1.0` (adds `AmountFormatter` for Swiss, German and English amounts). The backend formats no
  amounts itself, so its output does not change.

## v3.0.0 (2026-10-23)

### ⚠️ Requires `actra/yuf` `~7.0.0`

Migrate your own code with yuf's `UPGRADE.md` (v7.0.0): `rateLimit:` for every `SpamProtection`, `loginRateLimit:`
for own `Authenticator` subclasses, `ERROR_RATE_LIMITED` in own `match` expressions over `AuthResultEnum`,
`documentRoot:` for `SessionFileUploadStorage` and `acceptUpload: true` for forms with a `FileField`. Update PHP to
8.5.12 and set the php.ini limits of yuf's `docs/setup.md` ("Request and upload limits"). The backend has no uploads.

### ⚠️ `ActraBackendSettings`: required `loginRateLimit:`

Password logins, login code requests and password reset requests are limited per IP and email address
([docs/users.md](docs/users.md#login-rate-limit)). Add a secret of at least 32 bytes to `.env.php`
(`'rateLimit.secret' => '…'`, e.g. `bin2hex(random_bytes(32))`) and pass:

```php
new ActraBackendSettings(
    // …
    loginRateLimit: new LoginRateLimit( // or null as explicit opt-out
        rateLimiter: new RateLimiter(
            directory: $core->cacheDirectory . 'rateLimit', // not served by the web server
            secret: $core->environmentSettings->getString(key: 'rateLimit.secret'),
        ),
        failMode: RateLimitFailModeEnum::CLOSED,
        logger: $logger, // the logger of $core->prepareHttpResponse(logger: …)
    ),
);
```

Use the same `RateLimiter` for the `FormRateLimit` of your own public forms.

### Changes

- A blocked request shows the new text `AuthMessages::$tooManyAttempts` (en/de); the visit log and its filter show
  the result "rate limited".
- The login with a code calls yuf's `logInVerifiedUser()` with the user of the code (the code was sent after a
  counted request): it is not counted again, the checks (inactive, IP whitelist, lock-out) stay the same.

## v2.10.2 (2026-10-19)

### Changes

- Requires `actra/yuf` `~6.6.0`.
- Releases are published on GitHub, with the section of this file as release notes.

## v2.10.1 (2026-10-11)

### Changes

- Requires `actra/yuf` `~6.5.0`. The repositories write the times of the `Clock` with `DbDateTime`, so a clock in
  another time zone than the PHP default stores the same point in time.

## v2.10.0 (2026-10-11)

### ⚠️ Requires `actra/yuf` `~6.4.0`: email fields

Migrate your own email fields with yuf's `UPGRADE.md` (v6.4.0): `EmailField` needs
`mailDomainResolver: $formContext->mailDomainResolver` (in backend forms:
`$this->backendContext->viewContext->formContext->mailDomainResolver`), tests that create a `FormContext` pass
`mailDomainResolver: new AcceptingMailDomainResolver()`. The email fields of the backend check the mail domain only
without debug mode; addresses of domains that accept no mail (null MX) are rejected.

### Changes

- The seed user of `db/data.sql` is `admin@example.com` (was `admin@example.invalid`, which the login form rejects):
  locally (`'debug' => true` in `.env.php`), log in with it and read the code in Mailpit. In production, `example.com`
  is rejected (null MX). Existing installations are not changed.

## v2.9.0 (2026-10-11)

### ⚠️ Database: `db/updates/2.9.0.sql`, plural table names and standard column names

The tables and columns follow the database names of the coding standard (`naming.md`, section 4). Apply
`db/updates/2.9.0.sql`: it renames tables, columns and indexes and keeps the data and the foreign keys (also those of
project tables to `auth_users.id`). Then rename the backend tables and columns in your own SQL (joins, subqueries,
reports).

- Tables: `auth_api_key` → `auth_api_keys`, `auth_group` → `auth_groups`, `auth_ip_whitelist` →
  `auth_ip_whitelists`, `auth_login` → `auth_logins`, `auth_right` → `auth_rights`, `auth_session` → `auth_sessions`,
  `auth_token` → `auth_tokens`, `auth_user` → `auth_users`, `auth_user_notification` → `auth_user_notifications`,
  `auth_user_notification_recipient` → `auth_user_notification_recipients`; link table `auth_user_group` →
  `auth_group_user` (`auth_group_right` stays).
- `registered` → `created_at` (`auth_api_keys`, `auth_logins`, `auth_tokens`, `auth_users`).
- `auth_users`: `registered_by_id` → `created_by_user_id`, `invited` → `invited_at`, `active` → `is_active`,
  `last_successful_login` → `last_successful_login_at`.
- `auth_tokens`: `registered_client` → `created_client`, `claimed` → `claimed_at`.
- `auth_logins` and `auth_sessions`: `session_id` → `php_session_id`; `auth_sessions.last_action` → `last_action_at`.
- `auth_user_notifications`: `auth_group_id` → `group_id`, `sent_by_id` → `sent_by_user_id`, `sent_date` → `sent_at`.
- `auth_user_notification_recipients`: `notification_id` → `user_notification_id`, `auth_user_id` → `user_id`,
  `sent_date` → `sent_at`.

```sql
-- Before
SELECT o.id, u.email FROM orders o INNER JOIN auth_user u ON u.id = o.user_id WHERE u.active = 1
-- After
SELECT o.id, u.email FROM orders o INNER JOIN auth_users u ON u.id = o.user_id WHERE u.is_active = 1
```

Search your project for: `auth_` in SQL, `.active`, `registered`, `sent_date`. The sort links of the tables use the
new column names (`?sort=UserTable|created_at|…`); a sort stored in the session or bookmarked with an old name falls
back to the default sort.

### ⚠️ `DbAuthUser::$createdAt` and `$invitedAt`, `$isActive` in `DbAuthUserRepository`

Named like the columns: `DbAuthUser::$registered` is `$createdAt`, `$invitedDate` is `$invitedAt`;
`DbAuthUserRepository::insert()` and `update()` take `isActive:` instead of `active:`, `insert()` takes
`createdByUserId:` instead of `registeredById:`.

```php
// Before
$dbAuthUser->registered;
$dbAuthUser->invitedDate;
$repositories->users()->insert(registeredById: $adminId, email: $email, phone: '', active: true, …);
// After
$dbAuthUser->createdAt;
$dbAuthUser->invitedAt;
$repositories->users()->insert(createdByUserId: $adminId, email: $email, phone: '', isActive: true, …);
```

### Changes

- Fix: the breadcrumb of the visited pages (`useNavigator: true`) links with absolute paths. Before, a backend page
  (e.g. `/auth/profileGenerateApiKey.html`) linked a visited project page as `overview.html`, which resolved to
  `/auth/overview.html` (404). Trails kept in the session before the update restart once.
- The tables of the backend end their sort with the primary key (yuf's `addSortTieBreaker()`), so rows with the
  same date keep their order across pages.
- Requires `actra/yuf` `~6.3.0` and `actra/coding-standard` `^1.26.0` (no breaking change). No change for projects.

## v2.8.0 (2026-10-11)

### ⚠️ `UserDeleteHandler::beforeDeleteUser()` gets the repositories of the delete transaction

The handler gets the new parameter `BackendRepositories $repositories`: the repositories whose `db()` runs the delete
transaction. Use `$repositories->db()` or build the project repositories from it, instead of passing them into the
handler's constructor ([docs/users.md](docs/users.md)).

```php
// Before
public function beforeDeleteUser(int $userId): void
// After
public function beforeDeleteUser(int $userId, BackendRepositories $repositories): void
```

### Changes

- Requires `actra/yuf` `~6.2.0` (no breaking change, see yuf's `UPGRADE.md` v6.2.0). No change for projects.

## v2.7.2 (2026-10-11)

- Requires `actra/yuf` `~6.1.0` (no breaking change; projects can read the SMTP encryption with
  `EnvironmentSettings::getEnum()`, see yuf's `UPGRADE.md` v6.1.0). No change for projects.

## v2.7.1 (2026-10-11)

### Changes

- `manage_users` gives full control again, as before v2.7.0: a user with it manages all users and grants every group.
  The rules of v2.7.0 that stay: nobody deactivates or deletes their own account, the last active user with
  `manage_users` keeps it ([docs/users.md](docs/users.md)).
- "Impersonate user" and "Cancel session change" act with one click again, without confirmation page; the links carry
  the CSRF token of the session. `UserMessages::$impersonateConfirm` and `LayoutMessages::$cancelSessionChangeConfirm`
  (new in v2.7.0) are removed.

## v2.7.0 (2026-10-11)

Security release. Read every ⚠️ entry; the fixes without action are listed at the end.

### ⚠️ Requires `actra/yuf` `~6.0.0`

Migrate your own code with yuf's `UPGRADE.md` (v6.0.0). For project code in the backend: column labels and navigation
titles are `HtmlText` (also `AbstractTable::createDateColumn(label:)`), and POST forms are checked for the CSRF token
first (tests that post a form send `csrftoken`).

```php
// Before
$this->createDateColumn(identifier: 'created', label: $messages->createdLabel, withTime: true);
// After
$label = HtmlText::fromText(text: $messages->createdLabel);
$this->createDateColumn(identifier: 'created', label: $label, withTime: true);
```

### ⚠️ Database: `db/updates/2.7.0.sql`

One-time tokens are stored as hash only (`auth_token.token` is `token_hash`), API key public IDs are compared
case-sensitively. Password reset links mailed before the update stop working (new links have 22 characters); login
codes requested before the update must be requested again.

### ⚠️ Seed user of `db/data.sql`

Earlier versions of `data.sql` created an active administrator with a fixed address (`id` 1). Give that user your own
address or delete it in every installation: `SELECT id, email, active FROM auth_user WHERE id=1`. New installations
get `admin@example.invalid`, which cannot receive mail: change it to your own address (README).

### ⚠️ API keys: `authenticateBearerOrThrow()`

`DbAuthApiKeyRepository::getUserIdForBearerOrThrow()` is removed. `ActraBackend::authenticateBearerOrThrow()` returns
the user and refuses keys of inactive users, users without rights, requests from outside the user's IP whitelist and
all keys while `hasApi` is false. Check the rights of the endpoint with the user.

```php
// Before
$userId = $actraBackend->getRepositories()->apiKeys()->getUserIdForBearerOrThrow(httpRequest: $httpRequest);
// After
$myAuthUser = $actraBackend->authenticateBearerOrThrow(httpRequest: $httpRequest);
$userId = $myAuthUser->id;
```

### ⚠️ Users who manage users, impersonation, IP whitelists

- A user with `manage_users` manages only users who have no right that this user lacks, and grants only such groups;
  nobody can deactivate or delete their own account, and the last active user with `manage_users` keeps it
  ([docs/users.md](docs/users.md)). Check that your administrators have all project rights they must grant.
- Impersonation and "Cancel session change" are confirmation pages (POST with CSRF token): `userImpersonate-{ID}.html`
  and `userImpersonateEnd.html`. `user::PARAM_IMPERSONATE` and `BackendView::PARAM_CANCEL_SESSION_CHANGE`
  (`?impersonate`, `?cancelSessionChange`) are removed.
- The IP whitelist of a user no longer extends the whitelist of the settings: after the login both apply.

### ⚠️ Changed APIs of the token repository

`DbAuthTokenRepository::claim()` returns `bool` (`false`: claimed before, do not use the token), `getClaimable()` has
the new argument `userId:`, new are `createTokenWithinLimit()` and `deleteUnclaimedByUserId()`.
`LogMessages::$tokenColumn` is removed (the token log has no token column). `DbAuthGroup` has the new property
`accessRightCollection`.

### Security fixes without action

- A password reset link sets the password only once, ends all sessions and open tokens of the user; reset links have
  about 131 random bits. Changing or removing the password in the profile ends the other sessions.
- Login codes are kept as hash in the session and the database and compared in constant time; a code allows
  `maxAllowedLoginAttempts` tries (one more before).
- Wrong passwords are counted atomically (also the current password in the profile); the send limit of tokens is
  counted under a lock, so parallel requests do not exceed it.
- An impersonation ends when the impersonating user may no longer manage the impersonated user.
- Deactivating a user ends the sessions and deletes the open tokens and the API key.
- User, profile and notification forms check the length of names, email address and subject on the server.
- The profile escapes the login link; a stored phone number that cannot be parsed no longer breaks the user page.

## v2.6.0 (2026-10-10)

### New

- Send limit for login codes and password reset links: at most 5 per user and type within 15 minutes, on by default.
  Above the limit, the forms answer as before but send nothing. Change it with
  `ActraBackendSettings(tokenSendLimit: new TokenSendLimit(maxTokens:, withinMinutes:))`, turn it off with
  `tokenSendLimit: null` ([docs/users.md](docs/users.md)).

## v2.5.1 (2026-10-10)

### Changes

- Requires `actra/yuf` `^5.5.0`. Projects that create a `ViewContext` themselves (test doubles) pass `documentRoot:`
  (see yuf's `UPGRADE.md`, v5.5.0); nothing else to migrate.

## v2.5.0 (2026-10-10)

### New

- Project services in project views: `ActraBackend::createViewFactory(create:)` takes a closure
  `fn(string $className, BackendViewContext $context): BackendView` that creates the project views based on
  `BackendView` with further constructor arguments (repositories, mailers). Without closure nothing changes; the views
  of the backend ignore it ([docs/views.md](docs/views.md), "Project services").
- `ConfirmationView`: base class of a confirmation page for a destructive action of a project, with the template and
  look of the confirmation pages of the backend. GET shows the page, only a valid POST with CSRF token runs `confirm()`
  and redirects. Works with the dialog (`data-action="confirm-deletion" data-form="main form"`). Replace actions on a
  plain GET link and own confirmation views with it ([docs/views.md](docs/views.md), "Confirmation page of a
  project").

### Changes

- The confirmation pages `userDelete`, `userRemoveApiKey`, `userGenerateApiKey`, `profileRemoveApiKey` and
  `profileGenerateApiKey` are based on `ConfirmationView`; the look stays the same. Only attributes change: the form
  action is `?ConfirmationForm` (was `?UserDeleteForm`, `?ApiKeyRemoveForm`, `?ApiKeyGenerateForm`) and the button
  name `confirm` (was `delete`, `remove`, `generate`). Projects that post these forms directly (tests, scripts) adapt
  the names; links with `data-form="main form"` keep working.
- Requires `actra/yuf` `^5.4.0` (`ConfirmationView` uses `HtmlDocument::useContentFile()`, so it also works on routes
  with file groups; nothing to migrate in projects) and `actra/coding-standard` `^1.23.0` (development only).

## v2.4.4 (2026-10-10)

v2.4.3 was never released; these fixes were released as v2.4.4.

### Fixes

- Login pages look as in v2.3.1 again: the hidden `returnTo` field comes first in the forms of `login.html`,
  `loginPassword.html`, `loginToken.html` and `loginPasswordToken.html`, so the button row gets its margin.
- The user list and the notification list show the last name instead of `[lastName]`.
- `passwordResetRes.html` no longer fails ("loginText does not exist").
- Requires `actra/yuf` `~5.2.1`: the search filters of `users.html`, `tokens.html` and `visits.html` can be reset to
  "all" again.
- `user-<id>.html`: `<html lang>` is the language of the page again (was the language of the user); the user's
  language is the replacement `userLanguage` in `user.html`.

## v2.4.2 (2026-10-10)

### Fixes

- Requires `actra/yuf` `~5.2.0`: the message of a notification is rendered with `HtmlText::fromTextWithLineBreaks()`;
  its line breaks are `<br>` instead of `<br />`, the look stays the same.

## v2.4.1 (2026-10-10)

### Fixes

- Requires `actra/yuf` `~5.1.1`: the search fields are rendered as in v2.3.1, `<div><label for="…">…</label>…</div>`
  without `class="form-compact-field"`; only the corrected `for` differs.
- Project search forms based on `AbstractSearchForm` keep their renderer as in v2.3.1 (v2.4.0 turned on the compact
  renderer for them, `<div>` instead of `<dl>`). A form that wants it calls `$this->useCompactFieldRenderer()`.
- Requires `actra/coding-standard` `^1.22.0` (development only).

## v2.4.0 (2026-10-10)

### ⚠️ Requires `actra/yuf` `~5.1.0`: Composer loads all classes

Follow yuf's `UPGRADE.md` v5.1.0. Before: `require …/vendor/actra/yuf/src/Core.php;` and
`Core::fromEnvironment(…, autoloaderPath: …)`. After: `require __DIR__ . '/../vendor/autoload.php';` first in
`public/index.php` and every CLI script, `Core::fromEnvironment()` without `autoloaderPath:`, the project namespace
in `composer.json` (`"autoload": {"psr-4": {"app\\": "app/"}}`), deployment with
`composer install --no-dev --optimize-autoloader`. Without it: `Class "actra\backend\settings\ActraBackendSettings" not
found`.

### ⚠️ Search forms with yuf's compact renderer

`SearchSelectOptionsField` is removed (`SelectOptionsField`), `SearchQueryField` has no own HTML: the backend's search
forms use yuf's `CompactFieldRenderer`. The markup stays the same apart from the corrected `for` of the labels (the id
of the control instead of the field name). v2.4.0 added `class="form-compact-field"` to the `<div>`; v2.4.1 removes it
again.

### ⚠️ Login forms carry the requested page

The forms of `login.html`, `loginPassword.html`, `loginToken.html` and `loginPasswordToken.html` have a hidden field
`<input type="hidden" name="returnTo" …>`. `MyAuthUser::getFirstAllowedPage()` and `redirectToFirstAllowedPage()`
take `returnPath:` (before: read from the request).

### ⚠️ Date columns from yuf

`LocalizedDateColumn` is removed. Before: `new LocalizedDateColumn(identifier: …, label: …, dateFormatter: …,
withTime: true)`. After: `$this->createDateColumn(identifier: …, label: …, withTime: true)` in a table based on
`AbstractTable`, or yuf's `DateColumn` with `useLocale()`. The output is the same.

### Fixes

- No 401 after a successful login with a code (password + code, or code only).
- The requested page (`returnTo`) is kept through all login steps.
- Navigation order as in v2.2: the project items before the users item.
- German: "Ihr" in the subject of the login code mail and in the password reset text.
- Redirects use the `ResponseSender` of the request.

## v2.3.1 (2026-10-10)

### Other changes

- `DbAuthUserCollection::getFormOptions()` adds the user ids with `addIntItem()`: read them with `getValueAsInt()` /
  `getIntValues()`.
- Requires `actra/coding-standard` `^1.19.0` (development only).

## v2.3.0 (2026-10-10)

### ⚠️ Requires `actra/yuf` `~5.0.0`

Raise yuf to `^5.0.0` and follow its `UPGRADE.md` v5.0.0 (e.g. remove `scanDirectories` for yuf from `phpstan.neon` and
the yuf path from the test bootstrap). The backend no longer registers itself with `actra/autoloader`: it is loaded
through Composer's autoloader.

### ⚠️ Navigation per request

Before: `ActraBackend::init(…, navigationItemCollection: $navigationItemCollection)`. After: no such argument; pass the
backend navigation to yuf:

```php
$core->prepareHttpResponse(routeCollection: $routeCollection, navigationProvider: $actraBackend->createNavigation(...));
```

`ActraBackend::$navigationItemCollection` is removed: `$this->backendContext->getNavigation()`. Project items still
come from `ActraBackendSettings::$projectNavigation`.

### ⚠️ Login redirect with `loginPath:`

Before: the backend redirected to its login page itself. After: `new RouteCollection(loginPath: '/backend/login.html')`;
after the login the user gets back to the requested page (`?returnTo=`). Without a login path, a page that needs a
login answers with 401. `BackendView::PARAM_FROM_LOGIN` and `MyAuthUser::setRequestedPageAfterLogin()` are removed.

### ⚠️ Tables and search forms

- `AbstractTable::export(name:)` and its `clock:` argument are removed: `$table->exportCsv(fileName: 'users.csv',
  responseSender: $this->context->responseSender)`.
- `AbstractSearchForm::validateSearchField()` is split into `validateTextSearchField()`, `validateOptionsSearchField()`
  (string keys) and `validateIntOptionsSearchField()` (integer keys, `null` for all). Option keys have no `option_`
  prefix.
- `DbAuthGroupCollection::getFormOptions()` has integer keys (`addIntItem()`); `listFormOptionKeys()` is removed
  (`getFormOptions()->getKeys()`). `DB::selectRowsFromQuery()` is removed (`$dbQuery->selectRowsFromDb()`).
- The visit status filter lists the login results only: the options "No access" (6) and "Unconfirmed access" (9) and
  their texts `LogMessages::$filterNoAccess` / `$filterUnconfirmedAccess` are removed.

### ⚠️ Texts of yuf

`CommonMessages::$tableNoEntries`, `$tableOneResult` and `$tableResults` are removed: `BackendMessages::$table`
(yuf's `TableMessages`, placeholder `[amount]`). `LogMessages::authResult()` and its `$authResult…` texts are removed:
`BackendMessages::$authResult` (`AuthResultMessages`), e.g. `$authResult->label(messages:
$messages->authResult)`. English wording: "Access inactive" instead of "Account inactive".

### ⚠️ Mailer and records

- `ActraBackend::createMailer()` requires `responseSender:` (`new NativeResponseSender()` in CLI scripts).
- `DbAuthUser` takes `ipWhitelist:` (`list<string>`) instead of `rawIpWhitelist:` and no longer adds yuf's removed
  `ACCESS_DO_PASSWORD_LOGIN` right. Users with a password but without any right are now rejected as inactive.

### Other changes

- Token requests of users with too many wrong passwords are rejected (`ERROR_OUT_TRIED`).
- New passwords are checked by the form (`PasswordField::setMinLength()`, `EqualsFieldRule`): both errors may show at
  once.

## v2.2.0 (2026-10-09)

### ⚠️ `MailerSettings` takes the mailer of the project

Microsoft 365 works with `GraphMailer` (no SMTP basic auth). Before: `new MailerSettings(senderEmail: …,
senderName: …, hostname: …, username: …, password: …, port: …, tls: …, signature: …, serverNameCache: …)`. After:
`new MailerSettings(senderEmail: …, senderName: …, signature: …, mailer: new SmtpMailer(…))` or `GraphMailer`
([README.md](README.md#basic-initialization)). `ActraBackend::createMailer()` has no argument.

### ⚠️ Dates in the format of the locale

Dates are formatted with `IntlDateFormatter` for `Language::$locale` of the route (`09.10.2026, 14:05:33` for `de_CH`,
`9 Oct 2026, 14:05:33` for `en_GB`). `CommonMessages::$dateFormat` and `$dateTimeFormat` are removed;
`DbAuthUser::renderLastLogin()` and `DbAuthUserNotification::render()` take a `DateFormatter`
(`$backendContext->route->dateFormatter`).

### Other changes

- Login codes and password reset links are mailed after the response, so the response time does not tell whether an
  email address exists. A failing mail server is logged, the user no longer sees an error.

## v2.1.0 (2026-10-09)

### ⚠️ Requires `actra/yuf` `~4.67.3`

Read yuf's `UPGRADE.md` from v4.58.0 to v4.67.3: generated pages are no longer stored by browsers, templates are not
checked for changes without `debug` (delete `app/cache/v*/` on every deployment), and the mailers and `FileLogger` of
the project need new arguments. yuf now requires `actra/autoloader` `~1.2.0`.

### ⚠️ `MailerSettings` requires `serverNameCache:`

Before: `new MailerSettings(…, signature: '…')`. After: add `serverNameCache: $core->fileCache` (the host name of the
server is looked up once a day), or `serverNameCache: null`.

### Other changes

- The documentation moved from `README.md` to `docs/` and is part of the package; the upgrade notes of v1 are in
  `docs/upgrade/v1.md`.

## v2.0.0 (2026-10-09)

### ⚠️ Database in snake_case: `db/updates/2.0.0.sql`

All tables, columns and indexes of the backend follow the coding standard (`naming.md`): `auth_ipWhitelist` is
`auth_ip_whitelist`, `ID` is `id`, `userID` is `user_id`, `firstName` is `first_name`, `passwordHash` is
`password_hash`, and so on. The update script renames them and keeps all data, indexes and foreign keys (checked:
the old schema plus the script equals the new `db/schema.sql`). It needs MariaDB ≥ 10.5 or MySQL ≥ 8.0
(`RENAME COLUMN`).

```sql
-- Before
SELECT auth_user.ID, auth_user.firstName
FROM auth_user
         INNER JOIN auth_ipWhitelist ON auth_ipWhitelist.userID = auth_user.ID;

-- After
SELECT auth_user.id, auth_user.first_name
FROM auth_user
         INNER JOIN auth_ip_whitelist ON auth_ip_whitelist.user_id = auth_user.id;
```

The columns of the tables of the backend have the new names, so their sort parameters in links change (e.g.
`?…|first_name|asc`).

### ⚠️ Acronyms like normal words

Every name of the backend writes `ID` as `Id` (or `id` at the start): properties, parameters, named arguments and
methods.

```php
// Before
$dbAuthUser->ID;
$repositories->users()->selectByID(ID: 5);
$paths->user(ID: 5);
$userController->deleteUser(userID: 5);
$apiKeys->getUserIDForBearerOrThrow(httpRequest: $httpRequest);
public function beforeDeleteUser(int $userID): void // UserDeleteHandler

// After
$dbAuthUser->id;
$repositories->users()->selectById(id: 5);
$paths->user(id: 5);
$userController->deleteUser(userId: 5);
$apiKeys->getUserIdForBearerOrThrow(httpRequest: $httpRequest);
public function beforeDeleteUser(int $userId): void // the backend calls it with userId:
```

Search your project for: `auth_` (own SQL on the backend tables), `->ID`, `ID:`, `userID`, `ByID(`, `IDs(`,
`ForBearerOrThrow(`, `beforeDeleteUser(`.
