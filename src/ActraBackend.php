<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend;

use actra\backend\i18n\BackendMessages;
use actra\backend\libs\audit\ApiAuthFailureEnum;
use actra\backend\libs\audit\AuditDetailEnum;
use actra\backend\libs\audit\AuditLog;
use actra\backend\libs\auth\BackendLogin;
use actra\backend\libs\auth\MyAuthUser;
use actra\backend\libs\auth\ProfileLanguageProvider;
use actra\backend\libs\auth\SharedLoginSession;
use actra\backend\libs\auth\UserController;
use actra\backend\libs\auth\UserScopeGuard;
use actra\backend\libs\common\CsrfLinkToken;
use actra\backend\libs\common\DateFormatter;
use actra\backend\libs\db\BackendRepositories;
use actra\backend\libs\db\ClientData;
use actra\backend\libs\email\Mailer;
use actra\backend\libs\email\SentEmailLogger;
use actra\backend\libs\email\SentEmailSecrets;
use actra\backend\settings\ActraBackendSettings;
use actra\backend\settings\MailerSettings;
use actra\backend\view\backend\php\auditLog as auditLogView;
use actra\backend\view\backend\php\loginShared;
use actra\backend\view\backend\php\notifications;
use actra\backend\view\backend\php\sentEmails;
use actra\backend\view\backend\php\tokens;
use actra\backend\view\backend\php\users;
use actra\backend\view\backend\php\visits;
use actra\yuf\App;
use actra\yuf\AppServiceProvider;
use actra\yuf\auth\AccessRightCollection;
use actra\yuf\auth\AuthSession;
use actra\yuf\auth\LoginRateLimit;
use actra\yuf\auth\SharedLogin;
use actra\yuf\clock\Clock;
use actra\yuf\clock\SystemClock;
use actra\yuf\Core;
use actra\yuf\core\ContentType;
use actra\yuf\core\HttpRequest;
use actra\yuf\core\HttpResponse;
use actra\yuf\core\HttpStatusCodeEnum;
use actra\yuf\core\Language;
use actra\yuf\core\LanguageCollection;
use actra\yuf\core\Logger;
use actra\yuf\core\LoginTarget;
use actra\yuf\core\NativeResponseSender;
use actra\yuf\core\RequestLanguageProvider;
use actra\yuf\core\ResponseSender;
use actra\yuf\core\Route;
use actra\yuf\core\ViewContext;
use actra\yuf\datacheck\validatorTypes\IpValidator;
use actra\yuf\db\FrameworkDb;
use actra\yuf\exception\UnauthorizedException;
use actra\yuf\html\HtmlDataObject;
use actra\yuf\html\HtmlDataObjectCollection;
use actra\yuf\html\HtmlText;
use actra\yuf\layout\NavigationItem;
use actra\yuf\layout\NavigationItemCollection;
use actra\yuf\mailer\AbstractMailer;
use actra\yuf\security\RateLimiter;
use actra\yuf\security\RateLimitFailModeEnum;
use actra\yuf\session\Session;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;
use UnexpectedValueException;
use WeakMap;

final class ActraBackend
{
    public const string RIGHT_BACKEND_ACCESS = 'backend_access';
    public const string RIGHT_MANAGE_USERS = 'manage_users';
    public const string RIGHT_VIEW_SENT_EMAILS = 'view_sent_emails';
    /**
     * The pages of the backend route that need no login (yuf's `publicFileTitles`): login, hand-over, password reset,
     * language switch and logout. Every other page needs a logged-in user before its view runs.
     *
     * @var list<string>
     */
    public const array PUBLIC_FILE_TITLES = [
        'language',
        'login',
        'loginPassword',
        'loginPasswordToken',
        loginShared::FILE_TITLE,
        'loginTicket',
        'loginToken',
        'logout',
        'passwordForgotten',
        'passwordForgottenRes',
        'passwordReset',
        'passwordResetRes',
    ];
    private const string NAVIGATION_SVG_PATH_USERS
        = 'M2 22C2 17.5817 5.58172 14 10 14C14.4183 14 18 17.5817 18 22H16C16 18.6863 13.3137 16 10 16'
        . 'C6.68629 16 4 18.6863 4 22H2ZM10 13C6.685 13 4 10.315 4 7C4 3.685 6.685 1 10 1'
        . 'C13.315 1 16 3.685 16 7C16 10.315 13.315 13 10 13ZM10 11C12.21 11 14 9.21 14 7C14 4.79 12.21 3 10 3'
        . 'C7.79 3 6 4.79 6 7C6 9.21 7.79 11 10 11ZM18.2837 14.7028C21.0644 15.9561 23 18.752 23 22H21'
        . 'C21 19.564 19.5483 17.4671 17.4628 16.5271L18.2837 14.7028ZM17.5962 3.41321'
        . 'C19.5944 4.23703 21 6.20361 21 8.5C21 11.3702 18.8042 13.7252 16 13.9776V11.9646'
        . 'C17.6967 11.7222 19 10.264 19 8.5C19 7.11935 18.2016 5.92603 17.041 5.35635L17.5962 3.41321Z';
    public readonly BackendPaths $paths;
    private ?BackendRepositories $repositories = null;
    /** The secrets of the mail being sent, shared by the mailers and the log of sent emails */
    private readonly SentEmailSecrets $sentEmailSecrets;
    /**
     * The mailers that already write to the log of sent emails: one backend per mailer
     *
     * @var ?WeakMap<AbstractMailer, true>
     */
    private static ?WeakMap $loggedMailers = null;
    /** @var array<string, BackendMessages> The texts per language code, created on first use */
    private array $messages = [];

