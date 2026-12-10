<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\db;

use actra\backend\libs\auth\UserScopeGuard;
use actra\yuf\auth\AccessRightCollection;
use actra\yuf\auth\Password;
use actra\yuf\clock\Clock;
use actra\yuf\clock\SystemClock;
use actra\yuf\db\DbDateTime;
use actra\yuf\db\DbQuery;
use actra\yuf\db\DbRow;
use actra\yuf\db\FrameworkDb;
use DateTimeImmutable;

final class DbAuthUserRepository
{
    public function __construct(private readonly FrameworkDb $db) {}

    public function getDbQuery(): DbQuery
    {
        return DbQuery::createFromSqlQuery(
            query: '
                SELECT auth_users.id,
                       auth_users.created_at,
                       auth_users.invited_at,
                       (SELECT MAX(created_at) FROM auth_logins WHERE user_id=auth_users.id) AS last_login,
                       auth_users.email,
                       auth_users.phone,
                       auth_users.is_active,
                       (SELECT GROUP_CONCAT(auth_group_right.right_name)
                           FROM auth_group_right
                           WHERE auth_group_right.group_id IN (SELECT group_id
                               FROM auth_group_user
                               WHERE user_id=auth_users.id)) AS access_rights,
                       auth_users.first_name,
                       auth_users.last_name,
                       auth_users.language,
                       auth_users.password_salt,
                       auth_users.password_hash,
                       auth_users.wrong_login_attempts,
                       auth_users.last_wrong_login_attempt,
                       (SELECT GROUP_CONCAT(auth_groups.title SEPARATOR \'<br>\')
                           FROM auth_groups
                           WHERE auth_groups.id IN (SELECT group_id
                               FROM auth_group_user
                               WHERE user_id=auth_users.id)) AS right_groups,
                       (SELECT GROUP_CONCAT(group_id)
                           FROM auth_group_user
                           WHERE user_id=auth_users.id) AS right_group_ids,
                       CONCAT_WS(\' \', auth_users.first_name, auth_users.last_name) AS full_name,
                       (SELECT GROUP_CONCAT(auth_ip_whitelists.ip_address)
                           FROM auth_ip_whitelists
                           WHERE auth_ip_whitelists.user_id=auth_users.id) AS ip_whitelist
                FROM auth_users
            ',
        );
    }

    private function createItem(DbRow $row): DbAuthUser
    {
        $passwordSalt = $row->getNullableString(column: 'password_salt');

        return new DbAuthUser(
            id: $row->getInt(column: 'id'),
            createdAt: $row->getDateTimeImmutable(column: 'created_at'),
            invitedAt: $row->getNullableDateTimeImmutable(column: 'invited_at'),
            lastLogin: $row->getNullableDateTimeImmutable(column: 'last_login'),
            email: $row->getString(column: 'email'),
            phone: $row->getString(column: 'phone'),
            isActive: $row->getBool(column: 'is_active'),
            accessRightCollection: AccessRightCollection::createFromStringArray(
                input: $row->getStringList(column: 'access_rights'),
            ),
            firstName: $row->getString(column: 'first_name'),
            lastName: $row->getString(column: 'last_name'),
            languageCode: $row->getNullableString(column: 'language'),
            password: $passwordSalt === null ? null : new Password(
                salt: $passwordSalt,
                hash: $row->getString(column: 'password_hash'),
            ),
            wrongLoginAttempts: $row->getInt(column: 'wrong_login_attempts'),
            lastWrongLoginAttempt: $row->getNullableDateTimeImmutable(column: 'last_wrong_login_attempt'),
            ipWhitelist: $row->getStringList(column: 'ip_whitelist'),
        );
    }

    public function select(DbQuery $dbQuery): DbAuthUserCollection
    {
        $dbAuthUserCollection = new DbAuthUserCollection();
        foreach (
            $dbQuery->selectRowsFromDb(
                db: $this->db,
                offset: 0,
                rowCount: 1000,
            ) as $row
        ) {
            $dbAuthUserCollection->add(
                dbAuthUser: $this->createItem(row: $row),
            );
        }

        return $dbAuthUserCollection;
    }

    public function selectById(int $id): ?DbAuthUser
    {
        $dbQuery = $this->getDbQuery();
        $dbQuery->addWherePart(
            wherePart: 'auth_users.id=?',
            parameters: [
                $id,
            ],
        );
        $dbAuthUserCollection = $this->select(dbQuery: $dbQuery);
        return $dbAuthUserCollection->isEmpty() ? null : $dbAuthUserCollection->first();
    }

    public function selectByEmail(string $email): ?DbAuthUser
    {
        $dbQuery = $this->getDbQuery();
        $dbQuery->addWherePart(
            wherePart: 'auth_users.email=?',
            parameters: [
                $email,
            ],
        );
        $dbAuthUserCollection = $this->select(dbQuery: $dbQuery);
        return $dbAuthUserCollection->isEmpty() ? null : $dbAuthUserCollection->first();
    }

    public function selectByUserGroup(
        int $groupId,
        bool $mustBeActive = true,
    ): DbAuthUserCollection {
        $dbQuery = $this->getDbQuery();
        $dbQuery->addWherePart(
            wherePart: 'auth_users.id IN (SELECT user_id FROM auth_group_user WHERE group_id=?)',
            parameters: [
                $groupId,
            ],
        );
        if ($mustBeActive) {
            $dbQuery->addWherePart(
                wherePart: 'auth_users.is_active=1',
                parameters: [],
            );
        }
        return $this->select(dbQuery: $dbQuery);
    }

    /**
     * The active users with a right, without one user (e.g. to keep at least one user who manages users), within the
     * users the logged-in user may manage.
     */
    public function countActiveWithRight(
        string $accessRight,
        int $exceptUserId,
        UserScopeGuard $userScopeGuard,
    ): int {
        $dbQuery = DbQuery::createFromSqlQuery(
            query: '
                SELECT COUNT(DISTINCT auth_users.id) AS amount
                FROM auth_users
                    INNER JOIN auth_group_user ON auth_group_user.user_id=auth_users.id
                    INNER JOIN auth_group_right ON auth_group_right.group_id=auth_group_user.group_id
            ',
        );
        $dbQuery->addWherePart(wherePart: 'auth_users.is_active=1', parameters: []);
        $dbQuery->addWherePart(wherePart: 'auth_group_right.right_name=?', parameters: [$accessRight]);
        $dbQuery->addWherePart(wherePart: 'auth_users.id<>?', parameters: [$exceptUserId]);
        $userScopeGuard->restrictUserQuery(dbQuery: $dbQuery, userIdColumn: 'auth_users.id');

        return array_first(array: $dbQuery->selectRowsFromDb(db: $this->db, offset: 0, rowCount: 1))
            ?->getInt(column: 'amount') ?? 0;
    }

    public function sentInvitation(int $id, Clock $clock = new SystemClock()): void
    {
        $this->db->execute(
            sql: '
                    UPDATE auth_users
                    SET invited_at=?
                    WHERE id=?
                ',
            parameters: [
                DbDateTime::toDateTimeString(dateTime: $clock->now()),
                $id,
            ],
        );
    }

    public function dbConfirmSuccessfulLogin(int $id, Clock $clock = new SystemClock()): void
    {
        $this->db->execute(
            sql: '
                    UPDATE auth_users
                    SET last_successful_login_at=?
                    WHERE id=?
                ',
            parameters: [
                DbDateTime::toDateTimeString(dateTime: $clock->now()),
                $id,
            ],
        );
    }

    public function delete(int $id): void
    {
        $this->db->execute(
            sql: '
                        DELETE FROM auth_users
                               WHERE id=?
                    ',
            parameters: [
                $id,
            ],
        );
    }

    public function insert(
        ?int $createdByUserId,
        string $email,
        string $phone,
        bool $isActive,
        string $firstName,
        string $lastName,
        ?string $languageCode,
    ): int {
        $db = $this->db;
        $db->execute(
            sql: '
            INSERT INTO auth_users
            SET created_by_user_id=?,
                email=?,
                phone=?,
                is_active=?,
                first_name=?,
                last_name=?,
                language=?
        ',
            parameters: [
                $createdByUserId,
                $email,
                $phone,
                $isActive ? 1 : 0,
                $firstName,
                $lastName,
                $languageCode,
            ],
        );

        return $db->getLastInsertId();
    }

    public function update(
        int $id,
        string $email,
        string $phone,
        bool $isActive,
        string $firstName,
        string $lastName,
        ?string $languageCode,
    ): void {
        $db = $this->db;
        $db->execute(
            sql: '
                            UPDATE auth_users
                            SET email=?,
                                phone=?,
                                first_name=?,
                                last_name=?,
                                language=?,
                                is_active=?
                            WHERE id=?
                        ',
            parameters: [
                $email,
                $phone,
                $firstName,
                $lastName,
                $languageCode,
                $isActive ? 1 : 0,
                $id,
            ],
        );
    }

    public function updateLanguage(int $id, string $languageCode): void
    {
        $this->db->execute(
            sql: 'UPDATE auth_users SET language=? WHERE id=?',
            parameters: [
                $languageCode,
                $id,
            ],
        );
    }

    /**
     * Counts a password attempt atomically, only below the limit or after the lock-out (last wrong attempt at or before
     * `$lockedBefore`, or none stored): `false` if the user is locked out. Reset by the right password
     * (`resetWrongPasswordAttempts()`) and by a new password (`setPassword()`, `removePassword()`).
     */
    public function registerWrongPasswordAttempt(
        int $id,
        int $maxAllowedWrongPasswordAttempts,
        DateTimeImmutable $lockedBefore,
        DateTimeImmutable $attemptTime,
    ): bool {
        return $this->db->execute(
            sql: '
                    UPDATE auth_users
                    SET wrong_login_attempts=LEAST(wrong_login_attempts+1, 255), last_wrong_login_attempt=?
                    WHERE id=?
                      AND (wrong_login_attempts<? OR last_wrong_login_attempt IS NULL OR last_wrong_login_attempt<=?)
                ',
            parameters: [
                DbDateTime::toDateTimeString(dateTime: $attemptTime),
                $id,
                $maxAllowedWrongPasswordAttempts,
                DbDateTime::toDateTimeString(dateTime: $lockedBefore),
            ],
        )->rowCount() === 1;
    }

    /**
     * Resets the counter of wrong password attempts after the right password.
     */
    public function resetWrongPasswordAttempts(int $id): void
    {
        $this->db->execute(
            sql: 'UPDATE auth_users SET wrong_login_attempts=0, last_wrong_login_attempt=NULL WHERE id=?',
            parameters: [$id],
        );
    }

    /**
     * Stores an upgraded hash of the same password (lazy upgrade at login); keeps the wrong login attempts.
     */
    public function updatePasswordHash(int $id, Password $password): void
    {
        $this->db->execute(
            sql: 'UPDATE auth_users SET password_salt=?, password_hash=? WHERE id=?',
            parameters: [$password->salt, $password->hash, $id],
        );
    }

    public function setPassword(
        int $id,
        Password $newPassword,
    ): void {
        $this->db->execute(
            sql: 'UPDATE auth_users SET password_salt=?, password_hash=?, wrong_login_attempts=0, last_wrong_login_attempt=NULL WHERE id=?',
            parameters: [
                $newPassword->salt,
                $newPassword->hash,
                $id,
            ],
        );
    }

    public function removePassword(int $id): void
    {
        $this->db->execute(
            sql: 'UPDATE auth_users SET password_salt=?, password_hash=?, wrong_login_attempts=0, last_wrong_login_attempt=NULL WHERE id=?',
            parameters: [
                null,
                null,
                $id,
            ],
        );
    }
}
