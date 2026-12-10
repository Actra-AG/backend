<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\db;

use actra\yuf\auth\AuthResultEnum;
use actra\yuf\db\DbDateTime;
use actra\yuf\db\FrameworkDb;
use DateTimeImmutable;

final class DbAuthLoginRepository
{
    public function __construct(private readonly FrameworkDb $db) {}

    public function insert(
        ?int $userId,
        string $sessionId,
        string $ipAddress,
        string $inputEmail,
        AuthResultEnum $authResult,
    ): void {
        $this->db->execute(
            sql: '
                INSERT INTO auth_logins
                SET user_id=?,
                    php_session_id=?,
                    ip_address=?,
                    email=?,
                    result=?
            ',
            parameters: [
                $userId,
                $sessionId,
                $ipAddress,
                $inputEmail,
                $authResult->value,
            ],
        );
    }

    public function unsetUserId(int $userId): void
    {
        $this->db->execute(
            sql: '
                UPDATE auth_logins SET user_id=NULL WHERE user_id=?
            ',
            parameters: [
                $userId,
            ],
        );
    }

    /**
     * Deletes the login attempts before the given time (`ActraBackend::purgeLogs()`); returns how many.
     */
    public function deleteOlderThan(DateTimeImmutable $before): int
    {
        return $this->db->execute(
            sql: 'DELETE FROM auth_logins WHERE created_at<?',
            parameters: [DbDateTime::toDateTimeString(dateTime: $before)],
        )->rowCount();
    }
}
