<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\auth;

use actra\backend\libs\audit\AuditActionEnum;
use actra\backend\libs\audit\AuditLog;
use actra\backend\libs\db\BackendRepositories;
use actra\yuf\auth\AuthSession;
use actra\yuf\exception\NotFoundException;
use Throwable;

final readonly class UserController
{
    public function __construct(
        private BackendRepositories $repositories,
        private ?UserDeleteHandler $userDeleteHandler,
        private AuthSession $authSession,
        private ?MyAuthUser $currentUser,
        private UserScopeGuard $userScopeGuard,
        private AuditLog $auditLog,
    ) {}

    /**
     * Deletes a user with its sessions, tokens, groups, IP whitelist, API key and notifications not sent yet (the
     * login log and the notification history keep their entries without the user); the `UserDeleteHandler` of the
     * project deletes its own data first. A user who deletes himself is logged out.
     *
     * @throws NotFoundException for an unknown user and for a user outside or above the scope of the logged-in user
     */
    public function deleteUser(int $userId): void
    {
        $dbAuthUser = $this->userScopeGuard->requireManageableUser(userId: $userId);
        $repositories = $this->repositories;
        $db = $repositories->db();
        $db->beginTransaction();
        try {
            $repositories->logins()->unsetUserId(userId: $userId);
            $repositories->sessions()->deleteByUserId(userId: $userId);
            $repositories->tokens()->deleteByUserId(userId: $userId);
            $repositories->userGroups()->deleteByUserId(userId: $userId);
            $repositories->ipWhitelists()->deleteByUserId(userId: $userId);
            $repositories->apiKeys()->deleteByUserId(userId: $userId);
            $repositories->notifications()->unsetSender(userId: $userId);
            $repositories->notificationRecipients()->detachUser(userId: $userId);
            $this->userDeleteHandler?->beforeDeleteUser(userId: $userId, repositories: $repositories);
            $repositories->users()->delete(id: $userId);
            $this->auditLog->log(action: AuditActionEnum::USER_DELETED, target: $dbAuthUser, repositories: $repositories);
            $db->commit();
        } catch (Throwable $throwable) {
            $db->rollBack();
            throw $throwable;
        }
        if ($this->currentUser?->id === $userId) {
            $this->authSession->logOut();
        }
    }
}