    /**
     * @param string $path The path of the backend route
     * @param Closure(): FrameworkDb $connectDb
     */
    private function __construct(
        public readonly string $path,
        public readonly string $viewGroup,
        public readonly string $defaultFileTitle,
        public readonly LanguageCollection $languages,
        public readonly ActraBackendSettings $actraBackendSettings,
        private readonly Closure $connectDb,
        public readonly MailerSettings $mailerSettings,
        public readonly string $templateDirectory,
        private readonly ?Logger $logger,
    ) {
        $this->paths = new BackendPaths(path: $path);
        $this->sentEmailSecrets = new SentEmailSecrets();
    }

    /**
     * Creates the backend under `$path`: one route for the pages of the backend (login, users, profile, …) and the
     * project views of `$viewGroup` (`app/view/backend/php/orders.php`), one path for all languages. A project view
     * with the name of a page of the backend replaces that page (see `BackendViewFactory`). Every request gets the
     * language of the user's profile, else of the session (language switcher), of the browser or the first language
     * (yuf's `RequestLanguageResolver`). Add the route with `configure()` (yuf's `App`) or `createRoutes()` (`Core`).
     *
     * @param string $path The path of the backend, e.g. `/` (an application that is only a backend) or `/backend/`
     * @param string $viewGroup The view group of the project views on the backend route (directory and namespace)
     * @param string $defaultFileTitle The page of the path itself (`/backend/`): the login page of the backend, or a
     *     page of the project (the login page is then `login.html`)
     * @param LanguageCollection $languages The languages of the application: `$app->core->availableLanguages` (`App`
     *     adds its languages when it runs) or `$core->availableLanguages`
     * @param Closure(): FrameworkDb $connectDb Returns the connection to the database of the backend tables, called once
     *     on first use: the project's own connection (one per request for project and backend, e.g.
     *     `static fn(): FrameworkDb => $db`) or a new one (`static fn(): FrameworkDb => new FrameworkDb(
     *     connectionParameters: DbConnectionParameters::forMysql(dbSettings: $dbSettings))`)
     * @param MailerSettings $mailerSettings Every mail of its mailer is written to the log of sent emails (page
     *     "Sent emails", table `sent_emails`), also the mails the project sends with the mailer directly; create the
     *     backend once per mailer (a second backend with the same mailer throws: its login codes would not be masked
     *     in the log of the first)
     * @param ?Logger $logger Logs an entry of the log of sent emails that could not be written and refused steps of the
     *     shared login (`$app->getLogger()`, `$core->createFileLogger()`); `null` as explicit opt-out: PHP's
     *     `error_log()`
     * @throws LogicException if the mailer already belongs to another `ActraBackend`
     * @throws InvalidArgumentException if `ActraBackendSettings::$noBackendPagePath` leads into the backend (users
     *     without a page in the backend would be redirected back endlessly); not checked for a backend on the path `/`
     */
    public static function create(
        string $path,
        LanguageCollection $languages,
        ActraBackendSettings $actraBackendSettings,
        Closure $connectDb,
        MailerSettings $mailerSettings,
        ?Logger $logger,
        string $viewGroup = 'backend',
        string $defaultFileTitle = BackendPaths::LOGIN_FILE_TITLE,
        ?string $templateDirectory = null,
    ): ActraBackend {
        if ($path !== '/' && BackendPaths::leadsInto(path: $path, localPath: $actraBackendSettings->noBackendPagePath)) {
            throw new InvalidArgumentException(
                message: 'noBackendPagePath must lead outside the backend: '
                . $actraBackendSettings->noBackendPagePath,
            );
        }
        $mailer = $mailerSettings->mailer;
        $loggedMailers = ActraBackend::$loggedMailers ??= new WeakMap();
        if ($loggedMailers->offsetExists($mailer)) {
            throw new LogicException(
                message: 'The mailer already belongs to an ActraBackend: create one ActraBackend per mailer.',
            );
        }
        $actraBackend = new ActraBackend(
            path: $path,
            viewGroup: $viewGroup,
            defaultFileTitle: $defaultFileTitle,
            languages: $languages,
            actraBackendSettings: $actraBackendSettings,
            connectDb: $connectDb,
            mailerSettings: $mailerSettings,
            templateDirectory: $templateDirectory ?? __DIR__ . '/view/backend/templates/',
            logger: $logger,
        );
        $mailer->addSentMailListener(
            sentMailListener: new SentEmailLogger(
                repositories: $actraBackend->getRepositories(),
                logger: $logger,
                sentEmailSecrets: $actraBackend->sentEmailSecrets,
            ),
        );
        $loggedMailers[$mailer] = true;

        return $actraBackend;
    }

