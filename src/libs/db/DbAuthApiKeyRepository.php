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
use InvalidArgumentException;
use Throwable;

/**
 * The API keys of the users: several per user (at most `MAX_KEYS_PER_USER`), each with a name and its rights
 * (`auth_api_key_rights`, a subset of the rights of its user when it was created).
 */
final class DbAuthApiKeyRepository
{
    /** The most API keys of one user */
    public const int MAX_KEYS_PER_USER = 10;
    /** The longest name of a key */
    public const int NAME_MAX_LENGTH = 100;
    private const string API_KEY_PREFIX = 'api_key';
    private const int PUBLIC_ID_LENGTH = 6;
    private const int SECRET_BYTES = 32;
    private const string PUBLIC_ID_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    private const string PUBLIC_ID_PATTERN = '/^[A-Z0-9]{6}$/D';

    public function __construct(private readonly FrameworkDb $db) {}

    public function getDbQuery(): DbQuery
    {
        return DbQuery::createFromSqlQuery(
            query: '
                SELECT auth_api_keys.id,
                       auth_api_keys.user_id,
                       auth_api_keys.name,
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
     *
     * @param list<string> $rightNames
     */
    private function createItem(DbRow $row, array $rightNames): ?DbAuthApiKey
    {
        $secretTokenHash = SecretTokenHash::tryFrom(hash: $row->getString(column: 'api_key'));

        return $secretTokenHash === null ? null : new DbAuthApiKey(
            id: $row->getInt(column: 'id'),
            userId: $row->getInt(column: 'user_id'),
            name: $row->getString(column: 'name'),
            rightNames: $rightNames,
            publicId: $row->getString(column: 'public_id'),
            key: $secretTokenHash,
            expiresAt: $row->getNullableDateTimeImmutable(column: 'expires_at'),
            lastUsedAt: $row->getNullableDateTimeImmutable(column: 'last_used_at'),
        );
    }

    /**
     * The keys of the query with their rights: two queries, not one per key.
     */
    private function select(DbQuery $dbQuery): DbAuthApiKeyCollection
    {
        $dbQuery->addOrderPart(column: 'auth_api_keys.name');
        $dbQuery->addOrderPart(column: 'auth_api_keys.id');
        $rows = $dbQuery->selectRowsFromDb(db: $this->db, offset: 0, rowCount: 1000);
        $rightNamesByKeyId = $this->selectRightNames(
            keyIds: array_map(callback: static fn(DbRow $row): int => $row->getInt(column: 'id'), array: $rows),
        );
        $dbAuthApiKeyCollection = new DbAuthApiKeyCollection();
        foreach ($rows as $row) {
            $dbAuthApiKey = $this->createItem(
                row: $row,
                rightNames: $rightNamesByKeyId[$row->getInt(column: 'id')] ?? [],
            );
            if ($dbAuthApiKey !== null) {
                $dbAuthApiKeyCollection->add(dbAuthApiKey: $dbAuthApiKey);
            }
        }

        return $dbAuthApiKeyCollection;
    }

    /**
     * @param list<int> $keyIds
     *
     * @return array<int, list<string>> The right names by key ID
     */
    private function selectRightNames(array $keyIds): array
    {
        if ($keyIds === []) {
            return [];
        }
        $rightNamesByKeyId = [];
        foreach (
            $this->db->selectRows(
                sql: '
                    SELECT auth_api_key_rights.api_key_id,
                           auth_api_key_rights.right_name
                    FROM auth_api_key_rights
                    WHERE auth_api_key_rights.api_key_id IN (' . $this->db->createInQuery(values: $keyIds) . ')
                    ORDER BY auth_api_key_rights.right_name
                ',
                parameters: $keyIds,
            ) as $row
        ) {
            $rightNamesByKeyId[$row->getInt(column: 'api_key_id')][] = $row->getString(column: 'right_name');
        }

        return $rightNamesByKeyId;
    }

    private function selectByPublicId(string $publicId): ?DbAuthApiKey
    {
        $dbQuery = $this->getDbQuery();
        $dbQuery->addWherePart(wherePart: 'auth_api_keys.public_id=?', parameters: [$publicId]);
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

        return $publicId !== null && DbAuthApiKeyRepository::isPublicId(value: $publicId) ? $publicId : null;
    }

    /**
     * Whether the value has the format of a public ID (e.g. from a path), before it is looked up.
     */
    public static function isPublicId(string $value): bool
    {
        return preg_match(pattern: DbAuthApiKeyRepository::PUBLIC_ID_PATTERN, subject: $value) === 1;
    }

    /**
     * @return array{publicId: string, secret: string}|null
     */
    private function parseBearer(#[\SensitiveParameter] string $bearer): ?array
    {
        $parts = explode(separator: '_', string: $bearer);
        if (
            count(value: $parts) !== 4
            || $parts[0] . '_' . $parts[1] !== DbAuthApiKeyRepository::API_KEY_PREFIX
            || $parts[2] === ''
            || $parts[3] === ''
        ) {
            return null;
        }

        return ['publicId' => $parts[2], 'secret' => $parts[3]];
    }

    public function hasByUserId(int $userId): bool
    {
        return $this->countByUserId(userId: $userId) > 0;
    }

    public function countByUserId(int $userId): int
    {
        return $this->db->selectRow(
            sql: 'SELECT COUNT(*) AS amount FROM auth_api_keys WHERE auth_api_keys.user_id=?',
            parameters: [$userId],
        )?->getInt(column: 'amount') ?? 0;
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
     * Creates an API key of the user with its rights and returns it; it is shown only once. The other keys of the user
     * stay valid. `null` if the user already has `MAX_KEYS_PER_USER` keys (counted under a lock of the user row, so
     * parallel requests cannot pass the limit).
     *
     * @param list<string> $rightNames The rights of the key, at least one; the caller checks that the user has them
     * @param ?DateTimeImmutable $expiresAt From this time on the key is refused, `null` for no expiry
     *
     * @throws InvalidArgumentException for an empty name or list of rights, or a name longer than `NAME_MAX_LENGTH`
     */
    public function create(int $userId, string $name, array $rightNames, ?DateTimeImmutable $expiresAt): ?string
    {
        $name = trim(string: $name);
        if ($name === '' || mb_strlen(string: $name) > DbAuthApiKeyRepository::NAME_MAX_LENGTH || $rightNames === []) {
            throw new InvalidArgumentException(message: 'An API key needs a name and at least one right.');
        }
        $publicId = $this->createPublicId();
        $secret = bin2hex(string: random_bytes(length: DbAuthApiKeyRepository::SECRET_BYTES));
        $db = $this->db;
        $db->beginTransaction();
        try {
            $db->selectRow(sql: 'SELECT id FROM auth_users WHERE id=? FOR UPDATE', parameters: [$userId]);
            if ($this->countByUserId(userId: $userId) >= DbAuthApiKeyRepository::MAX_KEYS_PER_USER) {
                $db->commit();

                return null;
            }
            $db->execute(
                sql: '
                    INSERT INTO auth_api_keys
                    SET user_id=?,
                        name=?,
                        public_id=?,
                        api_key=?,
                        expires_at=?
                ',
                parameters: [
                    $userId,
                    $name,
                    $publicId,
                    SecretTokenHash::fromSecret(secret: $secret)->hash,
                    DbDateTime::toNullableDateTimeString(dateTime: $expiresAt),
                ],
            );
            $keyId = $db->getLastInsertId();
            foreach (array_values(array: array_unique(array: $rightNames)) as $rightName) {
                $db->execute(
                    sql: 'INSERT INTO auth_api_key_rights SET api_key_id=?, right_name=?',
                    parameters: [$keyId, $rightName],
                );
            }
            $db->commit();
        } catch (Throwable $throwable) {
            $db->rollBack();
            throw $throwable;
        }

        return DbAuthApiKeyRepository::API_KEY_PREFIX . '_' . $publicId . '_' . $secret;
    }

    /**
     * The API keys of the user, ordered by name.
     */
    public function selectByUserId(int $userId): DbAuthApiKeyCollection
    {
        $dbQuery = $this->getDbQuery();
        $dbQuery->addWherePart(wherePart: 'auth_api_keys.user_id=?', parameters: [$userId]);

        return $this->select(dbQuery: $dbQuery);
    }

    /**
     * The key of the user with the public ID, `null` if the user has none with it.
     */
    public function findOfUser(int $userId, string $publicId): ?DbAuthApiKey
    {
        if (!DbAuthApiKeyRepository::isPublicId(value: $publicId)) {
            return null;
        }
        $dbAuthApiKey = $this->selectByPublicId(publicId: $publicId);

        return $dbAuthApiKey !== null && $dbAuthApiKey->userId === $userId ? $dbAuthApiKey : null;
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

    /**
     * Deletes one key (with its rights).
     */
    public function delete(DbAuthApiKey $dbAuthApiKey): void
    {
        $this->db->execute(sql: 'DELETE FROM auth_api_keys WHERE id=?', parameters: [$dbAuthApiKey->id]);
    }

    /**
     * Deletes all keys of the user (with their rights).
     */
    public function deleteByUserId(int $userId): void
    {
        $this->db->execute(sql: 'DELETE FROM auth_api_keys WHERE user_id=?', parameters: [$userId]);
    }
}
