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
use actra\yuf\auth\SecretTokenHash;
use DateTimeImmutable;

/**
 * An API key of a user, stored as `SecretTokenHash` (SHA-256 of the random secret, checked on every API request).
 */
final readonly class DbAuthApiKey
{
    public function __construct(
        public int $userId,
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
     * The key in the user and profile pages: hidden, with expiry and last use, e.g. "*** (valid until 31.12.2026,
     * last used 10.12.2026 14:00)".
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

        return '*** (' . $expiry . ', ' . $lastUse . ')';
    }

    public function isValid(#[\SensitiveParameter] string $secret): bool
    {
        return $this->key->isValid(secret: $secret);
    }
}
