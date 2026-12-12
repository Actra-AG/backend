<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\libs\db;

use actra\backend\libs\db\BackendRepositories;
use actra\backend\libs\db\DbAuthApiKey;
use actra\backend\libs\db\DbAuthApiKeyRepository;
use actra\backend\tests\Double\TestApiKeys;
use actra\backend\tests\Double\TestDatabase;
use actra\backend\tests\Double\TestUsers;
use actra\yuf\auth\SecretTokenHash;
use PHPUnit\Framework\TestCase;

final class DbAuthApiKeyTest extends TestCase
{
    private const string SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    public function testAKeyIsCheckedWithItsSha256Hash(): void
    {
        $apiKey = new DbAuthApiKey(
            id: 1,
            userId: 5,
            name: 'Test key',
            rightNames: ['backend_access'],
            publicId: 'ABC123',
            key: SecretTokenHash::fromSecret(secret: DbAuthApiKeyTest::SECRET),
            expiresAt: null,
            lastUsedAt: null,
        );

        $this->assertTrue($apiKey->isValid(secret: DbAuthApiKeyTest::SECRET));
        $this->assertFalse($apiKey->isValid(secret: 'wrong'));
    }

    public function testAStoredKeyWithoutSha256HashIsNeverAccepted(): void
    {
        $db = TestDatabase::connect();
        $repositories = BackendRepositories::fromDb(db: $db);
        $userId = new TestUsers(db: $db)->create(email: 'api-legacy-' . bin2hex(string: random_bytes(length: 4)) . '@example.com');
        $apiKey = TestApiKeys::create(repositories: $repositories, userId: $userId);
        $publicId = explode(separator: '_', string: $apiKey)[2] ?? self::fail('No public ID');
        // A hash in another format, like that of the keys before v1.11.0
        $db->execute(sql: 'UPDATE auth_api_keys SET api_key=? WHERE public_id=?', parameters: ['$argon2id$v=19$legacy', $publicId]);

        $this->assertNull($repositories->apiKeys()->findByBearer(bearer: $apiKey));
    }

    public function testRightsAndKeysAreDeletedWithTheirRightOrKey(): void
    {
        $db = TestDatabase::connect();
        $repositories = BackendRepositories::fromDb(db: $db);
        $userId = new TestUsers(db: $db)->create(email: 'api-cascade-' . bin2hex(string: random_bytes(length: 4)) . '@example.com');
        $rightName = 'tmp_' . bin2hex(string: random_bytes(length: 4));
        $db->execute(sql: 'INSERT INTO auth_rights SET name=?, title=?', parameters: [$rightName, 'Temporary']);
        $apiKey = TestApiKeys::create(repositories: $repositories, userId: $userId, rightNames: ['backend_access', $rightName]);
        $otherKey = TestApiKeys::create(repositories: $repositories, userId: $userId, rightNames: ['backend_access']);

        $db->execute(sql: 'DELETE FROM auth_rights WHERE name=?', parameters: [$rightName]);
        $dbAuthApiKey = $repositories->apiKeys()->findByBearer(bearer: $apiKey) ?? self::fail('The key is gone');
        $this->assertSame(['backend_access'], $dbAuthApiKey->rightNames);

        $repositories->apiKeys()->delete(dbAuthApiKey: $dbAuthApiKey);
        $this->assertNull($repositories->apiKeys()->findByBearer(bearer: $apiKey));
        $this->assertNotNull($repositories->apiKeys()->findByBearer(bearer: $otherKey));
        $this->assertSame(
            0,
            $db->selectRow(
                sql: 'SELECT COUNT(*) AS amount FROM auth_api_key_rights WHERE api_key_id=?',
                parameters: [$dbAuthApiKey->id],
            )?->getInt(column: 'amount'),
        );
    }

    public function testNoKeyAboveTheLimit(): void
    {
        $db = TestDatabase::connect();
        $repositories = BackendRepositories::fromDb(db: $db);
        $userId = new TestUsers(db: $db)->create(email: 'api-limit-' . bin2hex(string: random_bytes(length: 4)) . '@example.com');
        for ($i = 0; $i < DbAuthApiKeyRepository::MAX_KEYS_PER_USER; $i++) {
            TestApiKeys::create(repositories: $repositories, userId: $userId);
        }

        $this->assertNull($repositories->apiKeys()->create(userId: $userId, name: 'One more', rightNames: ['backend_access'], expiresAt: null));
        $this->assertSame(DbAuthApiKeyRepository::MAX_KEYS_PER_USER, $repositories->apiKeys()->countByUserId(userId: $userId));
    }
}
