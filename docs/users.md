# Users and API keys

## User Deletion Handler

When a backend user is deleted, the library removes its own user-related records first and then deletes the row from
`auth_users`. Projects that store additional foreign-key references to `auth_users.id` can register a delete handler to
remove or update their project-specific records before the user itself is deleted.

In the consuming project, pass the handler in the settings of `ActraBackend::create()`:

```php
use actra\backend\libs\auth\UserDeleteHandler;
use actra\backend\libs\db\BackendRepositories;

final class ProjectUserDeleteHandler implements UserDeleteHandler {
    public function beforeDeleteUser(int $userId, BackendRepositories $repositories): void {
        $projectRepositories = new ProjectRepositories(backend: $repositories);
        $projectRepositories->userProfiles()->deleteByUserId(userId: $userId);
        $projectRepositories->userSettings()->deleteByUserId(userId: $userId);
    }
}
new ActraBackendSettings(
    ...
    userDeleteHandler: new ProjectUserDeleteHandler(),
);
```

The delete handler is executed inside the same database transaction as the built-in user cleanup and before `auth_users`
is deleted. `$repositories` are the repositories of that transaction: run every query of the handler on
`$repositories->db()` or on project repositories built from it, never on another connection. If the handler throws an
exception, the transaction is rolled back and the user is not deleted.

For simple database relations, projects can alternatively use foreign keys with `ON DELETE CASCADE` or
`ON DELETE SET NULL`, depending on whether related rows should be removed or preserved without the user reference.

## Rights of users who manage users

The right `manage_users` gives full control: a user with it manages all users and grants every group, also to their
own account (restricted by a `UserScope`, see below). Give it only to administrators. Nobody can deactivate or delete their own account, and the last active
user with `manage_users` keeps it. Deactivating a user ends the user's sessions and deletes the open tokens and the API
key; changing the email address ends the sessions and open tokens.

"Impersonate user" and "Cancel session change" act with one click (`userImpersonate-{ID}.html`,
`userImpersonateEnd.html`); their links carry a token for their path (an HMAC with the CSRF token of the session,
`CsrfLinkToken`), without it the pages answer 404. An
impersonation ends as soon as the impersonating user no longer manages users (deactivated, right removed).

After the login without requested page, on the backend path itself and after "Impersonate user", a user gets the
first page of the backend navigation the user may see. A user without a page in the backend (e.g. a member who only
uses the website) gets `ActraBackendSettings::$noBackendPagePath` instead (a local path outside the backend, by
default `/`; `ActraBackend::create()` refuses a path into the backend, and a backend on the path `/` answers such users
with 401). The user scope of the user applies to the rights, as on every backend page. Pages outside the backend show
the link "Cancel session change" themselves:
`$actraBackend->getCancelSessionChangeHref(viewContext: $viewContext)` returns it during an impersonation (with the
token of its path), otherwise `null`. Pages that show it must not be cached for other visitors (`Cache-Control:
private, no-store`).

Users who manage users can impersonate every user they manage, also members who only use the website, and act there
in their name (personal data, forms). Give the right to manage users only to people who need it.

## Restricting user management (multi-tenant)

In a project with several tenants on one installation, `ActraBackendSettings::$userScope` (required, `null`: every
user with `manage_users` manages all users) restricts the built-in user management to the users an actor may manage.
The actor is the logged-in user, during a session change the impersonated user. For an actor that
`UserScope::restrictsActor()` restricts:

- Every page of a user (`user`, `userMod`, `userDelete`, `userInvite`, `userImpersonate`, `userGenerateApiKey`,
  `userRemoveApiKey`, `tokens-{ID}`, `visits-{ID}`) answers 404 for a user outside the scope, for GET and POST, like
  an unknown ID. `UserController::deleteUser()` throws a `NotFoundException` as well.
- A user of the scope with a group outside `filterGroups()`, with a right the actor does not have, or who manages
  users without being restricted by the scope (`restrictsActor()` returns `false` for this user) is shown, but cannot
  be changed, invited, impersonated or deleted, and gets no API key from the actor: these pages answer 404 and the
  user page shows no actions (`UserScopeGuard::mayManageUser()`).
- The lists of users, tokens, visits, notifications (by sender) and notification recipients show the users of the
  scope only. Logins without user (unknown email address) are not shown.
- Group filters offer the groups of `filterGroups()` only. The group pickers of the user forms offer only those of
  them whose rights the actor has (`UserScopeGuard::assignableGroups()`); another posted group is an invalid input.
  Saving a user keeps the groups the actor does not see.
- The audit log shows the entries about the users of the scope. Actors and impersonating users outside the scope are
  shown without name and IP address, and the search does not cover these columns.
