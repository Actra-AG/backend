<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\libs\auth;

use actra\backend\ActraBackend;
use actra\backend\settings\ApiKeyIpPolicyEnum;
use actra\backend\tests\Double\ActraBackendTestInstance;
use actra\backend\tests\Double\RecordingLogger;
use actra\backend\tests\Double\TestApiKeys;
use actra\backend\tests\Double\TestDatabase;
use actra\backend\tests\Double\TestUsers;
use actra\yuf\auth\LoginRateLimit;
use actra\yuf\clock\SystemClock;
use actra\yuf\core\HttpRequest;
use actra\yuf\exception\UnauthorizedException;
use actra\yuf\security\RateLimit;
use actra\yuf\security\RateLimiter;
use actra\yuf\security\RateLimitFailModeEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `ActraBackend::authenticateBearerOrThrow()`: a valid key alone is not enough, the user must be active with a right
 * and call from the user's IP whitelist, and the API must be on.
 */
final class ApiKeyAuthenticationTest extends TestCase
{
    private const string WHITELISTED_IP = '192.0.2.50';
    private TestUsers $testUsers;

    #[\Override]
    protected function setUp(): void
    {
        $this->testUsers = new TestUsers(db: TestDatabase::connect());
    }

    private static function createBackend(
        bool $hasApi = true,
        ApiKeyIpPolicyEnum $apiKeyIpPolicy = ApiKeyIpPolicyEnum::WHITELIST_REQUIRED,
    ): ActraBackend {
        return ActraBackendTestInstance::create(
            dbSettings: TestDatabase::settings(),
            hasApi: $hasApi,
            apiKeyIpPolicy: $apiKeyIpPolicy,
        );
    }

    /**
     * @param list<string> $ipWhitelist
     *
     * @return string The API key of the new user
     */
    private function createUserWithKey(
        ActraBackend $actraBackend,
        bool $isActive = true,
        bool $withRights = true,
        array $ipWhitelist = [ApiKeyAuthenticationTest::WHITELISTED_IP],
    ): string {
        $userId = $this->testUsers->create(
            email: 'api-' . bin2hex(string: random_bytes(length: 4)) . '@example.com',
            isActive: $isActive,
            withRights: $withRights,
            ipWhitelist: $ipWhitelist,
        );

        return TestApiKeys::create(repositories: $actraBackend->getRepositories(), userId: $userId);
    }

    private static function request(string $apiKey, string $ip = ApiKeyAuthenticationTest::WHITELISTED_IP): HttpRequest
    {
        return new HttpRequest(
            host: 'example.com',
            remoteAddress: $ip,
            headers: ['authorization' => 'Bearer ' . $apiKey],
        );
    }

    public function testTheRequestsOfAClientAreLimitedBeforeTheKeyIsChecked(): void
    {
        $directory = sys_get_temp_dir() . '/backend-api-rate-limit-' . bin2hex(string: random_bytes(length: 8));
        $actraBackend = ActraBackendTestInstance::create(
            dbSettings: TestDatabase::settings(),
            hasApi: true,
            loginRateLimit: new LoginRateLimit(
                rateLimiter: new RateLimiter(
                    directory: $directory,
                    secret: str_repeat(string: 's', times: 32),
                    clock: new SystemClock(),
                    purgeProbabilityPercent: 0,
                ),
                failMode: RateLimitFailModeEnum::CLOSED,
                logger: new RecordingLogger(),
            ),
            apiClientLimits: [new RateLimit(maxHits: 1, windowSeconds: 60)],
        );
        $apiKey = $this->createUserWithKey(actraBackend: $actraBackend);
        try {
            $actraBackend->authenticateBearerOrThrow(httpRequest: ApiKeyAuthenticationTest::request(apiKey: $apiKey));

            $this->expectException(UnauthorizedException::class);
            $actraBackend->authenticateBearerOrThrow(httpRequest: ApiKeyAuthenticationTest::request(apiKey: $apiKey));
        } finally {
            $files = glob(pattern: $directory . '/*');
            foreach ($files === false ? [] : $files as $file) {
                unlink(filename: $file);
            }
            rmdir(directory: $directory);
        }
    }

    public function testValidKeyOfAnActiveUserFromTheWhitelist(): void
    {
        $actraBackend = ApiKeyAuthenticationTest::createBackend();
        $apiKey = $this->createUserWithKey(actraBackend: $actraBackend);

        $myAuthUser = $actraBackend->authenticateBearerOrThrow(httpRequest: ApiKeyAuthenticationTest::request(apiKey: $apiKey));

        $this->assertTrue($myAuthUser->isActive);
        $this->assertTrue($myAuthUser->canManageUsers());
    }

    public function testTheRequestHasOnlyTheRightsOfTheKey(): void
    {
        $actraBackend = ApiKeyAuthenticationTest::createBackend();
        $userId = $this->testUsers->create(
            email: 'api-scope-' . bin2hex(string: random_bytes(length: 4)) . '@example.com',
            ipWhitelist: [ApiKeyAuthenticationTest::WHITELISTED_IP],
        );
        $apiKey = TestApiKeys::create(
            repositories: $actraBackend->getRepositories(),
            userId: $userId,
            rightNames: ['backend_access'],
        );

        $myAuthUser = $actraBackend->authenticateBearerOrThrow(httpRequest: ApiKeyAuthenticationTest::request(apiKey: $apiKey));

        $this->assertTrue($myAuthUser->isActive);
        $this->assertFalse($myAuthUser->canManageUsers());
    }

