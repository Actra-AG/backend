<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\audit;

use actra\backend\libs\auth\MyAuthUser;
use actra\backend\libs\db\BackendRepositories;
use actra\backend\libs\db\DbAuthUser;
use actra\yuf\clock\Clock;
use actra\yuf\clock\SystemClock;

/**
 * Writes the security-relevant actions of a request to the audit log (`BackendViewContext::$auditLog`): who did it
 * (during an impersonation also the impersonating user), to which user, from which IP address.
 */
final readonly class AuditLog
{
    /**
     * @param ?MyAuthUser $actor The logged-in user, `null` without login (e.g. an API request with a wrong key)
     */
    public function __construct(
        private BackendRepositories $repositories,
        private ?MyAuthUser $actor,
        private string $ipAddress,
    ) {}

    /**
     * Logs a refused API request, at most once per hour per IP address (IPv6: per /64) and target: a client that keeps sending a
     * wrong key does not fill the log.
     *
     * @param array<string, string> $details Keyed by `AuditDetailEnum::$value`
     */
    public function logApiAuthenticationFailure(
        ?DbAuthUser $target,
        array $details,
        Clock $clock = new SystemClock(),
    ): void {
        if (
            $this->repositories->auditLog()->hasEntrySince(
                action: AuditActionEnum::API_AUTHENTICATION_FAILED,
                ipAddress: $this->ipAddress,
                targetUserId: $target?->id,
                since: $clock->now()->modify(modifier: '-1 hour'),
            )
        ) {
            return;
        }
        $this->log(action: AuditActionEnum::API_AUTHENTICATION_FAILED, target: $target, details: $details);
    }

    /**
     * @param ?DbAuthUser $target The user the action is about, `null` if unknown
     * @param array<string, string> $details Keyed by `AuditDetailEnum::$value`
     * @param ?BackendRepositories $repositories Those of a running transaction, so the entry is written with the
     *     action or not at all
     */
    public function log(
        AuditActionEnum $action,
        ?DbAuthUser $target,
        array $details = [],
        ?BackendRepositories $repositories = null,
    ): void {
        $repositories ??= $this->repositories;
        $actor = $this->actor;
        $impersonator = $actor?->parentSessionId === null
            ? null
            : $repositories->sessions()->selectById(id: $actor->parentSessionId)?->dbAuthUser;
        $repositories->auditLog()->insert(auditEntry: new AuditEntry(
            action: $action,
            actorUserId: $actor?->id,
            actorName: $actor === null ? '' : AuditEntry::nameOf(dbAuthUser: $actor->dbAuthUser),
            impersonatorUserId: $impersonator?->id,
            impersonatorName: $impersonator === null ? '' : AuditEntry::nameOf(dbAuthUser: $impersonator),
            targetUserId: $target?->id,
            targetName: $target === null ? '' : AuditEntry::nameOf(dbAuthUser: $target),
            ipAddress: $this->ipAddress,
            details: $details,
        ));
    }
}
