<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\view;

use actra\backend\libs\audit\AuditActionEnum;
use actra\backend\libs\audit\AuditDetailEnum;
use actra\backend\libs\audit\AuditLog;
use actra\backend\libs\common\CsrfLinkToken;
use actra\backend\libs\form\ConfirmationForm;
use actra\backend\tests\Double\ActraBackendTestInstance;
use actra\backend\tests\Double\BackendPageRenderer;
use actra\backend\tests\Double\ListUserScope;
use actra\backend\tests\Double\RecordingResponseSender;
use actra\backend\tests\Double\ResponseSentException;
use actra\backend\tests\Double\TestApiKeys;
use actra\backend\tests\Double\TestDatabase;
use actra\backend\tests\Double\TestUsers;
use actra\backend\tests\Double\ViewContextFactory;
use actra\yuf\core\HttpRequest;
use actra\yuf\db\FrameworkDb;
use actra\yuf\exception\UnauthorizedException;
use actra\yuf\security\CsrfTokenSource;
use actra\yuf\session\ArraySessionStorage;
use actra\yuf\session\Session;
use PHPUnit\Framework\TestCase;

/**
 * Security-relevant actions are written to the audit log (`auth_audit_log`) with actor, target and IP address, and
 * the entries stay when the user is deleted.
 */
