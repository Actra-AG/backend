<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\auth;

use actra\backend\ActraBackend;
use actra\backend\libs\db\BackendRepositories;
use actra\backend\libs\db\ClientData;
use actra\backend\libs\db\DbAuthGroupCollection;
use actra\backend\libs\db\DbAuthUser;
use actra\yuf\auth\AccessRightCollection;
use actra\yuf\db\DbQuery;
use actra\yuf\exception\NotFoundException;

/**
 * Applies the `UserScope` of the project for the logged-in user of a request (`BackendViewContext::$userScopeGuard`).
 * Without scope, without login or for an actor that `UserScope::restrictsActor()` does not restrict, every method
 * leaves queries and groups unchanged.
 */
final class UserScopeGuard
{
    private ?bool $isRestricted = null;

    public function __construct(
        private readonly ?UserScope $userScope,
        private readonly ?MyAuthUser $actor,
        private readonly BackendRepositories $repositories,
    ) {}

    /**
     * Whether the scope restricts the logged-in user (asked once per request).
     */
    public function isRestricted(): bool
    {
        if ($this->isRestricted === null) {
            $this->isRestricted = $this->userScope !== null
                && $this->actor !== null
                && $this->userScope->restrictsActor(actor: $this->actor);
        }

        return $this->isRestricted;
    }

    /**
     * Restricts a query of users or of rows of users (`UserScope::restrictUserQuery()`).
     *
     * @param string $userIdColumn The column with the user ID in this query, e.g. `auth_users.id`
     */
    public function restrictUserQuery(DbQuery $dbQuery, string $userIdColumn): void
    {
        if ($this->userScope !== null && $this->actor !== null && $this->isRestricted()) {
            $this->userScope->restrictUserQuery(dbQuery: $dbQuery, userIdColumn: $userIdColumn, actor: $this->actor);
        }
    }

    /**
     * The user with this ID, if the logged-in user may manage it.
     *
     * @throws NotFoundException for an unknown user and for a user outside the scope alike
     */
    public function requireUser(int $userId): DbAuthUser
    {
        $dbAuthUser = $this->repositories->users()->selectById(id: $userId);
        if ($dbAuthUser === null || !$this->containsUser(userId: $userId)) {
            throw new NotFoundException();
        }

        return $dbAuthUser;
    }

    /**
     * The user with this ID, if the logged-in user may change it, act as it or delete it: in the scope and, for a
     * restricted user, with no more than the logged-in user may give (`mayManageUser()`). For every view and form that
     * changes a user given by the request; `requireUser()` is for showing a user only.
     *
     * @throws NotFoundException for an unknown user, a user outside the scope and a user above the scope alike
     */
    public function requireManageableUser(int $userId): DbAuthUser
    {
        $dbAuthUser = $this->requireUser(userId: $userId);
        if (!$this->mayManageUser(dbAuthUser: $dbAuthUser)) {
            throw new NotFoundException();
        }

        return $dbAuthUser;
    }

    /**
     * Whether the logged-in user may change, impersonate or delete this user of its scope (`true` without
     * restriction). A restricted user may not if the user has a group outside its scope (e.g. a platform administrator
     * who is also in the tenant), a right the restricted user does not have (changing the email address, creating an
     * API key or impersonating would give it these rights), or if the user manages users without being restricted
     * himself (`UserScope::restrictsActor()`).
     */
    public function mayManageUser(DbAuthUser $dbAuthUser): bool
    {
        if ($this->userScope === null || $this->actor === null || !$this->isRestricted()) {
            return true;
        }
        $groups = $this->repositories->groups();
        $visibleGroups = $this->filterGroups(groups: $groups->listAll());
        foreach ($groups->listByUserId(userId: $dbAuthUser->id)->listIds() as $groupId) {
            if (!array_key_exists(key: $groupId, array: $visibleGroups->items)) {
                return false;
            }
        }
        if (!$this->hasAllRightsOf(accessRightCollection: $dbAuthUser->accessRightCollection)) {
            return false;
        }
        // A user manager who is not restricted himself (e.g. a platform administrator) stays out of reach
        $isUserManager = $dbAuthUser->accessRightCollection->hasAccessRight(accessRight: ActraBackend::RIGHT_MANAGE_USERS);

        return !$isUserManager || $this->userScope->restrictsActor(actor: new MyAuthUser(
            dbAuthUser: $dbAuthUser,
            parentSessionId: null,
            repositories: $this->repositories,
            clientData: new ClientData(userAgent: '', ipAddress: '', sessionId: ''),
        ));
    }

