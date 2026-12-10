<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\libs\db;

use actra\backend\libs\db\BackendRepositories;
use actra\backend\libs\db\DbAuthApiKey;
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
            userId: 5,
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
        $apiKey = $repositories->apiKeys()->createForUserId(userId: $userId, expiresAt: null);
        $publicId = explode(separator: '_', string: $apiKey)[2] ?? self::fail('No public ID');
        // A hash in another format, like that of the keys before v1.11.0
        $db->execute(sql: 'UPDATE auth_api_keys SET api_key=? WHERE public_id=?', parameters: ['$argon2id$v=19$legacy', $publicId]);

        $this->assertNull($repositories->apiKeys()->findByBearer(bearer: $apiKey));
    }
}