final class AuditLogTest extends TestCase
{
    private FrameworkDb $db;
    private TestUsers $testUsers;
    private BackendPageRenderer $renderer;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = TestDatabase::connect();
        $this->testUsers = new TestUsers(db: $this->db);
        $this->renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings());
    }

    public function testApiKeyCreationAndRemovalAreLogged(): void
    {
        $actorId = $this->createUser(name: 'actor');
        $userId = $this->createUser(name: 'user');
        $session = $this->logIn(userId: $actorId);

        $this->request(session: $session, fileTitle: 'userGenerateApiKey', pathVars: [(string) $userId], postParameters: [
            ...TestApiKeys::FORM_FIELDS,
            ConfirmationForm::CONTROL_NAME => '',
        ], formName: ConfirmationForm::NAME);
        $publicId = $this->renderer->actraBackend->getRepositories()->apiKeys()->selectByUserId(userId: $userId)->getFirst()->publicId;
        $this->request(session: $session, fileTitle: 'userRemoveApiKey', pathVars: [(string) $userId, $publicId], postParameters: [
            ConfirmationForm::CONTROL_NAME => '',
        ], formName: ConfirmationForm::NAME);

        $entries = $this->entries(targetUserId: $userId);
        $this->assertSame(
            [AuditActionEnum::API_KEY_CREATED->value, AuditActionEnum::API_KEY_REMOVED->value],
            array_column(array: $entries, column_key: 'action'),
        );
        $this->assertSame(
            ['apiKeyId' => $publicId, 'apiKeyName' => 'Test key', 'rights' => 'backend_access'],
            json_decode(json: $this->first(entries: $entries)['details'], associative: true),
        );
        $this->assertSame($actorId, $this->first(entries: $entries)['actor_user_id']);
        $this->assertSame(BackendPageRenderer::IP_ADDRESS, $this->first(entries: $entries)['ip_address']);
    }

    public function testChangesOfAccessAreLoggedWithTheirDetails(): void
    {
        $actorId = $this->createUser(name: 'actor');
        $userId = $this->createUser(name: 'user');
        $email = $this->email(userId: $userId);

        $this->request(session: $this->logIn(userId: $actorId), fileTitle: 'userMod', pathVars: [(string) $userId], postParameters: [
            'firstName' => 'Test',
            'lastName' => 'User',
            'email' => $email,
            'phone' => '',
            'userGroups' => ['1'],
            'ipWhitelistField' => '192.0.2.8',
            'save' => '',
        ], formName: 'UserModForm-' . $userId);

        $entries = $this->entries(targetUserId: $userId);
        $this->assertSame([AuditActionEnum::USER_CHANGED->value], array_column(array: $entries, column_key: 'action'));
        $this->assertSame(['active' => '0', 'ipWhitelist' => '192.0.2.8'], json_decode(
            json: $this->first(entries: $entries)['details'],
            associative: true,
        ));
    }

    public function testImpersonationIsLoggedWithTheImpersonatingUser(): void
    {
        $actorId = $this->createUser(name: 'actor');
        $userId = $this->createUser(name: 'user');
        $session = $this->logIn(userId: $actorId);
        $path = '/backend/userImpersonate-' . $userId . '.html';

        $this->request(session: $session, fileTitle: 'userImpersonate', pathVars: [(string) $userId], queryToken: $path);
        $this->request(session: $session, fileTitle: 'userImpersonateEnd', pathVars: [], queryToken: '/backend/userImpersonateEnd.html');

        $entries = $this->entries(targetUserId: $userId);
        $this->assertSame(
            [AuditActionEnum::IMPERSONATION_STARTED->value, AuditActionEnum::IMPERSONATION_ENDED->value],
            array_column(array: $entries, column_key: 'action'),
        );
        $this->assertSame([$actorId, $userId], array_column(array: $entries, column_key: 'actor_user_id'));
        $this->assertSame([null, $actorId], array_column(array: $entries, column_key: 'impersonator_user_id'));
    }

    public function testDeletedContentOfTheProjectIsShownWithItsDetails(): void
    {
        $actorId = $this->createUser(name: 'actor');
        $title = 'Old <news> ' . $actorId;
        new AuditLog(repositories: $this->renderer->actraBackend->getRepositories(), actor: null, ipAddress: '192.0.2.7')->log(
            action: AuditActionEnum::CONTENT_DELETED,
            target: null,
            details: [
                AuditDetailEnum::CONTENT_TYPE->value => 'News',
                AuditDetailEnum::CONTENT_ID->value => '42',
                AuditDetailEnum::CONTENT_TITLE->value => $title,
            ],
        );

        $html = $this->request(session: $this->logIn(userId: $actorId), fileTitle: 'auditLog', pathVars: []);

        $this->assertStringContainsString('Inhalt gelöscht', $html);
        $this->assertStringContainsString('Old &lt;news&gt; ' . $actorId, $html);
        $this->assertStringNotContainsString('Old <news>', $html);
    }

    public function testARestrictedActorSeesNoDeletedContent(): void
    {
        $title = 'Hidden news ' . $this->createUser(name: 'marker');
        new AuditLog(repositories: $this->renderer->actraBackend->getRepositories(), actor: null, ipAddress: '192.0.2.7')->log(
            action: AuditActionEnum::CONTENT_DELETED,
            target: null,
            details: [AuditDetailEnum::CONTENT_TITLE->value => $title],
        );
        $restricted = new BackendPageRenderer(
            dbSettings: TestDatabase::settings(),
            userScope: new ListUserScope(userIds: [$this->createUser(name: 'inside')], groupIds: [1]),
        );
        $restrictedSession = new Session(storage: new ArraySessionStorage());
        $restricted->logIn(session: $restrictedSession, userId: $this->createUser(name: 'viewer'));

        $html = $restricted->render(languageCode: 'de', fileTitle: 'auditLog', pathVars: [], session: $restrictedSession);

        // Entries without target user lie outside every user scope
        $this->assertStringNotContainsString($title, $html);
        $this->assertStringContainsString($title, $this->request(
            session: $this->logIn(userId: $this->createUser(name: 'actor')),
            fileTitle: 'auditLog',
            pathVars: [],
        ));
    }

    public function testADeletedUserStaysReadableInTheLog(): void
    {
        $actorId = $this->createUser(name: 'actor');
        $userId = $this->createUser(name: 'deleted');
        $email = $this->email(userId: $userId);

        $this->request(session: $this->logIn(userId: $actorId), fileTitle: 'userDelete', pathVars: [(string) $userId], postParameters: [
            ConfirmationForm::CONTROL_NAME => '',
        ], formName: ConfirmationForm::NAME);

        $this->assertNull($this->renderer->actraBackend->getRepositories()->users()->selectById(id: $userId));
        $entries = $this->entries(targetUserId: $userId);
        $this->assertSame([AuditActionEnum::USER_DELETED->value], array_column(array: $entries, column_key: 'action'));
        $this->assertStringContainsString($email, $this->first(entries: $entries)['target_name']);
        $html = $this->request(session: $this->logIn(userId: $actorId), fileTitle: 'auditLog', pathVars: []);
        $this->assertStringContainsString($email, $html);
    }

    public function testFailedApiLoginsAreLoggedWithoutTheSecret(): void
    {
        $actraBackend = ActraBackendTestInstance::create(dbSettings: TestDatabase::settings(), hasApi: true);
        $userId = $this->createUser(name: 'api');
        $apiKey = TestApiKeys::create(repositories: $actraBackend->getRepositories(), userId: $userId);
        $parts = explode(separator: '_', string: $apiKey);
        $publicId = $parts[2] ?? self::fail('No public ID');
        $secret = $parts[3] ?? self::fail('No secret');

        foreach (['api_key_' . $publicId . '_wrong', $apiKey] as $bearer) {
            try {
                // The second request comes from an address outside the whitelist
                $actraBackend->authenticateBearerOrThrow(httpRequest: new HttpRequest(
                    host: 'example.com',
                    remoteAddress: $bearer === $apiKey ? '198.51.100.9' : BackendPageRenderer::IP_ADDRESS,
                    headers: ['authorization' => 'Bearer ' . $bearer],
                ));
                self::fail('The API request was accepted');
            } catch (UnauthorizedException) {
            }
        }

        $invalidKeyEntry = $this->db->selectRow(
            sql: 'SELECT details FROM auth_audit_log WHERE action=? AND target_user_id IS NULL ORDER BY id DESC LIMIT 1',
            parameters: [AuditActionEnum::API_AUTHENTICATION_FAILED->value],
        )?->getString(column: 'details') ?? '';
        $this->assertSame(['reason' => 'invalid_key', 'apiKeyId' => $publicId], json_decode(json: $invalidKeyEntry, associative: true));
        $this->assertStringNotContainsString($secret, $invalidKeyEntry);
        $entries = $this->entries(targetUserId: $userId);
        $this->assertSame([AuditActionEnum::API_AUTHENTICATION_FAILED->value], array_column(array: $entries, column_key: 'action'));
        $this->assertSame('{"reason":"ip_not_allowed"}', $this->first(entries: $entries)['details']);
    }

    public function testARefusedApiClientIsLoggedOncePerHour(): void
    {
        $actraBackend = ActraBackendTestInstance::create(dbSettings: TestDatabase::settings(), hasApi: true);
        $userId = $this->createUser(name: 'api-repeat');
        $apiKey = TestApiKeys::create(repositories: $actraBackend->getRepositories(), userId: $userId);

        // Addresses of one IPv6 /64 count as one client
        foreach (['2001:db8:7:7::1', '2001:db8:7:7::2', '2001:db8:7:7::3'] as $ipAddress) {
            try {
                $actraBackend->authenticateBearerOrThrow(httpRequest: new HttpRequest(
                    host: 'example.com',
                    remoteAddress: $ipAddress,
                    headers: ['authorization' => 'Bearer ' . $apiKey],
                ));
                self::fail('The API request was accepted');
            } catch (UnauthorizedException) {
            }
        }

        $this->assertCount(1, $this->entries(targetUserId: $userId));
    }

    public function testARestrictedActorSeesOnlyTheEntriesOfTheScope(): void
    {
        $actorId = $this->createUser(name: 'actor');
        $insideId = $this->createUser(name: 'inside');
        $outsideId = $this->createUser(name: 'outside');
        $session = $this->logIn(userId: $actorId);
        foreach ([$insideId, $outsideId] as $userId) {
            $this->request(session: $session, fileTitle: 'userGenerateApiKey', pathVars: [(string) $userId], postParameters: [
                ...TestApiKeys::FORM_FIELDS,
                ConfirmationForm::CONTROL_NAME => '',
            ], formName: ConfirmationForm::NAME);
        }
        $restricted = new BackendPageRenderer(
            dbSettings: TestDatabase::settings(),
            userScope: new ListUserScope(userIds: [$insideId], groupIds: [1]),
        );
        $restrictedSession = new Session(storage: new ArraySessionStorage());
        $restricted->logIn(session: $restrictedSession, userId: $this->createUser(name: 'viewer'));

        $html = $restricted->render(languageCode: 'de', fileTitle: 'auditLog', pathVars: [], session: $restrictedSession);

        $this->assertStringContainsString($this->email(userId: $insideId), $html);
        $this->assertStringNotContainsString($this->email(userId: $outsideId), $html);
        // The actor is outside the scope: neither name nor address
        $this->assertStringNotContainsString($this->email(userId: $actorId), $html);
        $this->assertStringNotContainsString(BackendPageRenderer::IP_ADDRESS, $html);
    }

    public function testARestrictedActorSeesNoAddressOfAnImpersonatorOutsideTheScopeAndCannotSearchIt(): void
    {
        $impersonatorId = $this->createUser(name: 'platform');
        $insideId = $this->createUser(name: 'tenant');
        $impersonatorEmail = $this->email(userId: $impersonatorId);
        $this->db->execute(
            sql: "
                INSERT INTO auth_audit_log
                SET created_at=NOW(), action=?, actor_user_id=?, actor_name='Tenant', impersonator_user_id=?,
                    impersonator_name=?, target_user_id=?, target_name='Tenant', ip_address='203.0.113.9',
                    ip_bucket='203.0.113.9', details='{}'
            ",
            parameters: [AuditActionEnum::USER_CHANGED->value, $insideId, $impersonatorId, $impersonatorEmail, $insideId],
        );
        $restricted = new BackendPageRenderer(
            dbSettings: TestDatabase::settings(),
            userScope: new ListUserScope(userIds: [$insideId], groupIds: [1]),
        );
        $session = new Session(storage: new ArraySessionStorage());
        $restricted->logIn(session: $session, userId: $this->createUser(name: 'tenant-viewer'));

        $html = $restricted->render(languageCode: 'en', fileTitle: 'auditLog', pathVars: [], session: $session);
        $byImpersonator = $restricted->render(
            languageCode: 'en',
            fileTitle: 'auditLog',
            pathVars: [],
            session: $session,
            postParameters: ['searchQuery' => $impersonatorEmail],
        );

        $this->assertStringContainsString('Tenant', $html);
        $this->assertStringNotContainsString('203.0.113.9', $html);
        $this->assertStringNotContainsString($impersonatorEmail, $html);
        $this->assertStringNotContainsString('>Tenant', $byImpersonator);
    }

    private function createUser(string $name): int
    {
        return $this->testUsers->create(
            email: 'audit-' . $name . '-' . bin2hex(string: random_bytes(length: 4)) . '@example.com',
            ipWhitelist: [BackendPageRenderer::IP_ADDRESS],
        );
    }

    private function email(int $userId): string
    {
        return $this->db->selectRow(sql: 'SELECT email FROM auth_users WHERE id=?', parameters: [$userId])
            ?->getString(column: 'email') ?? self::fail('No user ' . $userId);
    }

    private function logIn(int $userId): Session
    {
        $session = new Session(storage: new ArraySessionStorage());
        $this->renderer->logIn(session: $session, userId: $userId);

        return $session;
    }

    /**
     * @return list<array{action: string, actor_user_id: ?int, impersonator_user_id: ?int, target_name: string,
     *     ip_address: string, details: string}>
     */
    private function entries(int $targetUserId): array
    {
        $entries = [];
        foreach ($this->db->selectRows(
            sql: 'SELECT action, actor_user_id, impersonator_user_id, target_name, ip_address, details
                  FROM auth_audit_log WHERE target_user_id=? ORDER BY id',
            parameters: [$targetUserId],
        ) as $row) {
            $entries[] = [
                'action' => $row->getString(column: 'action'),
                'actor_user_id' => $row->getNullableInt(column: 'actor_user_id'),
                'impersonator_user_id' => $row->getNullableInt(column: 'impersonator_user_id'),
                'target_name' => $row->getString(column: 'target_name'),
                'ip_address' => $row->getString(column: 'ip_address'),
                'details' => $row->getString(column: 'details'),
            ];
        }

        return $entries;
    }

    /**
     * @template T of array<string, int|string|null>
     *
     * @param list<T> $entries
     *
     * @return T
     */
    private function first(array $entries): array
    {
        return $entries[0] ?? self::fail('No audit log entry');
    }

    /**
     * @param list<string> $pathVars
     * @param array<string, string|list<string>> $postParameters
     * @param ?string $queryToken The path of a one-click link whose token the request carries
     */
    private function request(
        Session $session,
        string $fileTitle,
        array $pathVars,
        array $postParameters = [],
        ?string $formName = null,
        ?string $queryToken = null,
    ): string {
        $csrfToken = ViewContextFactory::csrfToken(session: $session);
        $responseSender = new RecordingResponseSender();
        try {
            return $this->renderer->render(
                languageCode: 'de',
                fileTitle: $fileTitle,
                pathVars: $pathVars,
                session: $session,
                postParameters: $postParameters === []
                    ? []
                    : [CsrfTokenSource::FIELD_NAME => $csrfToken, ...$postParameters],
                formName: $formName,
                queryParameters: $queryToken === null
                    ? []
                    : [CsrfTokenSource::FIELD_NAME => CsrfLinkToken::create(csrfToken: $csrfToken, path: $queryToken)],
                responseSender: $responseSender,
            );
        } catch (ResponseSentException) {
            // A saved form or a confirmed action redirects
            return '';
        } finally {
            $responseSender->runAfterResponseCallbacks();
        }
    }
}
