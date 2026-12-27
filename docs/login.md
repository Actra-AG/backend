# Login on a page of the project

The backend users can log in on pages of the project instead of the backend login page (`/backend/login.html`), e.g.
in the layout of the frontend: `ActraBackend::createLogin()` gives the steps of the login as `BackendLogin` for any
route with a session. The login is the same as on the backend pages (they use it too): login code by email, rate limit,
send limit, logged attempts, the code bound to the browser session that requested it.

| `BackendLogin::…`                            | Result                                                                       |
|:---------------------------------------------|:-----------------------------------------------------------------------------|
| `requestCode(email:)`                        | `SENT` (also for unknown or rejected addresses), `RATE_LIMITED`              |
| `requestCodeWithPassword(email:, password:)` | `CODE_SENT`, `CREDENTIALS_INVALID`, `RATE_LIMITED`                           |
| `logInWithCode(code:)`                       | `LOGGED_IN`, `INVALID` (wrong, expired, used, other session), `RATE_LIMITED` |
| `getCurrentUser()`                           | `?MyAuthUser` (`null` also outside the user's IP whitelist)                  |
| `logOut()`                                   | Ends the login of the session (shared login: on all hosts)                   |
| `findReturnPath()`                           | The validated local path of `?returnTo=`, `null` without one                 |
| `checkSharedLogin()`                         | Shared login, site: the silent check at the login host                       |
| `redirectAfterLogin(…)`                      | After the login: push of a shared login, then the next page                  |
| `redirectLoggedInUser(…)`                    | A visitor logged in already: the next page, without push                     |

A user with a password gets no code with `requestCode()` (answered with `SENT`, logged as `ERROR_NO_PASSWORD`): log
in with `requestCodeWithPassword()`, which sends the code as second factor, then `logInWithCode()`. Without password
login (`ActraBackendSettings::$passwordLogin: false`, [users.md](users.md#login-by-code-only)) every user gets the
code with `requestCode()`, and `requestCodeWithPassword()` verifies no password (`CREDENTIALS_INVALID`). The texts
of the backend in the language of the request are in `$login->context->messages` (`auth`, `common`).
`BackendLogin::createNextStepUri(path:, returnPath:, loginRequestId:)` adds the return path (and the login request of a
site, see below) to the path of the next step.

## Login target

Send visitors without login (yuf's `UnauthorizedAccessRightException`, also on backend pages) to the page of the
project; they come back to the requested page afterwards:

```php
$actraBackend->configure(app: $app, loginTarget: LoginTarget::local(path: '/login.html'))->run();
```

Without `loginTarget:` it is the login page of the backend, which stays available either way. With `Core`: pass it as
`RouteCollection(loginTarget:)`.

## Shared login: the visitor stays on the site

Sites on one server can share the login of one login host while the visitor logs in on the login page of the site, in
its language and brand (yuf's `SharedLogin`, "Shared login" in yuf's `docs/session-and-login.md`). The visitor never
sees a page of the login host, only invisible redirects over the hand-over page of the backend
(`/backend/loginShared.html`, `BackendPaths::loginShared()`; the backend route is needed on every host):

- **Push:** after the correct code on the site, `redirectAfterLogin()` passes the login to the login host and returns
  to the requested page (site → login host → site → login host → site). The response to the code form stays on the
  site (see "Forms and CSP" below).
- **Silent check:** a site without login asks the login host whether the visitor is logged in there, at every GET of
  its login page (`checkSharedLogin()`) and of pages that need a login (`createSharedLoginTarget()`), never on other
  pages. Logged in there: the visitor is logged in on the site and returns to the requested page; otherwise the login
  page of the site shows its form, marked with `loginChecked=1`, which makes no further check (no loop).
- **Logout everywhere:** every login gets a shared login ID in the session; `logOut()` (also the backend page
  `logout`) ends it, every host logs out at its next request with a login.

The login host and the sites share a directory, outside the document roots and writable only by the user of the web
server: whoever can write it can log in on every site. The subject is the user ID, so all hosts share the user
database (`ActraBackend::create(connectDb:)`). After every login the session cookie is sent as `SameSite=Lax`
(`redirectAfterLogin()`, the hand-over page), so the hosts see the login on a request that comes from another host.

```php
// Every host: the same directory; the longest session of all hosts (an ended login is remembered that long)
$sharedLogin = new SharedLogin(
    directory: '/var/www/shared/login-hand-over',
    loginLifetimeInSeconds: 86400,
    clock: new SystemClock(),
);

// The login host (login.example.com): the sites it serves
new ActraBackendSettings(/* … */, loginHandOver: null, sharedLogin: new SharedLoginSettings(
    sharedLogin: $sharedLogin,
    allowedHosts: ['site-a.example.com', 'www.example.net'],
    site: null,
));

// A site (site-a.example.com): its login page, the hand-over pages of the site and of the login host
new ActraBackendSettings(/* … */, loginHandOver: null, sharedLogin: new SharedLoginSettings(
    sharedLogin: $sharedLogin,
    allowedHosts: [],
    site: new SharedLoginSite(
        loginPath: '/login.html',
        handOverPath: '/backend/loginShared.html',
        loginHostUrl: 'https://login.example.com/backend/loginShared.html',
    ),
));
// Pages that need a login check at the login host first, then go to the login page of the site
$actraBackend->configure(app: $app, loginTarget: $actraBackend->createSharedLoginTarget(
    rateLimiter: $app->getRateLimiter(),
))->run();
```

The login pages of the backend use the same flow. A refused step leads to the login page of the site; on the login
host a bad step is refused (`UnauthorizedException`). Refused steps are mostly link and mail scanners, double clicks
or the back button: a single one goes to `error_log()` only. A client IP with 10 refused steps within 1 hour writes one
message to the logger (`ActraBackend::create(logger:)`), once per hour; `refusedStepAlarm:` of `SharedLoginSettings`
(a yuf `RateLimit`) changes the limit. They are counted with the `RateLimiter` of `loginRateLimit:` (no alarm
without it). A refused request without the browser cookie of the shared login (bots that drop cookies) is logged but
not counted. A user who may not log in on a host (inactive, IP whitelist) is not logged in there. The global IP
whitelist of the backend applies to the hand-over page, as to every backend page.

The one-way hand-over below (the login page of the login host) keeps working; to migrate, replace
`loginHandOver:` and `createRemoteLoginTarget()` by `sharedLogin:` and `createSharedLoginTarget()` on all hosts.

### Forms and CSP

yuf's default Content Security Policy has `form-action 'self'`, and browsers apply it to every redirect that follows a
form, also to the later redirects of the chain: a response to a form must never lead to another host by redirects.
`redirectAfterLogin()` therefore redirects the response to a login form (POST) to the hand-over page of its own host
(`/backend/loginShared.html?loginContinue=<ID>`, the URL stored in the session, shown once). That page continues to
the other host with `<meta http-equiv="refresh">` and shows a link in case the browser does not refresh; the refresh
is a new navigation, outside the CSP of the form. The same applies to the one-way hand-over below. Silent checks and
a visitor who is logged in already (GET) are redirected at once. No CSP change is needed in the project.

- Login pages of the project call `redirectAfterLogin()` after the code form and never redirect to another host
  themselves.
- A project with own page templates (`ActraBackend::create(templateDirectory:)`) adds the refresh to the head of its
  `authentication.html`, as in `src/view/backend/templates/authentication.html` (`refreshUrl`); without it the visitor
  continues with the link.

## One login host for several sites

Sites on one server can share the login page of one host (yuf's `LoginHandOver`, "Login on another host" in yuf's
`docs/session-and-login.md`). The login host and the sites share a directory, outside the document roots and writable
only by the user of the web server: whoever can write it can log in on every site. The URLs carry only random IDs; the
requested page stays on the site. The subject of the hand-over is the user ID, so all hosts share the user database
(`ActraBackend::create(connectDb:)`).

```php
$loginHandOver = new LoginHandOver(
    directory: '/var/www/shared/login-hand-over',
    clock: new SystemClock(),
);

// The login host: the sites it logs in
new ActraBackendSettings(/* … */, loginHandOver: new LoginHandOverSettings(
    loginHandOver: $loginHandOver,
    allowedHosts: ['site-a.example.com', 'www.example.net'],
));

// Every site: no allowed hosts, visitors without login go to the login host
new ActraBackendSettings(/* … */, loginHandOver: new LoginHandOverSettings(
    loginHandOver: $loginHandOver,
    allowedHosts: [],
));
$actraBackend->configure(
    app: $app,
    loginTarget: $actraBackend->createRemoteLoginTarget(
        url: 'https://login.example.net/backend/login.html',
        rateLimiter: $app->getRateLimiter(),
    ),
)->run();
```

1. **Site:** a visitor without login is redirected to the login page with `?loginRequest=<ID>`.
2. **Login host:** the backend login pages carry the request through all steps (password, code) in a hidden field
   (only on a login host; checked with `BackendLogin::findLoginRequest()`). After the login they continue to the
   hand-over page of the site (`redirectAfterLogin()`, over the hand-over page of the login host, see "Forms and CSP"
   above); a user who is logged in on the login host already is sent there at once. Without a valid request
   (unknown, expired, used, other browser, host not allowed) the login stays local.
3. **Site:** the hand-over page of the backend (`/backend/loginTicket.html`, `BackendPaths::loginTicket()`) redeems the
   ticket (`BackendLogin::logInWithTicket()`, logged as `SUCCESSFUL_SSO_LOGIN`) and redirects to the requested page,
   with the session cookie as `SameSite=Lax` for this response (the browser comes from another site). Without a valid
   ticket it shows a link to the login page of the backend on the site, no redirect.

A login page of the project on the login host does the same with `BackendLogin`: `LoginForm` and `LoginTokenForm` keep
the request (`getLoginRequestId()`), `BackendLogin::createNextStepUri()` passes it to the next step, and after the login
`$login->redirectAfterLogin(myAuthUser:, loginRequestId:, returnPath:)` continues to the site (without a valid request:
a normal login). The
global IP whitelist of the backend applies to the hand-over page, as to every backend page.

## Example: email page and code page

`LoginForm` and `LoginTokenForm` render yuf's form markup (`form`, `dl`, `div.form-control`) with the texts of the
backend and keep the requested page in a hidden field (forms post to `?<form name>`, which drops the query). The views
get the `ActraBackend` through yuf's `ClassNameViewFactory` (`create:` closure, yuf's `docs/views.md`). The same code
works with and without a shared login: `checkSharedLogin()` does nothing without one, `redirectAfterLogin()` pushes
the login only on a site.

```php
// app/view/frontend/php/login.php: the email address
final class login extends BaseView
{
    public function __construct(ViewContext $context, private readonly ActraBackend $actraBackend)
    {
        parent::__construct(
            context: $context,
            requiredViewGroupName: 'frontend',
            ipWhitelist: [],
            authUser: null,
            requiredAccessRights: AccessRightCollection::createEmpty(),
            inputParameterCollection: new InputParameterCollection(),
        );
    }

    public function execute(): void
    {
        $login = $this->actraBackend->createLogin(viewContext: $this->context);
        if ($login->getCurrentUser() !== null) {
            $this->redirect(uri: $login->findReturnPath() ?? '/');
        }
        // Shared login, site: logged in on the login host? (at every GET without login, invisible redirects)
        $login->checkSharedLogin();
        $loginForm = new LoginForm(login: $login);
        if ($loginForm->process()) {
            $this->redirect(uri: BackendLogin::createNextStepUri(
                path: '/login_code.html',
                returnPath: $loginForm->getReturnPath(),
                loginRequestId: $loginForm->getLoginRequestId(),
            ));
        }
        // yuf renders the content file login.html in the layout of the project
        $this->getHtmlDocument()->replacements->addHtml(identifier: 'form', html: $loginForm->render());
    }

    private function redirect(string $uri): never
    {
        HttpResponse::redirectAndExit(
            relativeOrAbsoluteUri: $uri,
            httpRequest: $this->context->httpRequest,
            responseSender: $this->context->responseSender,
        );
    }
}
```

```php
// app/view/frontend/php/login_code.php: the code; same constructor
public function execute(): void
{
    $login = $this->actraBackend->createLogin(viewContext: $this->context);
    $loginTokenForm = new LoginTokenForm(login: $login);
    $myAuthUser = $loginTokenForm->process();
    if ($myAuthUser !== null) {
        // Push of a shared login (site), then the validated local path: a frontend or a backend page
        $login->redirectAfterLogin(
            myAuthUser: $myAuthUser,
            loginRequestId: $loginTokenForm->getLoginRequestId(),
            returnPath: $loginTokenForm->getReturnPath() ?? '/',
        );
    }
    $this->getHtmlDocument()->replacements->addHtml(identifier: 'form', html: $loginTokenForm->render());
}
```

Never redirect to the raw `returnTo` value: use `getReturnPath()` or `findReturnPath()` (open redirect).

Pages of the project that need a login pass the user to `BaseView` (`authUser: $login->getCurrentUser()`) with their
required rights; without login they redirect to the login path.

With own form markup, call the steps of `BackendLogin` directly and keep the requested page yourself: a hidden field
`returnTo`, checked with yuf's `LoginRedirect::isLocalPath()`. Answer `SENT` and `RATE_LIMITED` with different texts
only; never tell whether an address exists.