    /**
     * Creates the backend like `create()`, with the services of the application: the `App` of `public/index.php` or the
     * `CliApp` of a CLI script (a cron job with `purgeLogs()` or `sendQueuedNotifications()`), so one factory of the
     * project sets the backend up for both. Takes its languages, its logger, the database `$dbName` of its repositories
     * (the same connection as the views; call `withRepositories()` first), its SMTP mailer (`getSmtpMailer()`,
     * `mailer.*` of `.env.php`) and, without a `loginRateLimit` in `$actraBackendSettings`, a login rate limit with its
     * rate limiter (`getRateLimiter()`, `rateLimit.secret` of `.env.php`) that fails closed. Without a login rate limit (opt-out)
     * or with other services: `create()`.
     *
     * ```php
     * $actraBackend = ActraBackend::fromApp(
     *     app: $app,
     *     path: '/backend/',
     *     actraBackendSettings: new ActraBackendSettings(…, loginRateLimit: null, …),
     *     senderEmail: 'info@example.com',
     *     senderName: 'Example',
     * );
     * ```
     *
     * @param AppServiceProvider $app The `App` or the `CliApp` (with the languages of the `App`)
     * @param string $dbName The database of the backend tables in `.env.php` (`db.<dbName>.*`)
     * @throws LogicException if `withRepositories()` was not called, or the mailer of the `App` already belongs to
     *     another `ActraBackend`
     * @throws UnexpectedValueException if a key of the mailer or the rate limiter is missing in `.env.php`
     * @see ActraBackend::create() for the other parameters
     */
    public static function fromApp(
        AppServiceProvider $app,
        string $path,
        ActraBackendSettings $actraBackendSettings,
        string $senderEmail,
        string $senderName,
        string $dbName = 'main',
        string $viewGroup = 'backend',
        string $defaultFileTitle = BackendPaths::LOGIN_FILE_TITLE,
        ?string $templateDirectory = null,
    ): ActraBackend {
        $repositories = $app->getRepositories();
        $logger = $app->getLogger();
        if ($actraBackendSettings->loginRateLimit === null) {
            $actraBackendSettings = $actraBackendSettings->withLoginRateLimit(loginRateLimit: new LoginRateLimit(
                rateLimiter: $app->getRateLimiter(),
                failMode: RateLimitFailModeEnum::CLOSED,
                logger: $logger,
            ));
        }

        return ActraBackend::create(
            path: $path,
            languages: $app->getLanguages(),
            actraBackendSettings: $actraBackendSettings,
            connectDb: static fn(): FrameworkDb => $repositories->db(name: $dbName),
            mailerSettings: new MailerSettings(
                senderEmail: $senderEmail,
                senderName: $senderName,
                mailer: $app->getSmtpMailer(),
            ),
            logger: $logger,
            viewGroup: $viewGroup,
            defaultFileTitle: $defaultFileTitle,
            templateDirectory: $templateDirectory,
        );
    }

    /**
     * A copy of the `App` with the route of the backend (`withHtmlRoute()` with `usesRequestLanguage`, the target of
     * "/" if no other route is; guarded by `requiresStrictContext` except the hand-over page `loginShared`, so the
     * session needs `SameSiteModeEnum::LAX_WITH_STRICT_COMPANION` or `STRICT`), the profile language of the logged-in user as language of the request
     * (`createRequestLanguageProvider()`, also for the project routes with `usesRequestLanguage`), the login path
     * (visitors without login are sent there and back to the requested page afterwards) and the navigation
     * (`createNavigationProvider()`).
     *
     * @param ?Closure(ViewContext): NavigationItemCollection $frontendNavigation See `createNavigationProvider()`
     * @param (Closure(class-string<BackendView> $className, BackendViewContext $context): BackendView)|null $create
     *     Creates the project views of the backend route, see `createViewFactory()`
     * @param list<string> $formerPaths Former paths of the backend (e.g. `/auth/`), redirected permanently to the
     *     backend path (`createFormerPathRoute()`)
     * @param ?LoginTarget $loginTarget A login page of the project (`LoginTarget::local(path: '/login.html')`, see
     *     `createLogin()`) or of a login host on the same server (`createRemoteLoginTarget()`); `null`: the login page
     *     of the backend (`getLoginPath()`), which stays available either way
     * @param list<string> $publicFileTitles Project views of the backend route that need no login (file title); every
     *     other page of the route needs a logged-in user (yuf's `requiresLogin`)
     *
     * @throws LogicException if the languages of the backend are not those of the `App` (`create()`) or a path is
     *     already used
     */
    public function configure(
        App $app,
        ?Closure $frontendNavigation = null,
        ?Closure $create = null,
        array $formerPaths = [],
        ?LoginTarget $loginTarget = null,
        array $publicFileTitles = [],
    ): App {
        if ($this->languages !== $app->core->availableLanguages) {
            throw new LogicException(
                message: 'The backend needs the languages of the App: ActraBackend::create(languages: '
                    . '$app->core->availableLanguages, …).',
            );
        }
        $app = $app->withHtmlRoute(
            path: $this->path,
            viewGroup: $this->viewGroup,
            requiresLogin: true,
            defaultFileTitle: $this->defaultFileTitle,
            viewFactory: $this->createViewFactory(create: $create),
            redirectDefaultFileName: false,
            usesRequestLanguage: true,
            requiresStrictContext: true,
            unguardedFileTitles: [loginShared::FILE_TITLE],
            publicFileTitles: [...ActraBackend::PUBLIC_FILE_TITLES, ...$publicFileTitles],
        );
        foreach ($formerPaths as $formerPath) {
            $app = $app->withRoute(route: $this->createFormerPathRoute(
                formerPath: $formerPath,
                httpRequest: $app->core->httpRequest,
                responseSender: $app->core->responseSender,
            ));
        }

        return $app
            ->withRequestLanguageProvider(requestLanguageProvider: $this->createRequestLanguageProvider())
            ->withLoginTarget(loginTarget: $loginTarget ?? LoginTarget::local(path: $this->getLoginPath()))
            ->withNavigation(
                navigationProvider: $this->createNavigationProvider(frontendNavigation: $frontendNavigation),
            );
    }

