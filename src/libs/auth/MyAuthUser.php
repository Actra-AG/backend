<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\auth;

use actra\backend\ActraBackend;
use actra\backend\BackendPaths;
use actra\backend\BackendViewContext;
use actra\backend\i18n\CommonMessages;
use actra\backend\libs\db\BackendRepositories;
use actra\backend\libs\db\ClientData;
use actra\backend\libs\db\DbAuthUser;
use actra\yuf\auth\AuthSession;
use actra\yuf\auth\AuthUser;
use actra\yuf\auth\Password;
use actra\yuf\core\HttpResponse;
use actra\yuf\exception\UnauthorizedException;
use actra\yuf\session\Session;
use DateTimeImmutable;

final class MyAuthUser extends AuthUser
{
    /**
     * @param bool $passwordLogin `false` (`ActraBackendSettings::$passwordLogin`): the login sees no stored password
     *     and no wrong password attempts, so no password is verified, a user with password gets a login code, and
     *     the counter of wrong passwords locks nobody out (`MyAuthenticator`)
     */
    public function __construct(
        public readonly DbAuthUser $dbAuthUser,
        public readonly ?int $parentSessionId,
        private readonly BackendRepositories $repositories,
        private readonly ClientData $clientData,
        bool $passwordLogin = true,
    ) {
        parent::__construct(
            id: $dbAuthUser->id,
            isActive: (
                $dbAuthUser->isActive
                && !$dbAuthUser->accessRightCollection->isEmpty()
            ),
            wrongPasswordAttempts: $passwordLogin ? $dbAuthUser->wrongLoginAttempts : 0,
            lastWrongPasswordAttempt: $passwordLogin ? $dbAuthUser->lastWrongLoginAttempt : null,
            accessRightCollection: $dbAuthUser->accessRightCollection,
            password: $passwordLogin ? $dbAuthUser->password : null,
            ipWhitelist: $dbAuthUser->ipWhitelist,
        );
    }

    /**
     * The logged-in user of the session, `null` without login. A login whose session no longer exists in the database
     * (e.g. the user was deleted) is logged out.
     */
    public static function findLoggedIn(
        AuthSession $authSession,
        BackendRepositories $repositories,
        ClientData $clientData,
    ): ?MyAuthUser {
        if (!$authSession->isLoggedIn()) {
            return null;
        }
        $dbAuthSession = $repositories->sessions()->selectById(id: $authSession->getAuthSessionId());
        if ($dbAuthSession === null) {
            $authSession->logOut();

            return null;
        }

        return new MyAuthUser(
            dbAuthUser: $dbAuthSession->dbAuthUser,
            parentSessionId: $dbAuthSession->parentId,
            repositories: $repositories,
            clientData: $clientData,
        );
    }

    /**
     * @param ?string $returnPath The page requested before the login (validated local path)
     */
    public function redirectToFirstAllowedPage(BackendViewContext $context, ?string $returnPath): never
    {
        HttpResponse::redirectAndExit(
            relativeOrAbsoluteUri: $this->getFirstAllowedPage(context: $context, returnPath: $returnPath),
            httpRequest: $context->viewContext->httpRequest,
            responseSender: $context->viewContext->responseSender,
        );
    }

    /**
     * The page requested before the login (validated local path), otherwise the first page of the navigation
     * (`getFirstPage()`, for a user without a page in the backend `ActraBackendSettings::$noBackendPagePath`). The page
     * has one path for all languages: the next request gets the user's profile language (`ProfileLanguageProvider`).
     * The backend itself (its path or default page) also leads to the first page of the navigation: its default page
     * often needs rights that only some users have.
     */
    public function getFirstAllowedPage(BackendViewContext $context, ?string $returnPath): string
    {
        if (
            $returnPath === null
            || MyAuthUser::isBackendItself(actraBackend: $context->actraBackend, returnPath: $returnPath)
        ) {
            return $this->getFirstPage(context: $context);
        }

        return $returnPath;
    }

