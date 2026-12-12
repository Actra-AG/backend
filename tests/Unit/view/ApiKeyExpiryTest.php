<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\view;

use actra\backend\i18n\CommonMessages;
use actra\backend\libs\audit\AuditActionEnum;
use actra\backend\libs\common\DateFormatter;
use actra\backend\libs\db\DbAuthApiKey;
use actra\backend\libs\form\ConfirmationForm;
use actra\backend\tests\Double\BackendPageRenderer;
use actra\backend\tests\Double\RecordingResponseSender;
use actra\backend\tests\Double\ResponseSentException;
use actra\backend\tests\Double\TestApiKeys;
use actra\backend\tests\Double\TestDatabase;
use actra\backend\tests\Double\TestUsers;
use actra\backend\tests\Double\ViewContextFactory;
use actra\yuf\auth\SecretTokenHash;
use actra\yuf\core\HttpRequest;
use actra\yuf\db\FrameworkDb;
use actra\yuf\exception\UnauthorizedException;
use actra\yuf\security\CsrfTokenSource;
use actra\yuf\session\ArraySessionStorage;
use actra\yuf\session\Session;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * API keys get an optional "valid until" date on their confirmation page (at most `apiKeyValidDays` away), expired
 * keys are refused, and the last use is stored.
 */