    /**
     * The route of the backend (like `configure()`), for projects that call `Core::prepareHttpResponse()` themselves:
     * `new RouteCollection(routes: [...$projectRoutes, ...$actraBackend->createRoutes(viewDirectory:
     * $core->viewDirectory)], loginTarget: LoginTarget::local(path: $actraBackend->getLoginPath()))`.
     *
     * @param string $viewDirectory The view directory of the project (`Core::$viewDirectory`)
     * @param string $viewClassPrefix The namespace of the project views
     * @param bool $isDefaultForLanguage `true`: "/" redirects to the backend (if no route with a fixed language is
     *     the default)
     * @param (Closure(class-string<BackendView> $className, BackendViewContext $context): BackendView)|null $create
     *     Creates the project views of the backend route, see `createViewFactory()`
     * @param list<string> $publicFileTitles Project views of the backend route that need no login, see `configure()`
     *
     * @return list<Route>
     */
    public function createRoutes(
        string $viewDirectory,
        string $viewClassPrefix = Core::APP_CLASS_PREFIX,
        bool $isDefaultForLanguage = false,
        ?Closure $create = null,
        array $publicFileTitles = [],
    ): array {
        return [
            new Route(
                path: $this->path,
                viewDirectory: $viewDirectory,
                requiresLogin: true,
                viewClassPrefix: $viewClassPrefix,
                viewGroup: $this->viewGroup,
                defaultFileName: $this->defaultFileTitle . '.' . ContentType::HTML,
                isDefaultForLanguage: $isDefaultForLanguage,
                defaultContentType: ContentType::createHtml(),
                acceptedExtension: ContentType::HTML,
                viewFactory: $this->createViewFactory(create: $create),
                usesRequestLanguage: true,
                requiresStrictContext: true,
                unguardedFileTitles: [loginShared::FILE_TITLE],
                publicFileTitles: [...ActraBackend::PUBLIC_FILE_TITLES, ...$publicFileTitles],
            ),
        ];
    }

    /**
     * A route that redirects a former path of the backend permanently (301) to the backend path, with the file name
     * and the query: `/auth/users.html?reset` to `/backend/users.html?reset`. For old bookmarks and links in emails.
     */
    public function createFormerPathRoute(
        string $formerPath,
        HttpRequest $httpRequest,
        ResponseSender $responseSender,
    ): Route {
        $path = $this->path;

        return new Route(
            path: $formerPath,
            viewDirectory: __DIR__ . '/view/',
            requiresLogin: false,
            viewCallback: static function () use ($formerPath, $path, $httpRequest, $responseSender): never {
                $query = $httpRequest->getQuery();
                HttpResponse::redirectAndExit(
                    relativeOrAbsoluteUri: $path . substr(string: $httpRequest->getPath(), offset: strlen(
                        string: $formerPath,
                    )) . ($query === '' ? '' : '?' . $query),
                    httpRequest: $httpRequest,
                    httpStatusCode: HttpStatusCodeEnum::HTTP_MOVED_PERMANENTLY,
                    responseSender: $responseSender,
                );
            },
            defaultContentType: ContentType::createHtml(),
        );
    }

    /**
     * The language of the request is the profile language of the logged-in user (yuf's `RequestLanguageProvider`), for
     * `Core::prepareHttpResponse(requestLanguageProvider:)`; `configure()` adds it to the `App`.
     */
    public function createRequestLanguageProvider(): RequestLanguageProvider
    {
        return new ProfileLanguageProvider(repositories: $this->getRepositories());
    }

    /**
     * The login page of another host of the same server for a site (yuf's `LoginTarget::remote()`, `docs/login.md`):
     * the login host hands the login over to the hand-over page of the backend (`BackendPaths::loginTicket()`) through
     * the directory of `ActraBackendSettings::$loginHandOver`. For `configure(loginTarget:)` or `RouteCollection`.
     *
     * @param string $url The login page of the login host (`https://login.example.net/backend/login.html`)
     * @param ?RateLimiter $rateLimiter Limits the redirects to the login host per client IP (`App::getRateLimiter()`,
     *     yuf's `LoginTarget::remote()`); `null`: no limit (opt-out)
     *
     * @throws LogicException without `ActraBackendSettings::$loginHandOver`
     * @throws InvalidArgumentException if the URL is no `https` URL with a host and a path (yuf's `LoginTarget`)
     */
    public function createRemoteLoginTarget(string $url, ?RateLimiter $rateLimiter): LoginTarget
    {
        $loginHandOverSettings = $this->actraBackendSettings->loginHandOver ?? throw new LogicException(
            message: 'A login on another host needs ActraBackendSettings::$loginHandOver.',
        );

        return LoginTarget::remote(
            url: $url,
            loginHandOver: $loginHandOverSettings->loginHandOver,
            handOverPath: $this->paths->loginTicket(),
            rateLimiter: $rateLimiter,
        );
    }