    public function testAKeyWhoseRightsTheUserLostIsRefused(): void
    {
        $actraBackend = ApiKeyAuthenticationTest::createBackend();
        $db = TestDatabase::connect();
        $userId = $this->testUsers->create(
            email: 'api-lost-' . bin2hex(string: random_bytes(length: 4)) . '@example.com',
            ipWhitelist: [ApiKeyAuthenticationTest::WHITELISTED_IP],
        );
        $apiKey = TestApiKeys::create(
            repositories: $actraBackend->getRepositories(),
            userId: $userId,
            rightNames: ['manage_users'],
        );
        // The user keeps only "backend_access" (a new group instead of the administrators)
        $db->execute(sql: 'INSERT INTO auth_groups SET title=?', parameters: ['Lost ' . $userId]);
        $groupId = $db->getLastInsertId();
        $db->execute(sql: 'INSERT INTO auth_group_right SET group_id=?, right_name=?', parameters: [$groupId, 'backend_access']);
        $db->execute(sql: 'UPDATE auth_group_user SET group_id=? WHERE user_id=?', parameters: [$groupId, $userId]);

        try {
            $actraBackend->authenticateBearerOrThrow(httpRequest: ApiKeyAuthenticationTest::request(apiKey: $apiKey));
            self::fail('The key without rights was accepted');
        } catch (UnauthorizedException) {
        }
        $this->assertSame(
            '{"reason":"no_rights"}',
            $db->selectRow(
                sql: 'SELECT details FROM auth_audit_log WHERE target_user_id=? ORDER BY id DESC LIMIT 1',
                parameters: [$userId],
            )?->getString(column: 'details'),
        );
    }

    public function testKeyWithoutWhitelistWorksFromAnyAddressWithOptionalWhitelist(): void
    {
        $actraBackend = ApiKeyAuthenticationTest::createBackend(apiKeyIpPolicy: ApiKeyIpPolicyEnum::WHITELIST_OPTIONAL);
        $apiKey = $this->createUserWithKey(actraBackend: $actraBackend, ipWhitelist: []);

        $myAuthUser = $actraBackend->authenticateBearerOrThrow(
            httpRequest: ApiKeyAuthenticationTest::request(apiKey: $apiKey, ip: '203.0.113.66'),
        );

        $this->assertTrue($myAuthUser->isActive);
    }

    public function testOptionalWhitelistStillEnforcesAWhitelist(): void
    {
        $actraBackend = ApiKeyAuthenticationTest::createBackend(apiKeyIpPolicy: ApiKeyIpPolicyEnum::WHITELIST_OPTIONAL);
        $apiKey = $this->createUserWithKey(actraBackend: $actraBackend);

        $this->expectException(UnauthorizedException::class);
        $actraBackend->authenticateBearerOrThrow(
            httpRequest: ApiKeyAuthenticationTest::request(apiKey: $apiKey, ip: '203.0.113.66'),
        );
    }

    /**
     * @return iterable<string, array{bool, bool, list<string>, string, bool}> active, rights, whitelist, IP, API on
     */
    public static function refusedRequests(): iterable
    {
        yield 'inactive user' => [false, true, [ApiKeyAuthenticationTest::WHITELISTED_IP], ApiKeyAuthenticationTest::WHITELISTED_IP, true];
        yield 'user without rights' => [true, false, [ApiKeyAuthenticationTest::WHITELISTED_IP], ApiKeyAuthenticationTest::WHITELISTED_IP, true];
        yield 'IP outside the whitelist' => [true, true, [ApiKeyAuthenticationTest::WHITELISTED_IP], '203.0.113.66', true];
        yield 'user without whitelist' => [true, true, [], '203.0.113.66', true];
        yield 'API turned off' => [true, true, [ApiKeyAuthenticationTest::WHITELISTED_IP], ApiKeyAuthenticationTest::WHITELISTED_IP, false];
    }

    /**
     * @param list<string> $ipWhitelist
     */
    #[DataProvider('refusedRequests')]
    public function testValidKeyIsRefused(
        bool $isActive,
        bool $withRights,
        array $ipWhitelist,
        string $ip,
        bool $hasApi,
    ): void {
        $actraBackend = ApiKeyAuthenticationTest::createBackend(hasApi: $hasApi);
        $apiKey = $this->createUserWithKey(
            actraBackend: $actraBackend,
            isActive: $isActive,
            withRights: $withRights,
            ipWhitelist: $ipWhitelist,
        );

        $this->expectException(UnauthorizedException::class);
        $actraBackend->authenticateBearerOrThrow(httpRequest: ApiKeyAuthenticationTest::request(apiKey: $apiKey, ip: $ip));
    }

    public function testWrongSecretIsRefused(): void
    {
        $actraBackend = ApiKeyAuthenticationTest::createBackend();
        $apiKey = $this->createUserWithKey(actraBackend: $actraBackend);

        $this->expectException(UnauthorizedException::class);
        $actraBackend->authenticateBearerOrThrow(
            httpRequest: ApiKeyAuthenticationTest::request(apiKey: substr(string: $apiKey, offset: 0, length: -1) . 'x'),
        );
    }

    public function testLowercasePublicIdIsRefused(): void
    {
        $actraBackend = ApiKeyAuthenticationTest::createBackend();
        // api_key_<public-id>_<secret>; a public ID of digits only has no lower case: create keys until it has a letter
        do {
            $apiKey = $this->createUserWithKey(actraBackend: $actraBackend);
            $publicId = substr(string: $apiKey, offset: 8, length: 6);
        } while (ctype_digit(text: $publicId));

        $this->expectException(UnauthorizedException::class);
        $actraBackend->authenticateBearerOrThrow(
            httpRequest: ApiKeyAuthenticationTest::request(
                apiKey: substr_replace(string: $apiKey, replace: strtolower(string: $publicId), offset: 8, length: 6),
            ),
        );
    }
}