final class ApiKeyExpiryTest extends TestCase
{
    private FrameworkDb $db;
    private TestUsers $testUsers;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = TestDatabase::connect();
        $this->testUsers = new TestUsers(db: $this->db);
    }

    public function testTheKeyIsValidThroughTheEnteredDate(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings(), apiKeyValidDays: 30);
        $userId = $this->createUser();
        $validUntil = new DateTimeImmutable(datetime: 'today +10 days');

        $this->generate(renderer: $renderer, userId: $userId, validUntil: $validUntil->format(format: 'Y-m-d'));

        $this->assertSame($validUntil->modify(modifier: '+1 day')->format(format: 'Y-m-d H:i:s'), $this->expiresAt(userId: $userId));
    }

    public function testADateBeyondTheLongestValidityIsRefused(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings(), apiKeyValidDays: 30);
        $userId = $this->createUser();

        $html = $this->generate(renderer: $renderer, userId: $userId, validUntil: new DateTimeImmutable(datetime: 'today +31 days')->format(format: 'Y-m-d'));

        $this->assertStringContainsString('höchstens 30 Tage', $html);
        $this->assertFalse($renderer->actraBackend->getRepositories()->apiKeys()->hasByUserId(userId: $userId));
    }

    public function testADateIsRequiredWithALongestValidity(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings(), apiKeyValidDays: 30);
        $userId = $this->createUser();

        $this->generate(renderer: $renderer, userId: $userId, validUntil: '');

        $this->assertFalse($renderer->actraBackend->getRepositories()->apiKeys()->hasByUserId(userId: $userId));
    }

    public function testWithoutLongestValidityTheKeyNeedsNoDate(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings());
        $userId = $this->createUser();

        $this->generate(renderer: $renderer, userId: $userId, validUntil: '');

        $this->assertTrue($renderer->actraBackend->getRepositories()->apiKeys()->hasByUserId(userId: $userId));
        $this->assertNull($this->expiresAt(userId: $userId));
    }

    public function testWithoutLongestValidityTheDateIsAtMostTenYearsAway(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings());
        $userId = $this->createUser();

        $this->generate(renderer: $renderer, userId: $userId, validUntil: '9999-12-31');

        $this->assertFalse($renderer->actraBackend->getRepositories()->apiKeys()->hasByUserId(userId: $userId));
    }

    public function testAnExpiredKeyIsRefusedAndLogged(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings());
        $userId = $this->createUser();
        $apiKey = TestApiKeys::create(repositories: $renderer->actraBackend->getRepositories(), userId: $userId, expiresAt: new DateTimeImmutable(datetime: '-1 minute'));

        try {
            $renderer->actraBackend->authenticateBearerOrThrow(httpRequest: $this->request(apiKey: $apiKey));
            self::fail('The expired key was accepted');
        } catch (UnauthorizedException) {
        }

        $this->assertSame('{"reason":"expired_key"}', $this->db->selectRow(
            sql: 'SELECT details FROM auth_audit_log WHERE action=? AND target_user_id=?',
            parameters: [AuditActionEnum::API_AUTHENTICATION_FAILED->value, $userId],
        )?->getString(column: 'details'));
    }

    public function testTheLastUseIsStoredAtMostOncePerHour(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings());
        $userId = $this->createUser();
        $apiKey = TestApiKeys::create(repositories: $renderer->actraBackend->getRepositories(), userId: $userId);
        $this->db->execute(sql: 'UPDATE auth_api_keys SET last_used_at=NOW() - INTERVAL 30 MINUTE WHERE user_id=?', parameters: [$userId]);
        $before = $this->lastUsedAt(userId: $userId);

        $renderer->actraBackend->authenticateBearerOrThrow(httpRequest: $this->request(apiKey: $apiKey));
        $this->assertSame($before, $this->lastUsedAt(userId: $userId));

        $this->db->execute(sql: 'UPDATE auth_api_keys SET last_used_at=NOW() - INTERVAL 2 HOUR WHERE user_id=?', parameters: [$userId]);
        $renderer->actraBackend->authenticateBearerOrThrow(httpRequest: $this->request(apiKey: $apiKey));
        $this->assertGreaterThan(
            new DateTimeImmutable(datetime: '-1 minute'),
            new DateTimeImmutable(datetime: $this->lastUsedAt(userId: $userId) ?? 'yesterday'),
        );
    }

    public function testTheKeyIsDescribedWithExpiryAndLastUse(): void
    {
        $now = new DateTimeImmutable(datetime: '2026-12-10 12:00:00');
        $apiKey = static fn(?string $expiresAt, ?string $lastUsedAt): string => new DbAuthApiKey(
            id: 1,
            userId: 1,
            name: 'Test key',
            rightNames: ['backend_access'],
            publicId: 'ABC123',
            key: SecretTokenHash::fromSecret(secret: 'secret'),
            expiresAt: $expiresAt === null ? null : new DateTimeImmutable(datetime: $expiresAt),
            lastUsedAt: $lastUsedAt === null ? null : new DateTimeImmutable(datetime: $lastUsedAt),
        )->describe(messages: new CommonMessages(), dateFormatter: new DateFormatter(locale: 'de_CH.UTF-8'), now: $now);

        $this->assertSame('no expiry, never used', $apiKey(null, null));
        $this->assertSame('valid until 31.12.2026, last used 10.12.2026, 11:00:00', $apiKey('2027-01-01 00:00:00', '2026-12-10 11:00:00'));
        $this->assertSame('expired on 09.12.2026, never used', $apiKey('2026-12-10 00:00:00', null));
    }

    private function createUser(): int
    {
        return $this->testUsers->create(
            email: 'api-expiry-' . bin2hex(string: random_bytes(length: 4)) . '@example.com',
            ipWhitelist: [BackendPageRenderer::IP_ADDRESS],
        );
    }

    private function request(string $apiKey): HttpRequest
    {
        return new HttpRequest(
            host: 'example.com',
            remoteAddress: BackendPageRenderer::IP_ADDRESS,
            headers: ['authorization' => 'Bearer ' . $apiKey],
        );
    }

    private function expiresAt(int $userId): ?string
    {
        return $this->db->selectRow(sql: 'SELECT expires_at FROM auth_api_keys WHERE user_id=?', parameters: [$userId])
            ?->getNullableString(column: 'expires_at');
    }

    private function lastUsedAt(int $userId): ?string
    {
        return $this->db->selectRow(sql: 'SELECT last_used_at FROM auth_api_keys WHERE user_id=?', parameters: [$userId])
            ?->getNullableString(column: 'last_used_at');
    }

    /**
     * Posts the confirmation page of a manager for the user's new key; the page with the errors if it is not saved.
     */
    private function generate(BackendPageRenderer $renderer, int $userId, string $validUntil): string
    {
        $session = new Session(storage: new ArraySessionStorage());
        $renderer->logIn(session: $session, userId: $this->createUser());
        $responseSender = new RecordingResponseSender();
        try {
            return $renderer->render(
                languageCode: 'de',
                fileTitle: 'userGenerateApiKey',
                pathVars: [(string) $userId],
                session: $session,
                postParameters: [
                    CsrfTokenSource::FIELD_NAME => ViewContextFactory::csrfToken(session: $session),
                    ...TestApiKeys::FORM_FIELDS,
                    'validUntil' => $validUntil,
                    ConfirmationForm::CONTROL_NAME => '',
                ],
                formName: ConfirmationForm::NAME,
                responseSender: $responseSender,
            );
        } catch (ResponseSentException) {
            return '';
        } finally {
            $responseSender->runAfterResponseCallbacks();
        }
    }
}