    /**
     * The login page of a site with a shared login (yuf's `LoginTarget::shared()`, `docs/login.md`): a page that needs a
     * login checks at every GET without login at the login host whether the visitor is logged in there, else it goes to
     * the login page of the site (`SharedLoginSettings::$site`). For `configure(loginTarget:)` or `RouteCollection`.
     *
     * @param ?RateLimiter $rateLimiter Limits the redirects to the login host per client IP (`App::getRateLimiter()`,
     *     yuf's `LoginTarget::shared()`); `null`: no limit (opt-out)
     * @throws LogicException without `ActraBackendSettings::$sharedLogin` for a site
     */
    public function createSharedLoginTarget(?RateLimiter $rateLimiter): LoginTarget
    {
        $settings = $this->actraBackendSettings->sharedLogin;
        if ($settings === null || $settings->site === null) {
            throw new LogicException(message: 'A shared login target needs ActraBackendSettings::$sharedLogin of a site.');
        }

        return LoginTarget::shared(
            sharedLogin: $settings->sharedLogin,
            site: $settings->site,
            rateLimiter: $rateLimiter,
        );
    }

    /**
     * Logs a message with the logger of the backend (`create(logger:)`), PHP's `error_log()` without one.
     *
     * @internal
     */
    public function logMessage(string $message): void
    {
        if ($this->logger === null) {
            error_log(message: $message);

            return;
        }
        $this->logger->logMessage(message: $message);
    }

    /**
     * The login page of the backend (`/backend/login.html`), for `LoginTarget::local()` of yuf's `App` and
     * `RouteCollection`.
     */
    public function getLoginPath(): string
    {
        return $this->paths->login();
    }

    /**
     * The link "Cancel session change" during an impersonation, for pages outside the backend (the website shows it
     * after "Impersonate user" of a user without a page in the backend, `docs/users.md`); `null` without
     * impersonation. Escape it like every other value in the output.
     *
     * @throws LogicException for a route without session
     */
    public function getCancelSessionChangeHref(ViewContext $viewContext): ?string
    {
        $authSession = $viewContext->authSession;
        $csrfTokenSource = $viewContext->formContext->csrfTokenSource;
        if ($authSession === null || $csrfTokenSource === null) {
            throw new LogicException(message: 'The link to cancel a session change needs a session.');
        }
        $myAuthUser = MyAuthUser::findLoggedIn(
            authSession: $authSession,
            repositories: $this->getRepositories(),
            clientData: ClientData::fromRequest(httpRequest: $viewContext->httpRequest, authSession: $authSession),
        );
        if ($myAuthUser === null || !$myAuthUser->isSessionChange()) {
            return null;
        }

        return CsrfLinkToken::createLink(
            csrfToken: $csrfTokenSource->getToken(),
            path: $this->paths->userImpersonateEnd(),
        );
    }

    /**
     * The repositories of the backend; the database connection is opened on first use (also in CLI scripts).
     */
    public function getRepositories(): BackendRepositories
    {
        return $this->repositories ??= new BackendRepositories(
            connect: $this->connectDb,
        );
    }

    /**
     * The mailer of the backend; CLI scripts pass a `NativeResponseSender`.
     */
    public function createMailer(ResponseSender $responseSender): Mailer
    {
        return new Mailer(
            mailerSettings: $this->mailerSettings,
            responseSender: $responseSender,
            sentEmailSecrets: $this->sentEmailSecrets,
        );
    }

    /**
     * The texts of the backend in a language (`ActraBackendSettings::$messages`, else
     * `BackendMessages::forLanguageCode()`), e.g. for an email to a user in the user's language.
     */
    public function getMessages(string $languageCode): BackendMessages
    {
        return $this->messages[$languageCode] ??= $this->actraBackendSettings->messages[$languageCode]
            ?? BackendMessages::forLanguageCode(languageCode: $languageCode);
    }

    /**
     * The language of a request: that of the route or of the request (`usesRequestLanguage`), else the first language
     * of the backend (a route without language).
     *
     * @throws LogicException if the application has no language
     */
    public function getLanguageOfRequest(ViewContext $viewContext): Language
    {
        if ($viewContext->locale->language !== null) {
            return $viewContext->locale->language;
        }
        if ($this->languages->isEmpty()) {
            throw new LogicException(message: 'The backend needs a language: add one with App::withLanguage().');
        }

        return $this->languages->getFirstLanguage();
    }

    /**
     * The steps of the login of backend users (login code by email, optionally password) for a login page of the project
     * on any route with a session, e.g. in the layout of its frontend: `new LoginForm(login: $login)`, then
     * `new LoginTokenForm(login: $login)` ([docs/login.md](../docs/login.md)). Texts in the language of the request.
     *
     * @throws LogicException for a route without session
     */
    public function createLogin(ViewContext $viewContext): BackendLogin
    {
        return new BackendLogin(context: $this->createContext(viewContext: $viewContext));
    }

