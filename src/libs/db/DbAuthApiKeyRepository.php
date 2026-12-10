<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\db;

use actra\yuf\auth\SecretTokenHash;
use actra\yuf\common\StringUtils;
use actra\yuf\db\DbDateTime;
use actra\yuf\db\DbQuery;
use actra\yuf\db\DbRow;
use actra\yuf\db\FrameworkDb;
use DateTimeImmutable;

final class DbAuthApiKeyRepository
{
    public function __construct(private readonly FrameworkDb $db) {}

    private const string API_KEY_PREFIX = 'api_key';
    private const int PUBLIC_ID_LENGTH = 6;
    private const int SECRET_BYTES = 32;
    private const string PUBLIC_ID_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    public function getDbQuery(): DbQuery
    {
        return DbQuery::createFromSqlQuery(
            query: '
                SELECT auth_api_keys.user_id,
                       auth_api_keys.public_id,
                       auth_api_keys.api_key,
                       auth_api_keys.expires_at,
                       auth_api_keys.last_used_at
                FROM auth_api_keys
            ',
        );
    }

    /**
     * `null` for a row without valid SHA-256 hash: such a key is never accepted.
     */
    private function createItem(DbRow $row): ?DbAuthApiKey
    {
        $secretTokenHash = SecretTokenHash::tryFrom(hash: $row->getString(column: 'api_key'));

        return $secretTokenHash === null ? null : new DbAuthApiKey(
            userId: $row->getInt(column: 'user_id'),
            publicId: $row->getString(column: 'public_id'),
            key: $secretTokenHash,
            expiresAt: $row->getNullableDateTimeImmutable(column: 'expires_at'),
            lastUsedAt: $row->getNullableDateTimeImmutable(column: 'last_used_at'),
        );
    }

    private function select(DbQuery $dbQuery): DbAuthApiKeyCollection
    {
        $dbAuthApiKeyCollection = new DbAuthApiKeyCollection();
        foreach (
            $dbQuery->selectRowsFromDb(
                db: $this->db,
                offset: 0,
                rowCount: 1000,
            ) as $row
        ) {
            $dbAuthApiKey = $this->createItem(row: $row);
            if ($dbAuthApiKey !== null) {
                $dbAuthApiKeyCollection->add(dbAuthApiKey: $dbAuthApiKey);
            }
        }
        return $dbAuthApiKeyCollection;
    }

    private function selectByPublicId(string $publicId): ?DbAuthApiKey
    {
        $dbQuery = $this->getDbQuery();
        $dbQuery->addWherePart(
            wherePart: 'auth_api_keys.public_id=?',
            parameters: [
                $publicId,
            ],
        );
        $dbAuthApiKeyCollection = $this->select(dbQuery: $dbQuery);
        return $dbAuthApiKeyCollection->isEmpty() ? null : $dbAuthApiKeyCollection->getFirst();
    }

