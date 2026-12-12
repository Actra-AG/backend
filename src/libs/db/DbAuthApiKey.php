<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\db;

use actra\backend\i18n\CommonMessages;
use actra\backend\i18n\MessageTemplate;
use actra\backend\libs\common\DateFormatter;
use actra\yuf\auth\AccessRightCollection;
use actra\yuf\auth\SecretTokenHash;
use DateTimeImmutable;

/**
 * An API key of a user, stored as `SecretTokenHash` (SHA-256 of the random secret, checked on every API request). A
 * user may have several keys, each with a name and its own rights: on a request, the key has only those of them its
 * user still has (`ActraBackend::authenticateBearerOrThrow()`).
 */
final readonly class DbAuthApiKey
{
    /**
     * @param list<string> $rightNames The rights of the key (names of `auth_rights`)
     */
    public function __construct(
        public int $id,
        public int $userId,
        public string $name,
        public array $rightNames,
        public string $publicId,
        public SecretTokenHash $key,
        public ?DateTimeImmutable $expiresAt,
        public ?DateTimeImmutable $lastUsedAt,
    ) {}

    /**
     * Whether the key has expired at the given time (a key without expiry never expires).
     */
    public function isExpired(DateTimeImmutable $now): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= $now;
    }

    /**
     * Expiry and last use of the key for the user and profile pages, e.g. "valid until 31.12.2026, last used
     * 10.12.2026 14:00" (the key itself is never shown again).
     */
    public function describe(CommonMessages $messages, DateFormatter $dateFormatter, DateTimeImmutable $now): string
    {
        $expiresAt = $this->expiresAt;
        $expiry = match (true) {
            $expiresAt === null => $messages->apiKeyNoExpiry,
            // Valid through the day before expires_at (00:00 of the following day)
            $this->isExpired(now: $now) => MessageTemplate::fill(
                template: $messages->apiKeyExpiredOn,
                values: ['date' => $dateFormatter->formatDate(dateTime: $expiresAt->modify(modifier: '-1 day'))],
            ),
            default => MessageTemplate::fill(
                template: $messages->apiKeyValidUntil,
                values: ['date' => $dateFormatter->formatDate(dateTime: $expiresAt->modify(modifier: '-1 day'))],
            ),
        };
        $lastUsedAt = $this->lastUsedAt;
        $lastUse = $lastUsedAt === null ? $messages->apiKeyNeverUsed : MessageTemplate::fill(
            template: $messages->apiKeyLastUsed,
            values: ['date' => $dateFormatter->formatDateTime(dateTime: $lastUsedAt)],
        );

        return $expiry . ', ' . $lastUse;
    }

    /**
     * The rights of a request with the key: those of the key that its user still has (a right the user lost is gone
     * from the key at once; a right the user got later is not added).
     */
    public function getEffectiveRights(AccessRightCollection $userRights): AccessRightCollection
    {
        return AccessRightCollection::createFromStringArray(input: array_values(array: array_filter(
            array: $this->rightNames,
            callback: static fn(string $rightName): bool => $userRights->hasAccessRight(accessRight: $rightName),
        )));
    }

    public function isValid(#[\SensitiveParameter] string $secret): bool
    {
        return $this->key->isValid(secret: $secret);
    }
}