    /**
     * The services of the backend for the request of a view based on `BackendView` (see `BackendViewFactory`).
     *
     * @throws LogicException for a route without session
     */
    public function createContext(ViewContext $viewContext): BackendViewContext
    {
        $session = $viewContext->session;
        $authSession = $viewContext->authSession;
        if ($session === null || $authSession === null) {
            throw new LogicException(
                message: 'The backend needs a session: do not disable individualSessionHandler for backend routes.',
            );
        }
        $this->logOutIfSharedLoginEnded(session: $session, authSession: $authSession);
        $language = $this->getLanguageOfRequest(viewContext: $viewContext);
        $repositories = $this->getRepositories();
        $clientData = ClientData::fromRequest(httpRequest: $viewContext->httpRequest, authSession: $authSession);
        $currentUser = MyAuthUser::findLoggedIn(
            authSession: $authSession,
            repositories: $repositories,
            clientData: $clientData,
        );
        $userScopeGuard = new UserScopeGuard(
            userScope: $this->actraBackendSettings->userScope,
            actor: $currentUser,
            repositories: $repositories,
        );
        $auditLog = new AuditLog(
            repositories: $repositories,
            actor: $currentUser,
            ipAddress: $viewContext->httpRequest->getRemoteAddress(),
        );

        return new BackendViewContext(
            viewContext: $viewContext,
            actraBackend: $this,
            language: $language,
            messages: $this->getMessages(languageCode: $language->code),
            dateFormatter: new DateFormatter(locale: $language->locale),
            paths: $this->paths,
            repositories: $repositories,
            mailer: $this->createMailer(responseSender: $viewContext->responseSender),
            session: $session,
            authSession: $authSession,
            clientData: $clientData,
            currentUser: $currentUser,
            userController: new UserController(
                repositories: $repositories,
                userDeleteHandler: $this->actraBackendSettings->userDeleteHandler,
                authSession: $authSession,
                currentUser: $currentUser,
                userScopeGuard: $userScopeGuard,
                auditLog: $auditLog,
            ),
            auditLog: $auditLog,
            userScopeGuard: $userScopeGuard,
        );
    }

    /**
     * Every request with a login: logs out if the shared login was ended on another host (`SharedLogin::isEnded()`). A
     * login without shared login ID (from before the shared login was set up) gets a new one.
     */
    private function logOutIfSharedLoginEnded(Session $session, AuthSession $authSession): void
    {
        $sharedLogin = $this->actraBackendSettings->sharedLogin?->sharedLogin;
        if ($sharedLogin === null || !$authSession->isLoggedIn()) {
            return;
        }
        $sharedLoginId = SharedLoginSession::find(session: $session);
        if ($sharedLoginId === null) {
            SharedLoginSession::store(session: $session, sharedLoginId: SharedLogin::createSharedLoginId());

            return;
        }
        if ($sharedLogin->isEnded(sharedLoginId: $sharedLoginId)) {
            $authSession->logOut();
        }
    }

    /**
     * Deletes the log entries older than their retention (`ActraBackendSettings::$logRetention`): login attempts,
     * tokens, inactive sessions, sent emails, the audit log and the recipients of notifications. Call it from a daily cron job of the project.
     *
     * @return array{auth_logins: int, auth_tokens: int, auth_sessions: int, sent_emails: int, auth_audit_log: int,
     *     auth_user_notification_recipients: int}
     *     The number of deleted entries per table
     */
    public function purgeLogs(Clock $clock = new SystemClock()): array
    {
        $now = $clock->now();
        $retention = $this->actraBackendSettings->logRetention;
        $before = static fn(int $days): DateTimeImmutable => $now->modify(modifier: '-' . $days . ' days');
        $repositories = $this->getRepositories();

        return [
            'auth_logins' => $repositories->logins()->deleteOlderThan(before: $before($retention->loginDays)),
            'auth_tokens' => $repositories->tokens()->deleteOlderThan(before: $before($retention->tokenDays)),
            'auth_sessions' => $repositories->sessions()->deleteOlderThan(before: $before($retention->sessionDays)),
            'sent_emails' => $repositories->sentEmails()->deleteOlderThan(before: $before($retention->sentEmailDays)),
            'auth_audit_log' => $repositories->auditLog()->deleteOlderThan(before: $before($retention->auditLogDays)),
            'auth_user_notification_recipients' => $repositories->notificationRecipients()->deleteOlderThan(
                before: $before($retention->notificationRecipientDays),
            ),
        ];
    }