    /**
     * The groups the logged-in user may give to a user: the visible groups (`filterGroups()`) without rights the
     * logged-in user does not have, so nobody gets more rights through a restricted user than he has.
     */
    public function assignableGroups(DbAuthGroupCollection $groups): DbAuthGroupCollection
    {
        $visibleGroups = $this->filterGroups(groups: $groups);
        if ($this->userScope === null || $this->actor === null || !$this->isRestricted()) {
            return $visibleGroups;
        }
        $assignableGroups = new DbAuthGroupCollection();
        foreach ($visibleGroups->items as $dbAuthGroup) {
            if ($this->hasAllRightsOf(accessRightCollection: $dbAuthGroup->accessRightCollection)) {
                $assignableGroups->add(dbAuthGroup: $dbAuthGroup);
            }
        }

        return $assignableGroups;
    }

    private function hasAllRightsOf(AccessRightCollection $accessRightCollection): bool
    {
        $actorRights = $this->actor?->dbAuthUser->accessRightCollection;

        return $actorRights !== null && array_all(
            array: $accessRightCollection->listAccessRights(),
            callback: static fn(string $accessRight): bool => $actorRights->hasAccessRight(accessRight: $accessRight),
        );
    }

    /**
     * Whether the logged-in user may see and manage the user with this ID (`true` without restriction).
     */
    public function containsUser(int $userId): bool
    {
        if ($this->userScope === null || $this->actor === null || !$this->isRestricted()) {
            return true;
        }

        return $this->userScope->containsUser(userId: $userId, actor: $this->actor);
    }

    /**
     * The groups the logged-in user may see, filter by and assign.
     */
    public function filterGroups(DbAuthGroupCollection $groups): DbAuthGroupCollection
    {
        if ($this->userScope === null || $this->actor === null || !$this->isRestricted()) {
            return $groups;
        }
        $allowedGroups = $this->userScope->filterGroups(groups: $groups, actor: $this->actor);
        // Never more than the given groups, whatever the project returns
        $filteredGroups = new DbAuthGroupCollection();
        foreach ($allowedGroups->items as $dbAuthGroup) {
            if (array_key_exists(key: $dbAuthGroup->id, array: $groups->items)) {
                $filteredGroups->add(dbAuthGroup: $dbAuthGroup);
            }
        }

        return $filteredGroups;
    }

    /**
     * Links a new user to the scope; call it inside the transaction that creates the user.
     *
     * @param BackendRepositories $repositories The repositories of the running transaction
     */
    public function afterUserCreated(int $userId, BackendRepositories $repositories): void
    {
        if ($this->userScope !== null && $this->actor !== null && $this->isRestricted()) {
            $this->userScope->afterUserCreated(userId: $userId, actor: $this->actor, repositories: $repositories);
        }
    }

    /**
     * The access rights of the logged-in user for the navigation: a restricted user loses the right to view the sent
     * emails, a log of the whole installation without user column.
     */
    public function filterAccessRights(AccessRightCollection $accessRightCollection): AccessRightCollection
    {
        if (!$this->isRestricted()) {
            return $accessRightCollection;
        }

        return AccessRightCollection::createFromStringArray(input: array_values(array: array_filter(
            array: $accessRightCollection->listAccessRights(),
            callback: static fn(string $accessRight): bool => $accessRight !== ActraBackend::RIGHT_VIEW_SENT_EMAILS,
        )));
    }
}
