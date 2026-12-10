<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\audit;

use actra\backend\libs\db\DbAuthUser;

/**
 * One entry of the audit log. The names are kept as text, so the entry stays readable after the user is deleted.
 */
final readonly class AuditEntry
{
    /**
     * @param array<string, string> $details Keyed by `AuditDetailEnum::$value`
     */
    public function __construct(
        public AuditActionEnum $action,
        public ?int $actorUserId,
        public string $actorName,
        public ?int $impersonatorUserId,
        public string $impersonatorName,
        public ?int $targetUserId,
        public string $targetName,
        public string $ipAddress,
        public array $details,
    ) {}

    /**
     * The name of a user in the log: "First Last <email>".
     */
    public static function nameOf(DbAuthUser $dbAuthUser): string
    {
        return trim(string: $dbAuthUser->firstName . ' ' . $dbAuthUser->lastName) . ' <' . $dbAuthUser->email . '>';
    }

    public function detailsToJson(): string
    {
        return json_encode(value: (object) $this->details, flags: JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