    /**
     * The API key of a bearer token (`api_key_<public-id>_<secret>`) if it exists and the secret matches, `null`
     * otherwise. Only the key: the user checks are in `ActraBackend::authenticateBearerOrThrow()`.
     */
    public function findByBearer(#[\SensitiveParameter] string $bearer): ?DbAuthApiKey
    {
        $apiKeyParts = $this->parseBearer(bearer: $bearer);
        if ($apiKeyParts === null) {
            return null;
        }
        $dbAuthApiKey = $this->selectByPublicId(publicId: $apiKeyParts['publicId']);
        if ($dbAuthApiKey === null || !$dbAuthApiKey->isValid(secret: $apiKeyParts['secret'])) {
            return null;
        }

        return $dbAuthApiKey;
    }

    /**
     * The public ID of a bearer token in the format of an API key (for the audit log), `null` otherwise; the secret is
     * never returned.
     */
    public function findPublicId(#[\SensitiveParameter] string $bearer): ?string
    {
        $publicId = $this->parseBearer(bearer: $bearer)['publicId'] ?? null;

        return $publicId !== null && preg_match(pattern: '/^[A-Z0-9]{6}$/D', subject: $publicId) === 1
            ? $publicId
            : null;
    }

    /**
     * @return array{publicId: string, secret: string}|null
     */
    private function parseBearer(#[\SensitiveParameter] string $bearer): ?array
    {
        $parts = explode(
            separator: '_',
            string: $bearer,
        );

        if (count(value: $parts) !== 4) {
            return null;
        }

        if ($parts[0] . '_' . $parts[1] !== DbAuthApiKeyRepository::API_KEY_PREFIX) {
            return null;
        }

        if ($parts[2] === '' || $parts[3] === '') {
            return null;
        }

        return [
            'publicId' => $parts[2],
            'secret' => $parts[3],
        ];
    }

    public function hasByUserId(int $userId): bool
    {
        $dbQuery = $this->getDbQuery();
        $dbQuery->addWherePart(
            wherePart: 'auth_api_keys.user_id=?',
            parameters: [$userId],
        );
        $dbAuthApiKeyCollection = $this->select(dbQuery: $dbQuery);
        return $dbAuthApiKeyCollection->isEmpty() === false;
    }

    private function createPublicId(): string
    {
        do {
            $publicId = StringUtils::randomFromAlphabet(
                length: DbAuthApiKeyRepository::PUBLIC_ID_LENGTH,
                alphabet: DbAuthApiKeyRepository::PUBLIC_ID_CHARS,
            );
        } while ($this->selectByPublicId(publicId: $publicId) !== null);

        return $publicId;
    }

    /**
     * Creates (or replaces) the API key of the user and returns it; it is shown only once.
     *
     * @param ?DateTimeImmutable $expiresAt From this time on the key is refused, `null` for no expiry
     */
    public function createForUserId(int $userId, ?DateTimeImmutable $expiresAt): string
    {
        $publicId = $this->createPublicId();
        $secret = bin2hex(string: random_bytes(length: DbAuthApiKeyRepository::SECRET_BYTES));
        $apiKey = DbAuthApiKeyRepository::API_KEY_PREFIX . '_' . $publicId . '_' . $secret;
        $keyHash = SecretTokenHash::fromSecret(secret: $secret);
        $db = $this->db;
        $db->execute(
            sql: '
                REPLACE INTO auth_api_keys
                SET user_id=?,
                    public_id=?,
                    api_key=?,
                    expires_at=?,
                    last_used_at=NULL
            ',
            parameters: [
                $userId,
                $publicId,
                $keyHash->hash,
                DbDateTime::toNullableDateTimeString(dateTime: $expiresAt),
            ],
        );

        return $apiKey;
    }

    /**
     * The API key of the user, `null` if there is none.
     */
    public function selectByUserId(int $userId): ?DbAuthApiKey
    {
        $dbQuery = $this->getDbQuery();
        $dbQuery->addWherePart(wherePart: 'auth_api_keys.user_id=?', parameters: [$userId]);
        $dbAuthApiKeyCollection = $this->select(dbQuery: $dbQuery);

        return $dbAuthApiKeyCollection->isEmpty() ? null : $dbAuthApiKeyCollection->getFirst();
    }

    /**
     * Stores the use of the key, at most once per hour, so not every API request writes.
     */
    public function registerUse(string $publicId, DateTimeImmutable $now): void
    {
        $this->db->execute(
            sql: '
                UPDATE auth_api_keys
                SET last_used_at=?
                WHERE public_id=?
                  AND (last_used_at IS NULL OR last_used_at<?)
            ',
            parameters: [
                DbDateTime::toDateTimeString(dateTime: $now),
                $publicId,
                DbDateTime::toDateTimeString(dateTime: $now->modify(modifier: '-1 hour')),
            ],
        );
    }

    public function deleteByUserId(int $userId): void
    {
        $this->db->execute(
            sql: '
                DELETE FROM auth_api_keys
                WHERE user_id=?
            ',
            parameters: [
                $userId,
            ],
        );
    }
}