    /**
     * Whether the return path is the backend's path (`/backend/`) or its default page (`/backend/login.html`), with
     * any query string.
     */
    private static function isBackendItself(ActraBackend $actraBackend, string $returnPath): bool
    {
        $path = explode(separator: '?', string: $returnPath, limit: 2)[0];

        return (
            $path === $actraBackend->path
            || $path === $actraBackend->path . $actraBackend->defaultFileTitle . '.html'
        );
    }

    /**
     * The first page of the navigation for the rights of this user (filtered by the `UserScope` of this user, like
     * `BackendView`); for a user without a page in the backend (e.g. a member of the website)
     * `ActraBackendSettings::$noBackendPagePath`.
     *
     * @throws UnauthorizedException for a user without a page in the backend if `$noBackendPagePath` leads into the
     *     backend (only possible for a backend on the path `/`), which would redirect back here endlessly
     */
    public function getFirstPage(BackendViewContext $context): string
    {
        $actraBackend = $context->actraBackend;
        $settings = $actraBackend->actraBackendSettings;
        $userScopeGuard = new UserScopeGuard(
            userScope: $settings->userScope,
            actor: $this,
            repositories: $this->repositories,
        );
        $navigationItem = $context->getNavigation()->getFirst(
            accessRightCollection: $userScopeGuard->filterAccessRights(
                accessRightCollection: $this->dbAuthUser->accessRightCollection,
            ),
        );
        if ($navigationItem !== null) {
            return $navigationItem->href;
        }
        if (BackendPaths::leadsInto(path: $actraBackend->path, localPath: $settings->noBackendPagePath)) {
            throw new UnauthorizedException();
        }

        return $settings->noBackendPagePath;
    }

    public function getUserName(CommonMessages $messages): string
    {
        return $this->dbAuthUser->renderFullName(messages: $messages);
    }

    public function canImpersonateUser(DbAuthUser $dbAuthUser): bool
    {
        if ($this->isSessionChange()) {
            return false;
        }
        if ($dbAuthUser->id === $this->id) {
            return false;
        }
        if (!$dbAuthUser->isActive) {
            return false;
        }
        if ($dbAuthUser->accessRightCollection->isEmpty()) {
            return false;
        }

        return true;
    }

    public function isSessionChange(): bool
    {
        return $this->parentSessionId !== null;
    }

    #[\Override]
    protected function dbRegisterWrongPasswordAttempt(
        int $maxAllowedWrongPasswordAttempts,
        DateTimeImmutable $lockedBefore,
        DateTimeImmutable $attemptTime,
    ): bool {
        return $this->repositories->users()->registerWrongPasswordAttempt(
            id: $this->id,
            maxAllowedWrongPasswordAttempts: $maxAllowedWrongPasswordAttempts,
            lockedBefore: $lockedBefore,
            attemptTime: $attemptTime,
        );
    }

    #[\Override]
    protected function dbResetWrongPasswordAttempts(): void
    {
        $this->repositories->users()->resetWrongPasswordAttempts(id: $this->id);
    }

    #[\Override]
    protected function dbConfirmSuccessfulLogin(): int
    {
        $this->repositories->users()->dbConfirmSuccessfulLogin(id: $this->id);

        return $this->repositories->sessions()->insert(
            parentId: $this->parentSessionId,
            userId: $this->id,
            clientData: $this->clientData,
        );
    }

    #[\Override]
    protected function dbUpdatePassword(Password $newPassword): void
    {
        $this->repositories->users()->updatePasswordHash(id: $this->id, password: $newPassword);
    }

    /**
     * Whether the user is active and manages users: full control over all users and groups (a user who manages users
     * can grant every right, also to their own account).
     */
    public function canManageUsers(): bool
    {
        return $this->isActive && $this->dbAuthUser->accessRightCollection->hasAccessRight(
            accessRight: ActraBackend::RIGHT_MANAGE_USERS,
        );
    }
}
