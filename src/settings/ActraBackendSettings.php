<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\settings;

use actra\backend\i18n\BackendMessages;
use actra\backend\libs\auth\UserDeleteHandler;
use actra\backend\libs\auth\UserScope;
use actra\yuf\auth\LoginRateLimit;
use actra\yuf\core\LoginRedirect;
use actra\yuf\security\RateLimit;
use InvalidArgumentException;

final readonly class ActraBackendSettings
{
    /**
     * @param list<string> $ipWhitelist
     * @param list<string> $javaScriptPaths
     * @param list<string> $stylesPaths
     * @param string $backendName The name of the backend in the page header and the page title; plain text
     * @param string $frontendHref The link to the website in the page footer: an http(s) URL or a path starting with
     *     `/` (`FooterLink::isAllowedHref()`), `''` for none; its text is `LayoutMessages::$frontendLink` in the
     *     language of the request
     * @param ?LoginRateLimit $loginRateLimit Limits the logins, password verifications and login code requests per
     *     client IP address and email address, and the entered login codes per client IP address (yuf's
     *     `Authenticator`); `null` as explicit opt-out
     * @param list<RateLimit> $apiClientLimits The API requests with a bearer token per client IP address, counted
     *     before the key is checked, with the `RateLimiter` and fail mode of `$loginRateLimit` (no limit without it);
     *     by default 600 per minute
     * @param ?int $apiKeyValidDays The longest validity of a new API key in days (and its default on the confirmation
     *     page), `null` for keys without expiry by default
     * @param ApiKeyIpPolicyEnum $apiKeyIpPolicy `WHITELIST_OPTIONAL`: API keys also work without IP whitelist of their
     *     user, from any address (`docs/users.md`)
     * @param array<string, BackendMessages> $messages Own texts by language code (`ActraBackend::getMessages()`); a
     *     language without entry gets `BackendMessages::forLanguageCode()`
     * @param ?BackendNavigation $projectNavigation Adds the project's navigation items in the language of the request
     * @param ?PageNoticeProvider $pageNoticeProvider Notices above the content of every page after login
     *     (`docs/views.md`)
     * @param ?UserDeleteHandler $userDeleteHandler Deletes the project's data of a user before the user is deleted
     * @param ?LoginHandOverSettings $loginHandOver The login on another host of the same server (login host and
     *     sites, `docs/login.md`); `null` as explicit opt-out: the login stays on the host
     * @param ?SharedLoginSettings $sharedLogin The login of a site on its own login page, shared with the login host
     *     and its other sites (`docs/login.md`); `null` as explicit opt-out
     * @param ?BackendFooterLinks $footerLinks Further links of the page footer (imprint, privacy policy) in the
     *     language of the request, after the link to the website (`docs/views.md`); `null` as explicit opt-out
     * @param ?UserScope $userScope Restricts the built-in user management to the users an actor may manage
     *     (multi-tenant projects, `docs/users.md`); `null` as explicit opt-out: every user with the right to manage
     *     users manages all users
     * @param ?TokenSendLimit $tokenSendLimit Limits the login codes and password reset links per user; `null` turns
     *     the limit off
     * @param LogRetention $logRetention How long `ActraBackend::purgeLogs()` keeps the entries of the logs
     * @param bool $passwordLogin `false`: users log in with the login code by email only. The password pages answer
     *     404 (`BackendPaths::PASSWORD_FILE_TITLES`), no page links to them, and stored passwords and the counter of
     *     wrong passwords have no effect (they stay in the database)
     * @param string $noBackendPagePath The page for a logged-in user without a page in the backend (e.g. a member who
     *     only uses the website) instead of the first page of the navigation: after the login without requested page,
     *     on the backend path itself and after "Impersonate user"; a local path (`LoginRedirect::isLocalPath()`), by
     *     default the home page of the site (`docs/users.md`)
     * @throws InvalidArgumentException for a `frontendHref` that `FooterLink::isAllowedHref()` refuses, an
     *     `apiKeyValidDays` below 1, or a `noBackendPagePath` that is no local path
     */
    public function __construct(
        public array $ipWhitelist,
        public string $backendName,
        public array $javaScriptPaths,
        public array $stylesPaths,
        public ?LoginRateLimit $loginRateLimit,
        public ?LoginHandOverSettings $loginHandOver,
        public ?SharedLoginSettings $sharedLogin,
        public ?BackendFooterLinks $footerLinks,
        public ?UserScope $userScope,
        public int $maxAllowedLoginAttempts = 5,
        public string $frontendHref = '',
        public bool $hasApi = false,
        public ApiKeyIpPolicyEnum $apiKeyIpPolicy = ApiKeyIpPolicyEnum::WHITELIST_REQUIRED,
        public array $apiClientLimits = [new RateLimit(maxHits: 600, windowSeconds: 60)],
        public ?int $apiKeyValidDays = null,
        public array $messages = [],
        public ?BackendNavigation $projectNavigation = null,
        public ?PageNoticeProvider $pageNoticeProvider = null,
        public ?UserDeleteHandler $userDeleteHandler = null,
        public ?TokenSendLimit $tokenSendLimit = new TokenSendLimit(),
        public bool $passwordLogin = true,
        public LogRetention $logRetention = new LogRetention(),
        public string $noBackendPagePath = '/',
    ) {
        if ($apiKeyValidDays !== null && $apiKeyValidDays < 1) {
            throw new InvalidArgumentException(message: 'apiKeyValidDays must be at least 1.');
        }
        if ($frontendHref !== '' && !FooterLink::isAllowedHref(href: $frontendHref)) {
            throw new InvalidArgumentException(
                message: 'frontendHref must be an http(s) URL or a path starting with "/": ' . $frontendHref,
            );
        }
        if (!LoginRedirect::isLocalPath(uri: $noBackendPagePath)) {
            throw new InvalidArgumentException(
                message: 'noBackendPagePath must be a local path: ' . $noBackendPagePath,
            );
        }
    }

    /**
     * A copy with the given login rate limit (`ActraBackend::fromApp()`: that of the `App`)
     */
    public function withLoginRateLimit(LoginRateLimit $loginRateLimit): ActraBackendSettings
    {
        return clone($this, ['loginRateLimit' => $loginRateLimit]);
    }
}