- A new user is linked with `afterUserCreated()` in the transaction that creates it; an exception rolls it back.
- The last active user with `manage_users` is counted within the scope.
- A notification reaches the active users of the group within the scope.
- "Sent emails" answers 404 and is not in the navigation: the log has no user column.

Email addresses stay unique on the installation: adding or changing a user to an address of another tenant shows
`CommonMessages::$emailAlreadyInUse`, which tells that the address exists. Projects build the settings per request,
so a scope may hold the tenant ID. `restrictUserQuery()` adds WHERE parts with bound parameters only; the library
never builds SQL from it. Keep the methods cheap: `restrictsActor()` runs once per request, `restrictUserQuery()` once
per query.

```php
final readonly class TenantUserScope implements UserScope
{
    /** @param list<int> $groupIds The groups of tenants, never the platform groups */
    public function __construct(private int $tenantId, private array $groupIds) {}

    public function restrictsActor(MyAuthUser $actor): bool
    {
        // Platform administrators manage all users
        return !$actor->dbAuthUser->accessRightCollection->hasAccessRight(accessRight: 'manage_tenants');
    }

    public function restrictUserQuery(DbQuery $dbQuery, string $userIdColumn, MyAuthUser $actor): void
    {
        $dbQuery->addWherePart(
            wherePart: $userIdColumn . ' IN (SELECT user_id FROM tenant_user WHERE tenant_id=?)',
            parameters: [$this->tenantId],
        );
    }

    public function containsUser(int $userId, MyAuthUser $actor): bool
    {
        return $this->db->selectRow(/* SELECT 1 FROM tenant_user WHERE tenant_id=? AND user_id=? */) !== null;
    }

    public function filterGroups(DbAuthGroupCollection $groups, MyAuthUser $actor): DbAuthGroupCollection
    {
        $filtered = new DbAuthGroupCollection();
        foreach ($groups->items as $group) {
            if (in_array(needle: $group->id, haystack: $this->groupIds, strict: true)) {
                $filtered->add(dbAuthGroup: $group);
            }
        }

        return $filtered;
    }

    public function afterUserCreated(int $userId, MyAuthUser $actor, BackendRepositories $repositories): void
    {
        $repositories->db()->execute(
            sql: 'INSERT INTO tenant_user SET tenant_id=?, user_id=?',
            parameters: [$this->tenantId, $userId],
        );
    }
}
```

Remove the link rows with `ON DELETE CASCADE` on `tenant_user.user_id` or a `UserDeleteHandler`.

## IP whitelists

