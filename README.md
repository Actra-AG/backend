# Actra Backend

A comprehensive backend management library for the [YUF framework](https://github.com/Actra-AG/yuf). This library
provides a ready-to-use administrative interface with user account management and secure authentication using optional
password login, and one-time tokens sent via email.

## Features

- **Password Login** (optional): Authenticate backend users with their email address and password.
- **Password Reset** (optional): Allow users to request a reset link and set a new password.
- **One-Time Token Authentication**: Secure login confirmation and token-based authentication using tokens sent to the
  user's email.
- **User Management**: Add, modify, and invite users to the system, including phone number support; tenant-scoped
  with a `UserScope` (docs/users.md).
- **User Profile Management**: Logged-in users can update their own profile details, IP whitelist, and API keys.
- **API Key Management**: Several hashed API keys per user, each with a name and a subset of the user's rights; validate
  bearer tokens for API access, with IP whitelist (default) or without (`ApiKeyIpPolicyEnum`).
- **User Notifications**: Send email notifications to specific user groups directly from the backend.
- **Role-Based Access Control**: Basic functionality to manage user permissions.
- **IP Whitelisting**: Additional security layer to restrict backend access.
- **Activity Monitoring**: Track visits, token usage and sent emails (all mails of the mailer, also the project's:
  mention it in the privacy policy, see [docs/users.md](docs/users.md#log-of-sent-emails)).
- **Responsive UI**: Built-in HTML templates and frontend assets for common backend tasks.

## Requirements

- PHP >= 8.6
- `actra/yuf` framework in the version range of `composer.json`. [UPGRADE.md](UPGRADE.md) names every raise of the
  yuf requirement; projects migrate their own code with yuf's
  [UPGRADE.md](https://github.com/Actra-AG/yuf/blob/main/UPGRADE.md).

## Installation

### 1. Composer

Add the library to your project via Composer:

```bash
composer require actra/backend
```

Composer loads all classes (yuf, the backend, the project): the entry point (`public/index.php`) includes
`vendor/autoload.php` before `App::fromEnvironment()` (or `Core::fromEnvironment()`), a CLI script before
`CliApp::fromEnvironment()` (see [Cron jobs](#cron-jobs)); without it PHP reports
`Class "actra\backend\settings\ActraBackendSettings" not found`. Composer is needed to build, not on the server: deploy
with `composer install --no-dev --optimize-autoloader`.

### 2. Assets

Copy the built `dist/backend.min.css` and `dist/backend.min.js` to the public directory after every update of
`actra/backend` and publish the fonts below `/fonts/backend/` ([docs/assets.md](docs/assets.md)); projects with an own
bundle import `src/assets/` instead. Searchable selects with Tom Select are optional
([docs/assets.md](docs/assets.md#searchable-selects-tom-select-optional)).

### 3. Database Setup

The library requires several database tables to function. For new installations, import the provided SQL files into your
database:

1. Import `db/schema.sql` to create the required table structure.
2. Import `db/data.sql` to populate the tables with initial data: the group "Administrator" and its first user
   `admin@example.com`.
   - Local development (DDEV, `'debug' => true` in `.env.php`, so email fields skip the mail domain check): log in
     with `admin@example.com`; Mailpit (`ddev mailpit`) shows the login code.
   - Production: `example.com` accepts no mail, so nobody can log in with the seed user. Create the real users
     instead, or give the seed user your own address (`UPDATE auth_users SET email='…' WHERE id=1`)
     and log in with the code sent there.

For existing installations, apply the incremental SQL update files from `db/updates/` as documented
in [UPGRADE.md](UPGRADE.md).
A database of the old framework (or of a backend before 0.6.0) lacks tables that the update scripts expect: run
`db/updates/0.8.7-missing-tables.sql` first (it names the checks), then `0.9.0.sql` and the following scripts.

Add the [cron jobs](#cron-jobs) of the project.

## Usage

Create the backend with `ActraBackend::create()` in the front controller and add it to yuf's
[`App`](https://github.com/Actra-AG/yuf/blob/main/docs/setup.md#application-entry-point) with `configure()`: it
adds the backend route, the profile language of the logged-in user as language of the request, the login page as login
path (visitors without login are sent there and back to the requested page afterwards; the backend path itself and
its default page lead to the user's first allowed navigation item) and the navigation. The backend
route serves the pages of the backend (login, users, profile, …) and the project views of its view group
(`app/view/backend/`) under one path for all languages ([docs/views.md](docs/views.md),
[docs/languages.md](docs/languages.md)): `/` for an application that is only a backend, e.g. `/backend/` next to a
frontend. The backend route is guarded (yuf's `requiresStrictContext`): a link from another site gets yuf's "Continue"
page. Every page of the route needs a login before its view runs (yuf's `requiresLogin`), except the login, password
reset and hand-over pages of the backend (`ActraBackend::PUBLIC_FILE_TITLES`) and the project views named in
`configure(publicFileTitles:)`. The session needs `SameSiteModeEnum::LAX_WITH_STRICT_COMPANION` (recommended: links from Outlook or Teams keep
the login) or `STRICT` (yuf's
[session-and-login.md](https://github.com/Actra-AG/yuf/blob/main/docs/session-and-login.md#session-cookie-and-links-from-other-sites)).
The backend has no global state; everything a view needs comes through its `BackendViewContext`.

### With `App`

`ActraBackend::fromApp()` takes the services of the `App`: its languages, its logger, the database of its repositories
(`withRepositories()`, the same connection as the views), its SMTP mailer (`mailer.*` of `.env.php`) and a login rate
limit with its rate limiter (`rateLimit.secret` of `.env.php`, fails closed). The project passes only what is its own.

```php
use actra\backend\ActraBackend;
use actra\backend\settings\ActraBackendSettings;
use actra\backend\settings\ApiKeyIpPolicyEnum;
use actra\backend\settings\LogRetention;
use actra\backend\settings\TokenSendLimit;
use actra\yuf\App;
use actra\yuf\security\CspPolicySettings;
use actra\yuf\security\RateLimit;

require __DIR__ . '/../vendor/autoload.php';

$app = App::fromEnvironment(envFilePath: __DIR__ . '/../.env.php', copyrightYear: 2026)
    ->withLanguage(code: 'en', locale: 'en_GB')
    ->withRepositories() // db.main.* of .env.php
    ->withHtmlRoute(path: '/', viewGroup: 'frontend')
    // The confirmation dialogs fetch their page (docs/views.md); yuf's default connect-src is 'none'
    ->withCsp(cspPolicySettings: new CspPolicySettings(connectSrc: "'self'"))
    ->withFileLogger(); // yuf's FileLogger, optionally with a mailer

$actraBackend = ActraBackend::fromApp(
    app: $app,
    path: '/backend/', // The URL path of the backend pages and of the project views of viewGroup
    actraBackendSettings: new ActraBackendSettings(
        ipWhitelist: ['127.0.0.1'], // Allowed IP addresses
        backendName: 'My Project Backend', // Plain text
        javaScriptPaths: [
            '/js/backend.min.js', // Copy of dist/backend.min.js
        ],
        stylesPaths: [
            '/css/backend.min.css', // Copy of dist/backend.min.css
        ],
        // null: that of the App (fromApp()); limits logins and code/reset requests per IP and email address
        loginRateLimit: null,
        // Required, null as explicit opt-out: login on another host of the same server (docs/login.md)
        loginHandOver: null,
        // Required, null as explicit opt-out: the login shared by several hosts of the server (docs/login.md)
        sharedLogin: null,
        // Required, null as explicit opt-out: imprint, privacy policy … in the page footer (docs/views.md)
        footerLinks: null,
        // Required, null as explicit opt-out: restricts the user management per tenant (docs/users.md)
        userScope: null,
        maxAllowedLoginAttempts: 5, // Optional, defaults to 5
        frontendHref: 'https://example.com', // Optional, http(s) URL or path starting with /; its text: LayoutMessages::$frontendLink (docs/languages.md)
        hasApi: false, // Optional, defaults to false
        apiKeyIpPolicy: ApiKeyIpPolicyEnum::WHITELIST_REQUIRED, // Optional, this default (docs/users.md)
        apiClientLimits: [new RateLimit(maxHits: 600, windowSeconds: 60)], // Optional, this default: API requests per IP (with loginRateLimit)
        apiKeyValidDays: null, // Optional, defaults to null (no expiry); e.g. 365: new keys valid for at most a year (docs/users.md)
        pageNoticeProvider: null, // Optional: notices above the content of every page after login (docs/views.md)
        tokenSendLimit: new TokenSendLimit(), // Optional, this default: 5 per user and 15 minutes, 30 per day, 3 per user and IP; known IPs skip the per-user limits (docs/users.md); null: off
        passwordLogin: true, // Optional, defaults to true; false: login code by email only (docs/users.md)
        logRetention: new LogRetention(), // Optional, this default: days purgeLogs() keeps each log (90, audit log 365)
    ),
    senderEmail: 'noreply@example.com',
    senderName: 'My Project', // Also the signature of the emails: EmailMessages::$signature (docs/languages.md)
    dbName: 'main', // Optional, this default: the database of the backend tables (db.main.* of .env.php)
    viewGroup: 'backend', // Optional, this default: the project views in app/view/backend/
    defaultFileTitle: 'login', // Optional, this default: the page of the path itself
);

$actraBackend->configure(app: $app)->run();
```

With other services (another mailer such as yuf's `GraphMailer`, an own database connection, no login rate limit),
create the backend with `ActraBackend::create()`: it takes `languages` (`$app->core->availableLanguages`),
`connectDb` (a closure that returns the `FrameworkDb`), `mailerSettings` (`MailerSettings` with the mailer) and
`logger` instead of the `App`; `loginRateLimit: null` is there the explicit opt-out.

`App` has one navigation: the routes with the view factory of the backend (its own route and the project routes with
`createViewFactory()`) get the backend navigation (project items: `ActraBackendSettings::$projectNavigation`), all
other routes get an empty one. A project with its own frontend navigation passes it to `configure()`:

```php
$actraBackend->configure(
    app: $app,
    frontendNavigation: static fn(ViewContext $viewContext): NavigationItemCollection => /* … */,
)->run();
```

The backend route accepts `.html` only and shows the page of `defaultFileTitle` for the path itself (`/backend/` and
`/backend/login.html`, no redirect between them). Former backend paths can redirect to it permanently:
`configure(app: $app, formerPaths: ['/auth/'])` (`/auth/users.html?reset` → `/backend/users.html?reset`).

### Cron jobs

The project runs two jobs of the backend with yuf's `CliApp` (no request, the same `.env.php`, logs and cache as the
web requests):

- every 5 minutes: `$actraBackend->sendQueuedNotifications()` sends the notifications of the page `notificationSend`
  (queued, at most 100 mails per run, one second apart)
- daily: `$actraBackend->purgeLogs()` deletes the log entries (login attempts, tokens, sessions, sent emails, audit
  log, notification recipients; IP addresses and entered email addresses) older than
  `ActraBackendSettings::$logRetention`

Run the jobs as the user of the web requests (on Plesk the system user of the subscription), never as root: files that
root creates in the cache and log directories cannot be written by the web anymore, and the login rate limit then
refuses every login.

`ActraBackend::fromApp()` takes an `App` or a `CliApp` (yuf's `AppServiceProvider`): put the call into one factory of
the project, used by `public/index.php` and the scripts, so both have the same settings.

```php
// app/ProjectBackend.php
final readonly class ProjectBackend
{
    public static function create(AppServiceProvider $app): ActraBackend
    {
        return ActraBackend::fromApp(app: $app, path: '/backend/', actraBackendSettings: new ActraBackendSettings(…), …);
    }
}
```

```php
<?php

// bin/purge-logs.php, outside the public directory; daily: php -f bin/purge-logs.php

declare(strict_types=1);

use actra\yuf\CliApp;
use app\ProjectBackend;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

$cliApp = CliApp::fromEnvironment(
    envFilePath: __DIR__ . '/../.env.php',
    baseDirectory: __DIR__ . '/../',
    logMailSenderAddress: 'noreply@example.com', // Error mails with the SMTP mailer; null: mail() (often spam)
)
    ->withLanguage(code: 'en', locale: 'en_GB') // The languages of public/index.php, in the same order
    ->withRepositories(); // As in public/index.php
$deleted = array_filter(array: ProjectBackend::create(app: $cliApp)->purgeLogs());
// Cron mails every output (Plesk: to the MAILTO of the task): print only when something was deleted
foreach ($deleted as $table => $count) {
    echo $table . ': ' . $count . ' deleted' . PHP_EOL;
}
```

`CliApp` logs an uncaught exception like a web request and ends the script with exit code 1 and one line without
the message, so cron mails no trace with personal data.

### Login on a page of the project

The backend users can log in on a page of the project, in its own layout, with the login code by email (and
optionally the password): `ActraBackend::createLogin(viewContext:)` gives the steps of the login (`BackendLogin`) on
any route with a session, `LoginForm` and `LoginTokenForm` render the forms. Send visitors without login there with
`configure(app: $app, loginTarget: LoginTarget::local(path: '/login.html'))`. Sites on one server can share the login
of one host while the visitor logs in on the site's own login page (`ActraBackendSettings::$sharedLogin`,
`createSharedLoginTarget()`; [docs/login.md](docs/login.md)).

### With `Core`

Projects that call `Core::prepareHttpResponse()` themselves create the backend the same way (`languages:
$core->availableLanguages`) and add its route, the login path, the navigation provider and the request language
provider:

```php
$logger = $core->createFileLogger(); // yuf's FileLogger, also for LoginRateLimit
$core->prepareHttpResponse(
    logger: $logger,
    routeCollection: new RouteCollection(
        routes: [...$projectRoutes, ...$actraBackend->createRoutes(viewDirectory: $core->viewDirectory)],
        loginTarget: LoginTarget::local(path: $actraBackend->getLoginPath()),
    ),
    // $frontendNavigation: the navigation of the other routes (see "With App"), null: none
    navigationProvider: $actraBackend->createNavigationProvider(frontendNavigation: null),
    requestLanguageProvider: $actraBackend->createRequestLanguageProvider(),
);
```

The SMTP settings in `.env.php` (yuf's [mail docs](https://github.com/Actra-AG/yuf/blob/main/docs/mail.md)):

```php
'mailer.hostname' => 'smtp.example.com',
'mailer.port' => 587,
'mailer.username' => 'mailer@example.com',
'mailer.password' => '…',
'mailer.encryption' => 'starttls', // 'implicit_tls' for port 465, 'none' only for a server on the same host
```

The secret of the login rate limit in `.env.php` (at least 32 bytes, e.g. `bin2hex(random_bytes(32))`; see
[docs/users.md](docs/users.md#login-rate-limit)):

```php
'rateLimit.secret' => '…',
```

The backend is served under the specified path (e.g., `/backend/`), further languages under their own routes
([docs/languages.md](docs/languages.md)). Dates are formatted for the locale of the route (`Language::$locale`). Login
codes and password reset links are mailed after the response (yuf's `ResponseSender::afterResponse()`), so the
response time does not tell whether an email address exists.

## Documentation

- [Assets](docs/assets.md): CSS, JavaScript, fonts and message blocks.
- [Project views](docs/views.md): views, tables and search forms of the project in the backend, project services
  in views (`configure(create:)`), breadcrumb, confirmation dialogs and pages (`ConfirmationView`).
- [Languages](docs/languages.md): one path for all languages, language of the request, switcher, own texts.
- [Login on a page of the project](docs/login.md): `BackendLogin`, login forms, login path, example views.
- [Users and API keys](docs/users.md): user deletion handler, user managers and impersonation, IP whitelists,
  login codes, reset links and lock-out, send limit, login rate limit, API key authentication, log of sent emails.
- [Tests of project code](docs/testing.md): against the backend tables, the login and views.
- [UPGRADE.md](UPGRADE.md): changes and migration instructions.

## Development

This project follows the [Actra coding standard](https://github.com/Actra-AG/coding-standard) (development dependency
`actra/coding-standard`); project-specific rules are in [AGENTS.md](AGENTS.md). Run `composer check` (PHP-CS-Fixer,
PHPStan level 10 strict and PHPUnit; with DDEV: `ddev composer check`) before every commit.

## License

This project is licensed under the MIT License - see the [LICENSE](LICENSE) file for details.

## Author

- **Actra AG** - [https://www.actra.ch](https://www.actra.ch)