    /**
     * Sends the oldest queued notifications (page `notificationSend`), at most `$maxMails` per call with a pause
     * between the mails, to the current address of active users. Call it from a cron job of the project (e.g. every 5
     * minutes); the next run goes on where the last one stopped. A recipient is marked first, so parallel runs never
     * send a mail twice. A failed mail goes back into the queue with a growing wait (at most
     * `QueuedNotification::MAX_FAILED_ATTEMPTS` tries) and ends the run with its exception, so an outage of the mail
     * server uses up no tries of the other recipients. A run stopped between marking and sending loses that one mail.
     *
     * @return int The number of sent mails
     */
    public function sendQueuedNotifications(
        int $maxMails = 100,
        int $pauseSeconds = 1,
        Clock $clock = new SystemClock(),
    ): int {
        $recipients = $this->getRepositories()->notificationRecipients();
        // Sent synchronously in the cron job; the sender of the response is never used
        $mailer = $this->createMailer(responseSender: new NativeResponseSender());
        $sent = 0;
        foreach ($recipients->listQueued(limit: $maxMails, now: $clock->now()) as $queuedNotification) {
            if (
                !$recipients->claim(
                    recipientId: $queuedNotification->recipientId,
                    sentAt: $clock->now(),
                    email: $queuedNotification->email,
                )
            ) {
                continue;
            }
            if ($sent > 0 && $pauseSeconds > 0) {
                sleep(seconds: $pauseSeconds);
            }
            try {
                $mailer->sendTextMail(
                    recipient: $queuedNotification->email,
                    subject: $queuedNotification->subject,
                    textBody: $queuedNotification->personalMessage(),
                );
            } catch (Throwable $throwable) {
                $recipients->release(recipientId: $queuedNotification->recipientId, now: $clock->now());
                throw $throwable;
            }
            $sent++;
        }

        return $sent;
    }

    /**
     * Counts one API request of the client (`ActraBackendSettings::$apiClientLimits`, key `api|ip|<ip bucket>`) before
     * the key is checked; `false` if a limit is reached, or if the request cannot be counted and the fail mode of the
     * login rate limit is `CLOSED`.
     */
    private function consumeApiRequest(string $ipAddress): bool
    {
        $settings = $this->actraBackendSettings;
        $loginRateLimit = $settings->loginRateLimit;
        if ($loginRateLimit === null || $settings->apiClientLimits === []) {
            return true;
        }
        try {
            return $loginRateLimit->rateLimiter->consume(
                'api|ip|' . RateLimiter::ipBucket(ipAddress: $ipAddress),
                ...$settings->apiClientLimits,
            )->isAllowed;
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $loginRateLimit->logger->logException(throwable: $exception);

            return $loginRateLimit->failMode === RateLimitFailModeEnum::OPEN;
        }
    }

    /**
     * The user of the API key sent as bearer token (`Authorization: Bearer api_key_<public-id>_<secret>`). The key must
     * be valid, the API on (`ActraBackendSettings::$hasApi`), the user active with at least one right, and the request
     * must come from an address of the user's IP whitelist. A user without whitelist is refused, unless
     * `ActraBackendSettings::$apiKeyIpPolicy` is `WHITELIST_OPTIONAL`. The requests per client IP address are limited
     * (`ActraBackendSettings::$apiClientLimits`), and refused requests are written to the audit log. Check the rights
     * of the endpoint with the returned user (`hasOneOfRights()`).
     *
     * @throws UnauthorizedException if one of the checks fails
     */
    public function authenticateBearerOrThrow(HttpRequest $httpRequest): MyAuthUser
    {
        $bearer = $httpRequest->getBearerToken();
        if (!$this->actraBackendSettings->hasApi || $bearer === null) {
            throw new UnauthorizedException();
        }
        $remoteAddress = $httpRequest->getRemoteAddress();
        if (!$this->consumeApiRequest(ipAddress: $remoteAddress)) {
            throw new UnauthorizedException();
        }
        $repositories = $this->getRepositories();
        $auditLog = new AuditLog(repositories: $repositories, actor: null, ipAddress: $remoteAddress);
        $dbAuthApiKey = $repositories->apiKeys()->findByBearer(bearer: $bearer);
        $dbAuthUser = $dbAuthApiKey === null ? null : $repositories->users()->selectById(id: $dbAuthApiKey->userId);
        if ($dbAuthApiKey === null || $dbAuthUser === null) {
            $auditLog->logApiAuthenticationFailure(
                target: null,
                details: [
                    AuditDetailEnum::REASON->value => ApiAuthFailureEnum::INVALID_KEY->value,
                    AuditDetailEnum::API_KEY_ID->value => $repositories->apiKeys()->findPublicId(bearer: $bearer) ?? '',
                ],
            );
            throw new UnauthorizedException();
        }
        // The user of the request has only the rights of the key that it still has itself
        $keyRights = $dbAuthApiKey->getEffectiveRights(userRights: $dbAuthUser->accessRightCollection);
        $myAuthUser = new MyAuthUser(
            dbAuthUser: $dbAuthUser->withAccessRightCollection(accessRightCollection: $keyRights),
            parentSessionId: null,
            repositories: $repositories,
            clientData: new ClientData(
                userAgent: $httpRequest->getUserAgent(),
                ipAddress: $remoteAddress,
                sessionId: '',
            ),
        );
        $now = new SystemClock()->now();
        $failure = match (true) {
            $dbAuthApiKey->isExpired(now: $now) => ApiAuthFailureEnum::EXPIRED_KEY,
            !$dbAuthUser->isActive || $dbAuthUser->accessRightCollection->isEmpty() => ApiAuthFailureEnum::INACTIVE_USER,
            $keyRights->isEmpty() => ApiAuthFailureEnum::NO_RIGHTS,
            !$this->actraBackendSettings->apiKeyIpPolicy->allowsApiKey(ipWhitelist: $dbAuthUser->ipWhitelist),
            $dbAuthUser->ipWhitelist !== []
                && !IpValidator::isInWhitelist(whiteList: $dbAuthUser->ipWhitelist, ipAddressToCheck: $remoteAddress)
                => ApiAuthFailureEnum::IP_NOT_ALLOWED,
            default => null,
        };
        if ($failure !== null) {
            $auditLog->logApiAuthenticationFailure(
                target: $dbAuthUser,
                details: [AuditDetailEnum::REASON->value => $failure->value],
            );
            throw new UnauthorizedException();
        }
        $repositories->apiKeys()->registerUse(publicId: $dbAuthApiKey->publicId, now: $now);

        return $myAuthUser;
    }