The IP whitelist of the settings (`ActraBackendSettings::$ipWhitelist`) applies to every backend page; the whitelist of
a user applies in addition after the login (both must match if both are set). In an impersonation the whitelist of the
impersonating user applies. Behind a reverse proxy, let the web server set the client address (yuf's `docs/setup.md`).

## Login codes, password reset links and lock-out

Login codes have 6 characters and are valid only in the browser session that requested them, password reset links
have 22 letters and digits; both expire after 15 minutes and can be used once. Only their SHA-256 hash is stored, in
the database and in the session; the token log does not show them. A new password (reset or profile) ends the other
sessions and the open tokens of the user.

Wrong passwords are counted per user (`maxAllowedLoginAttempts`, also for the current password in the profile). At the
limit the user is locked until a new password is set with a reset link; a successful login does not reset the counter.
Without password login (below) the counter is ignored. Wrong login codes are counted per browser session and per
client IP address ([Login rate limit](#login-rate-limit)) either way.

## Login by code only

`passwordLogin: false` turns the passwords off; every user logs in with the login code by email:

```php
new ActraBackendSettings(
    // …
    passwordLogin: false, // Default true: a password is optional, the code always possible
);
```

- The password pages answer 404 (`BackendPaths::PASSWORD_FILE_TITLES`: password login, password forgotten and reset,
  create, change and remove in the profile), also for a sent form; the profile and the login pages link to none.
- Stored passwords and the counter of wrong passwords have no effect: `BackendLogin::requestCode()` sends the code to
  a user with a password (same checks as for every user: active, rights, IP whitelist, rate limit, send limit), and
  `requestCodeWithPassword()` verifies no password (`CREDENTIALS_INVALID`, logged as
  `ERROR_NO_PASSWORD_LOGIN_ACTIVE`, no code sent).
- Both stay in the database, so turning passwords on again restores them (and the lock-out at the limit). To remove
  them: `UPDATE auth_users SET password_salt = NULL, password_hash = NULL, wrong_login_attempts = 0;`

## Send limit of login codes and reset links

The backend sends at most 5 login codes and at most 5 password reset links per user within 15 minutes, and at most
30 of each within 24 hours (`maxTokensPerDay:`), so a known address cannot be flooded with mails (counted and created
under a lock of the user row, so parallel requests do not exceed it). Above the limit, the forms answer as before (they do not reveal whether an address exists) but send
nothing; a code sent before stays valid in the browser session it was requested in until it expires.

Before that, the tokens of one type are counted per user and client IP address (IPv6 per /64; default 3 per 15
minutes and 10 per day, `clientLimits:`), with the `RateLimiter` and fail mode of `loginRateLimit:` (no such limit
without it). A request above it sends nothing either and uses up nothing of the user's budget, so a stranger alone
cannot use up the codes of a user.

Requests from an address (IPv6 per /64) from which the user logged in successfully within the last 90 days
(`knownClientDays:`, from the login log `auth_logins`) skip the user's budget (window and day), the per-client limits
still apply: others who use up the budget from their addresses cannot block the codes of the user at the user's usual
places. Keep `LogRetention::$loginDays` at least as long. Change the limits or turn them off in the settings:

```php
new ActraBackendSettings(
    // …
    tokenSendLimit: new TokenSendLimit(
        maxTokens: 3,
        withinMinutes: 30,
        maxTokensPerDay: 20,
        clientLimits: [new RateLimit(maxHits: 2, windowSeconds: 900)], // []: none per client
        knownClientDays: 30, // null: no exception for known addresses
    ), // null: no limit
);
```

## Login rate limit

The setting `loginRateLimit:` (required, `null` as explicit opt-out; see
[README.md](../README.md#basic-initialization)) limits with yuf's `LoginRateLimit`
([rate-limiting.md](https://github.com/Actra-AG/yuf/blob/main/docs/rate-limiting.md)):

- Counted per client IP address (default 20 per 15 minutes and 100 per day), then per email address (default 10 per
  15 minutes; `clientLimits:` and `accountLimits:` of `LoginRateLimit` change them): every password login, login
  code request and password reset request.
- Every entered login code is counted per client IP address, separately (default 30 per hour; `codeLimits:` of
  `LoginRateLimit`), across all sessions and codes, before the code is checked; a right code costs one attempt too.
  Above the limit the code is not checked (not even a right one) and the form shows `AuthMessages::$tooManyAttempts`
  (`LoginCodeResultEnum::RATE_LIMITED`). Wrong codes are logged as "wrong code" (`AuthResultEnum::ERROR_WRONG_CODE`)
  with the user the session's code was sent to (none for a session without code), also without `loginRateLimit:`;
  the code itself is never logged. The limit of wrong codes per session (`maxAllowedLoginAttempts`) stays.
- Unknown addresses are counted like registered ones. A blocked request shows `AuthMessages::$tooManyAttempts`,
  whether the address exists or not; nothing is checked, counted or sent. Blocked logins and code requests are
  logged with the result "rate limited" (`AuthResultEnum::ERROR_RATE_LIMITED`, page "Visits").
- `failMode: RateLimitFailModeEnum::CLOSED` is recommended: if the directory is not writable, the requests are
  blocked and the error is logged with the `Logger`. Use a directory on a local file system that the web server does
  not serve (e.g. `$core->cacheDirectory . 'rateLimit'`) and a secret of at least 32 bytes (`rateLimit.secret` in
  `.env.php`); changing it resets the counters.
- The lock-out (wrong passwords per user, only with password login) and the send limit stay the protection against
  slow guessing and floods of one address.

## API Key Authentication

API-key functionality is optional and must be enabled through `ActraBackendSettings`:

```php
new ActraBackendSettings(
    ...
    hasApi: true
);
```

Users with management access can generate and remove the API keys of a user on the user detail page. Logged-in users
can also manage their own API keys on their profile page.

A user can have several keys (at most `DbAuthApiKeyRepository::MAX_KEYS_PER_USER`, 10), e.g. one per client. Each key
has a name and its own rights (table `auth_api_key_rights`): on the confirmation page only the rights of the user are
offered, none is ticked, and at least one must be chosen. A request with the key has only the rights of the key that
its user still has: a right the user loses is gone from the key at once, a right the user gets later is not added.
A key whose user has none of its rights left is refused (audit reason `no_rights`). Removing a key leaves the others
valid.

By default (`apiKeyIpPolicy: ApiKeyIpPolicyEnum::WHITELIST_REQUIRED`), API keys can only be generated if an IP
whitelist is configured for the user, and they work only from an address of this whitelist. If a user has API keys,
the user's IP whitelist cannot be emptied until they have been removed.

Clients with changing addresses (e.g. office PCs) need `apiKeyIpPolicy: ApiKeyIpPolicyEnum::WHITELIST_OPTIONAL`: keys
are also generated for users without whitelist and work from any address, the whitelist can be emptied while a key
exists, and the whitelist fields say so (`CommonMessages::$apiKeyWithoutIpWhitelistInfo`). A user's non-empty whitelist
is still enforced. Such a key is a bearer secret: use HTTPS only, rotate keys, and give each client its own key with only
the rights it needs. Switching back to
`WHITELIST_REQUIRED` refuses the existing keys of users without whitelist; no data changes.
Generated keys are shown only once and stored as SHA-256 hash of the random secret (yuf's `SecretTokenHash`, fast
enough for every API request). The backend limits the API requests per client IP address before the key is checked
(`ActraBackendSettings::$apiClientLimits`, default 600 per minute, with the rate limiter of `loginRateLimit`), and
writes refused requests and key changes to the audit log (page `auditLog`). A key may get a "valid until" date on its
confirmation page; `ActraBackendSettings::$apiKeyValidDays` makes it required, limits it to that many days and
prefills it (`null`: no expiry by default). The user and profile pages show the expiry and the last use (stored at
most once per hour).

Generating and removing a key run only on POST, through the confirmation pages `userGenerateApiKey-{ID}.html`,
`userRemoveApiKey-{ID}-{public ID}.html`, `profileGenerateApiKey.html` and `profileRemoveApiKey-{public ID}.html` (see
"Confirmation Dialog for Destructive Actions"). After generating, the new key is kept in the session until the user or
profile page has shown it once.

API clients should send the generated key as a bearer token:

```http
Authorization: Bearer api_key_<public-id>_<secret>
```

To authenticate the request, pass it to the backend (in a view: `$this->context->httpRequest`) and check the rights of
the endpoint with the returned user (it has the rights of the key, see above). Never check the token yourself (e.g.
with `DbAuthApiKeyRepository::findByBearer()`): that skips the rights of the key, the expiry, the limit per client IP
and the audit log.

```php
$myAuthUser = $actraBackend->authenticateBearerOrThrow(httpRequest: $this->context->httpRequest);
$orderRights = AccessRightCollection::createFromStringArray(input: ['orders']);
if (!$myAuthUser->hasOneOfRights(accessRightCollection: $orderRights)) {
    throw new UnauthorizedException();
}
```

An `UnauthorizedException` is thrown if the bearer token is missing, malformed, unknown or invalid, the API is off
(`hasApi: false`), the user is inactive or has no right, the user has none of the rights of the key left, or the request
does not come from the user's IP whitelist.

## Log of sent emails

Every mail of the mailer of the `MailerSettings` is written to the table `sent_emails`: time, sender, recipients (to,
cc, bcc) and subject, no content. Secrets in the subject are masked (`••••••`): the backend registers the login code of
its login code mail; project mails sent with `Mailer::sendTextMail(secrets: [$code])` (`$actraBackend->createMailer()`,
`BackendViewContext::$mailer`) do the same. The mail itself is unchanged. `ActraBackend::create()` attaches the log to
that mailer (yuf's `SentMailListener`), so it covers the mails of the backend (login codes, invitations, password reset
links, notifications) and every mail the project sends with that mailer, also in CLI scripts. One backend per mailer:
a second `ActraBackend` with the same mailer throws a `LogicException` (it would log every mail twice, without masking
its own login codes). A mailer of its own (not the one of the `MailerSettings`) is not logged.

**Privacy:** with `ActraBackend::fromApp()` the backend uses the one SMTP mailer of the `App` (`App::getSmtpMailer()`),
which the project uses too. The log then holds the sender, recipients and subject of every mail of the project (e.g.
contact forms, orders, newsletters), kept `LogRetention::$sentEmailDays` (90 days by default, deleted by
`purgeLogs()`), and every user with the right `view_sent_emails` sees them. Name this log in the privacy policy of the
project, grant the right sparingly, and keep personal data out of subjects where possible.

The page "Sent emails" (`sentEmails.html`, below "Users") lists them newest first and searches recipients, sender and
subject. It needs the right `view_sent_emails`, which the group "Administrator" of `db/data.sql` has.

An entry is written after the mail was handed over; a failed delivery is not logged. If the entry cannot be written
(database error), the error is logged with the logger of `ActraBackend::create(logger:)` (required:
`$app->getLogger()`, with `Core` `$core->createFileLogger()`; `null` as explicit opt-out writes it to PHP's
`error_log()`) and the mail counts as sent, so nobody sends it again. A mail sent inside an open transaction
of the backend's database connection is logged in that transaction. Old entries are deleted by the daily
`$actraBackend->purgeLogs()` (see [README.md](../README.md)).
