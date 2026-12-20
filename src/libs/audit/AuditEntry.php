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
    /** Longest value of a detail in characters: project-supplied texts (e.g. a title) must not overflow the `details` column */
    public const int MAX_DETAIL_LENGTH = 1000;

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
        $details = array_map(
            callback: static fn(string $value): string => mb_strlen(string: $value) > AuditEntry::MAX_DETAIL_LENGTH
                ? mb_substr(string: $value, start: 0, length: AuditEntry::MAX_DETAIL_LENGTH - 1) . '…'
                : $value,
            array: $this->details,
        );

        // Invalid UTF-8 (e.g. an old file name) is replaced instead of making the insert throw
        return json_encode(
            value: (object) $details,
            flags: JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }
}