    /**
     * The view factory of the backend route (`configure()`, `createRoutes()`) and of further project routes with views
     * based on `BackendView`: `new Route(…, viewFactory: $actraBackend->createViewFactory())`. Views of other classes
     * on the same route keep working. Only the backend route serves the pages of the backend itself.
     *
     * @param (Closure(class-string<BackendView> $className, BackendViewContext $context): BackendView)|null $create
     *     Creates the project views based on `BackendView` with further dependencies (repositories, mailers of the
     *     project); `null` creates them with `new $className(context: $context)`. The views of the backend itself are
     *     always created without it.
     */
    public function createViewFactory(?Closure $create = null): BackendViewFactory
    {
        return new BackendViewFactory(actraBackend: $this, create: $create);
    }

    /**
     * The navigation provider of yuf (one per application): routes with the view factory of the backend
     * (`createViewFactory()`, also the backend route itself) get the navigation of the backend
     * (`createNavigation()`), the other routes that of the project.
     *
     * @param ?Closure(ViewContext): NavigationItemCollection $frontendNavigation The navigation of the other routes of
     *     the project; `null`: they get an empty navigation
     *
     * @return Closure(ViewContext): NavigationItemCollection
     */
    public function createNavigationProvider(?Closure $frontendNavigation = null): Closure
    {
        return function (ViewContext $viewContext) use ($frontendNavigation): NavigationItemCollection {
            if ($viewContext->route->viewFactory instanceof BackendViewFactory) {
                return $this->createNavigation(viewContext: $viewContext);
            }

            return $frontendNavigation === null ? new NavigationItemCollection() : $frontendNavigation($viewContext);
        };
    }

    /**
     * The navigation of the backend and of the project (`ActraBackendSettings::$projectNavigation`) in the language of
     * the request, for the routes of the backend (see `createNavigationProvider()`).
     */
    public function createNavigation(ViewContext $viewContext): NavigationItemCollection
    {
        $language = $this->getLanguageOfRequest(viewContext: $viewContext);
        $paths = $this->paths;
        $messages = $this->getMessages(languageCode: $language->code);
        $childNavigation = new NavigationItemCollection();
        $childNavigation->addItem(navigationItem: users::getNavigationItem(paths: $paths, messages: $messages));
        $childNavigation->addItem(navigationItem: tokens::getNavigationItem(paths: $paths, messages: $messages));
        $childNavigation->addItem(navigationItem: visits::getNavigationItem(paths: $paths, messages: $messages));
        $childNavigation->addItem(navigationItem: sentEmails::getNavigationItem(paths: $paths, messages: $messages));
        $childNavigation->addItem(navigationItem: auditLogView::getNavigationItem(paths: $paths, messages: $messages));
        $childNavigation->addItem(
            navigationItem: notifications::getNavigationItem(paths: $paths, messages: $messages),
        );
        // Project items first, the users item of the backend last (order since v2.2)
        $navigationItemCollection = new NavigationItemCollection();
        $this->actraBackendSettings->projectNavigation?->addNavigationItems(
            navigationItemCollection: $navigationItemCollection,
            language: $language,
        );
        $navigationItemCollection->addItem(navigationItem: new NavigationItem(
            navKey: 'users',
            href: $paths->users() . '?reset',
            svgPath: ActraBackend::NAVIGATION_SVG_PATH_USERS,
            title: HtmlText::fromText(text: $messages->layout->navigationTitleUsers),
            requiredAccessRights: AccessRightCollection::createEmpty(),
            childNavigation: $childNavigation,
        ));

        return $navigationItemCollection;
    }

    public function renderJavaScriptPaths(): HtmlDataObjectCollection
    {
        return $this->renderPaths(paths: $this->actraBackendSettings->javaScriptPaths);
    }

    /**
     * @param list<string> $paths
     */
    private function renderPaths(array $paths): HtmlDataObjectCollection
    {
        $htmlDataObjectCollection = new HtmlDataObjectCollection();
        foreach ($paths as $path) {
            $htmlDataObject = new HtmlDataObject();
            $htmlDataObject->addText(
                propertyName: 'src',
                text: $path,
            );
            $htmlDataObjectCollection->add(htmlDataObject: $htmlDataObject);
        }
        return $htmlDataObjectCollection;
    }

    public function renderStylesPaths(): HtmlDataObjectCollection
    {
        return $this->renderPaths(paths: $this->actraBackendSettings->stylesPaths);
    }
}
