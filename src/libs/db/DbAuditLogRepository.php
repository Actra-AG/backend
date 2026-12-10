<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\db;

use actra\backend\libs\audit\AuditActionEnum;
use actra\backend\libs\audit\AuditEntry;
use actra\yuf\clock\Clock;
use actra\yuf\clock\SystemClock;
use actra\yuf\db\DbDateTime;
use actra\yuf\db\DbQuery;
use actra\yuf\db\FrameworkDb;
use actra\yuf\security\RateLimiter;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The audit log of security-relevant actions (`auth_audit_log`).
 */
final readonly class DbAuditLogRepository
{
    public function __construct(private FrameworkDb $db) {}

    public function insert(AuditEntry $auditEntry, Clock $clock = new SystemClock()): void
    {
        $this->db->execute(
            sql: '
                INSERT INTO auth_audit_log
                SET created_at=?,
                    action=?,
                    actor_user_id=?,
                    actor_name=?,
                    impersonator_user_id=?,
                    impersonator_name=?,
                    target_user_id=?,
                    target_name=?,
                    ip_address=?,
                    ip_bucket=?,
                    details=?
            ',
            parameters: [
                DbDateTime::toDateTimeString(dateTime: $clock->now()),
                $auditEntry->action->value,
                $auditEntry->actorUserId,
                $auditEntry->actorName,
                $auditEntry->impersonatorUserId,
                $auditEntry->impersonatorName,
                $auditEntry->targetUserId,
                $auditEntry->targetName,
                $auditEntry->ipAddress,
                DbAuditLogRepository::ipBucket(ipAddress: $auditEntry->ipAddress),
                $auditEntry->detailsToJson(),
            ],
        );
    }

    /**
     * The IP address as counted by the rate limits (`RateLimiter::ipBucket()`: an IPv6 address as its /64), the
     * address itself if it is no valid IP address.
     */
    public static function ipBucket(string $ipAddress): string
    {
        try {
            return RateLimiter::ipBucket(ipAddress: $ipAddress);
        } catch (InvalidArgumentException) {
            return $ipAddress;
        }
    }

    /**
     * Whether an entry of the action from this IP bucket (`ipBucket()`) about this user (`null`: without user) exists
     * since then.
     */
    public function hasEntrySince(
        AuditActionEnum $action,
        string $ipAddress,
        ?int $targetUserId,
        DateTimeImmutable $since,
    ): bool {
        return $this->db->selectRow(
            sql: '
                SELECT id
                FROM auth_audit_log
                WHERE action=?
                  AND ip_bucket=?
                  AND target_user_id <=> ?
                  AND created_at>=?
                LIMIT 1
            ',
            parameters: [
                $action->value,
                DbAuditLogRepository::ipBucket(ipAddress: $ipAddress),
                $targetUserId,
                DbDateTime::toDateTimeString(dateTime: $since),
            ],
        ) !== null;
    }

    public function getDbQuery(): DbQuery
    {
        return DbQuery::createFromSqlQuery(
            query: '
                SELECT auth_audit_log.id,
                       auth_audit_log.created_at,
                       auth_audit_log.action,
                       auth_audit_log.actor_user_id,
                       auth_audit_log.actor_name,
                       auth_audit_log.impersonator_user_id,
                       auth_audit_log.impersonator_name,
                       auth_audit_log.target_user_id,
                       auth_audit_log.target_name,
                       auth_audit_log.ip_address,
                       auth_audit_log.details
                FROM auth_audit_log
            ',
        );
    }

    /**
     * Deletes the audit log entries before the given time (`ActraBackend::purgeLogs()`); returns how many.
     */
    public function deleteOlderThan(DateTimeImmutable $before): int
    {
        return $this->db->execute(
            sql: 'DELETE FROM auth_audit_log WHERE created_at<?',
            parameters: [DbDateTime::toDateTimeString(dateTime: $before)],
        )->rowCount();
    }
}
