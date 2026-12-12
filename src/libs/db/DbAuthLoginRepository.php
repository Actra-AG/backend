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
use actra\yuf\security\RateLimiter;
use DateTimeImmutable;
use InvalidArgumentException;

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

    /**
     * Whether the user logged in successfully since the given time from an address in the IP bucket
     * (`RateLimiter::ipBucket()`: the address, IPv6 per /64).
     */
    public function hasSuccessfulLoginFromIpBucket(int $userId, string $ipBucket, DateTimeImmutable $since): bool
    {
        $successResults = [
            AuthResultEnum::SUCCESSFUL_PASSWORD_LOGIN->value,
            AuthResultEnum::SUCCESSFUL_SSO_LOGIN->value,
            AuthResultEnum::SUCCESSFUL_OTP_LOGIN->value,
            AuthResultEnum::SUCCESSFUL_MICROSOFT_LOGIN->value,
        ];
        // The addresses are compared by bucket in PHP (an IPv6 /64 cannot be matched in SQL); bounded per user
        $rows = $this->db->selectRows(
            sql: '
                SELECT DISTINCT auth_logins.ip_address
                FROM auth_logins
                WHERE auth_logins.user_id=?
                  AND auth_logins.created_at>=?
                  AND auth_logins.result IN (' . $this->db->createInQuery(values: $successResults) . ')
                LIMIT 500
            ',
            parameters: [$userId, DbDateTime::toDateTimeString(dateTime: $since), ...$successResults],
        );
        foreach ($rows as $row) {
            try {
                if (RateLimiter::ipBucket(ipAddress: $row->getString(column: 'ip_address')) === $ipBucket) {
                    return true;
                }
            } catch (InvalidArgumentException) {
                // A stored value that is no IP address never matches
            }
        }

        return false;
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
