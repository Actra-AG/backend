<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\view;

use actra\backend\libs\audit\AuditActionEnum;
use actra\backend\libs\common\CsrfLinkToken;
use actra\backend\tests\Double\BackendPageRenderer;
use actra\backend\tests\Double\RecordingResponseSender;
use actra\backend\tests\Double\ResponseSentException;
use actra\backend\tests\Double\TestDatabase;
use actra\backend\tests\Double\TestUsers;
use actra\backend\tests\Double\ViewContextFactory;
use actra\yuf\auth\AuthSession;
use actra\yuf\auth\UnauthorizedIpAddressException;
use actra\yuf\core\Route;
use actra\yuf\db\FrameworkDb;
use actra\yuf\exception\NotFoundException;
use actra\yuf\exception\UnauthorizedException;
use actra\yuf\security\CsrfTokenSource;
use actra\yuf\session\ArraySessionStorage;
use actra\yuf\session\Session;
use PHPUnit\Framework\TestCase;

/**
 * The IP whitelists of the user and of the backend both apply, users who manage users manage all users (but not their
 * own deletion), and impersonation needs the CSRF token of its link. A user without a page in the backend is
 * impersonated on the fallback page, which ends the impersonation with the link of the backend.
 */
final class AccessControlTest extends TestCase
{
    private const string PROJECT_RIGHT = 'audit_project_right';
    private FrameworkDb $db;
    private TestUsers $testUsers;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = TestDatabase::connect();
        $this->testUsers = new TestUsers(db: $this->db);
    }

    private static function email(): string
    {
        return 'access-' . bin2hex(string: random_bytes(length: 4)) . '@example.com';
    }

    /**
     * @param list<string> $userIpWhitelist
     */
    private function logIn(BackendPageRenderer $renderer, Session $session, array $userIpWhitelist = []): int
    {
        $userId = $this->testUsers->create(email: AccessControlTest::email(), ipWhitelist: $userIpWhitelist);
        $renderer->logIn(session: $session, userId: $userId);

        return $userId;
    }

    /**
     * A user with a group with a right the administrators do not have, and with the administrator group unless
     * `$withAdministratorGroup` is false (a member of the website without a page in the backend).
     */
    private function createUserWithProjectRight(bool $withAdministratorGroup = true): int
    {
        $this->db->execute(
            sql: 'INSERT IGNORE INTO auth_rights SET name=?, title=?',
            parameters: [AccessControlTest::PROJECT_RIGHT, 'Project'],
        );
        $this->db->execute(
            sql: 'INSERT INTO auth_groups SET title=?',
            parameters: ['Project ' . bin2hex(string: random_bytes(length: 3))],
        );
        $groupId = $this->db->getLastInsertId();
        $this->db->execute(
            sql: 'INSERT INTO auth_group_right SET group_id=?, right_name=?',
            parameters: [$groupId, AccessControlTest::PROJECT_RIGHT],
        );
        $userId = $this->testUsers->create(email: AccessControlTest::email(), withRights: $withAdministratorGroup);
        $this->db->execute(
            sql: 'INSERT INTO auth_group_user SET user_id=?, group_id=?',
            parameters: [$userId, $groupId],
        );

        return $userId;
    }

    public function testUserWhitelistDoesNotWidenTheGlobalWhitelist(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings(), ipWhitelist: ['198.51.100.0/24']);
        $session = new Session(storage: new ArraySessionStorage());
        $this->logIn(renderer: $renderer, session: $session, userIpWhitelist: [BackendPageRenderer::IP_ADDRESS]);

        $this->expectException(UnauthorizedIpAddressException::class);
        $renderer->render(languageCode: 'de', fileTitle: 'profile', pathVars: [], session: $session);
    }

    public function testUserWhitelistAppliesWithinTheGlobalWhitelist(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings(), ipWhitelist: ['192.0.2.0/24']);
        $session = new Session(storage: new ArraySessionStorage());
        $this->logIn(renderer: $renderer, session: $session, userIpWhitelist: ['198.51.100.7']);

        $this->expectException(UnauthorizedIpAddressException::class);
        $renderer->render(languageCode: 'de', fileTitle: 'profile', pathVars: [], session: $session);
    }

    public function testBothWhitelistsMatching(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings(), ipWhitelist: ['192.0.2.0/24']);
        $session = new Session(storage: new ArraySessionStorage());
        $this->logIn(renderer: $renderer, session: $session, userIpWhitelist: [BackendPageRenderer::IP_ADDRESS]);

        $this->assertStringContainsString(
            '</html>',
            $renderer->render(languageCode: 'de', fileTitle: 'profile', pathVars: [], session: $session),
        );
    }

    public function testNobodyDeletesTheirOwnAccount(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings());
        $session = new Session(storage: new ArraySessionStorage());
        $userId = $this->logIn(renderer: $renderer, session: $session);

        $this->expectException(NotFoundException::class);
        $renderer->render(languageCode: 'de', fileTitle: 'userDelete', pathVars: [(string) $userId], session: $session);
    }

    /**
     * The log of sent emails needs its own right, not only `manage_users`.
     */
    public function testSentEmailsNeedTheirRight(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings());
        $session = new Session(storage: new ArraySessionStorage());
        $this->db->execute(sql: 'INSERT INTO auth_groups SET title=?', parameters: ['User managers']);
        $groupId = $this->db->getLastInsertId();
        foreach (['backend_access', 'manage_users'] as $rightName) {
            $this->db->execute(
                sql: 'INSERT INTO auth_group_right SET group_id=?, right_name=?',
                parameters: [$groupId, $rightName],
            );
        }
        $userId = $this->testUsers->create(email: AccessControlTest::email(), withRights: false);
        $this->db->execute(
            sql: 'INSERT INTO auth_group_user SET user_id=?, group_id=?',
            parameters: [$userId, $groupId],
        );
        $renderer->logIn(session: $session, userId: $userId);

        $this->expectException(UnauthorizedException::class);
        $renderer->render(languageCode: 'de', fileTitle: 'sentEmails', pathVars: [], session: $session);
    }

    public function testUserManagerEditsUsersWithMoreRights(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings());
        $session = new Session(storage: new ArraySessionStorage());
        $this->logIn(renderer: $renderer, session: $session);
        $userId = $this->createUserWithProjectRight();

        $html = $renderer->render(
            languageCode: 'de',
            fileTitle: 'userMod',
            pathVars: [(string) $userId],
            session: $session,
        );

        // The group with the right the editor lacks is offered and checked, so saving keeps it
        $this->assertMatchesRegularExpression(
            '/<input type="checkbox"[^>]* value="\d+" checked[^>]*>\s*<label[^>]*>Project /',
            $html,
        );
    }

    /**
     * The CSRF token in the query of the impersonation link of the user page.
     */
    private static function findImpersonateToken(string $userPage, int $userId): string
    {
        $pattern = '/href="\/backend\/userImpersonate-' . $userId . '\.html\?'
            . CsrfTokenSource::FIELD_NAME . '=([^"&]+)"/';
        if (
            preg_match(pattern: $pattern, subject: $userPage, matches: $matches) !== 1
            || !array_key_exists(key: 1, array: $matches)
        ) {
            AccessControlTest::fail('The user page has no impersonation link with token.');
        }

        return rawurldecode(string: html_entity_decode(string: $matches[1]));
    }

    public function testImpersonationNeedsTheTokenOfTheLink(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings());
        $session = new Session(storage: new ArraySessionStorage());
        $this->logIn(renderer: $renderer, session: $session);
        $authSession = new AuthSession(session: $session);
        $ownSessionId = $authSession->getAuthSessionId();
        $otherUserId = $this->testUsers->create(email: AccessControlTest::email());
        $token = AccessControlTest::findImpersonateToken(
            userPage: $renderer->render(
                languageCode: 'de',
                fileTitle: 'user',
                pathVars: [(string) $otherUserId],
                session: $session,
            ),
            userId: $otherUserId,
        );

        try {
            $renderer->render(
                languageCode: 'de',
                fileTitle: 'userImpersonate',
                pathVars: [(string) $otherUserId],
                session: $session,
            );
            AccessControlTest::fail('Impersonation without token.');
        } catch (NotFoundException) {
        }
        $this->assertSame($ownSessionId, $authSession->getAuthSessionId());

        try {
            $renderer->render(
                languageCode: 'de',
                fileTitle: 'userImpersonate',
                pathVars: [(string) $otherUserId],
                session: $session,
                queryParameters: [CsrfTokenSource::FIELD_NAME => $token],
            );
            AccessControlTest::fail('The impersonation redirects.');
        } catch (ResponseSentException) {
        }
        $impersonationSessionId = $authSession->getAuthSessionId();
        $this->assertNotSame($ownSessionId, $impersonationSessionId);
        $this->assertSame(
            $ownSessionId,
            $renderer->actraBackend->getRepositories()->sessions()->selectById(id: $impersonationSessionId)?->parentId,
        );
    }

    public function testCancelSessionChangeNeedsTheTokenOfTheLink(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings());
        $session = new Session(storage: new ArraySessionStorage());
        $this->logIn(renderer: $renderer, session: $session);
        $authSession = new AuthSession(session: $session);
        $ownSessionId = $authSession->getAuthSessionId();
        $authSession->logIn(
            authSessionId: $renderer->actraBackend->getRepositories()->sessions()->insert(
                parentId: $ownSessionId,
                userId: $this->testUsers->create(email: AccessControlTest::email()),
                clientData: BackendPageRenderer::createClientData(),
            ),
        );

        try {
            $renderer->render(languageCode: 'de', fileTitle: 'userImpersonateEnd', pathVars: [], session: $session);
            AccessControlTest::fail('End of the impersonation without token.');
        } catch (NotFoundException) {
        }
        try {
            $renderer->render(
                languageCode: 'de',
                fileTitle: 'userImpersonateEnd',
                pathVars: [],
                session: $session,
                queryParameters: [CsrfTokenSource::FIELD_NAME => CsrfLinkToken::create(
                    csrfToken: ViewContextFactory::csrfToken(session: $session),
                    path: '/backend/userImpersonateEnd.html',
                )],
            );
            AccessControlTest::fail('The end of the impersonation redirects.');
        } catch (ResponseSentException) {
        }
        $this->assertSame($ownSessionId, $authSession->getAuthSessionId());
    }

    public function testImpersonatingAUserWithoutBackendPageLeadsToTheFallbackPath(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings());
        $session = new Session(storage: new ArraySessionStorage());
        $this->logIn(renderer: $renderer, session: $session);
        $authSession = new AuthSession(session: $session);
        $ownSessionId = $authSession->getAuthSessionId();
        $memberId = $this->createUserWithProjectRight(withAdministratorGroup: false);
        $viewContext = ViewContextFactory::create(
            route: new Route(path: '/', viewDirectory: __DIR__, requiresLogin: false),
            fileTitle: 'index',
            session: $session,
        );
        $this->assertNull($renderer->actraBackend->getCancelSessionChangeHref(viewContext: $viewContext));
        $responseSender = new RecordingResponseSender();

        try {
            $renderer->render(
                languageCode: 'de',
                fileTitle: 'userImpersonate',
                pathVars: [(string) $memberId],
                session: $session,
                queryParameters: [CsrfTokenSource::FIELD_NAME => CsrfLinkToken::create(
                    csrfToken: ViewContextFactory::csrfToken(session: $session),
                    path: '/backend/userImpersonate-' . $memberId . '.html',
                )],
                responseSender: $responseSender,
            );
            AccessControlTest::fail('The impersonation redirects.');
        } catch (ResponseSentException) {
        }
        $this->assertSame('https://example.com/', $responseSender->sentResponse?->getHeader(key: 'Location'));
        $this->assertNotSame($ownSessionId, $authSession->getAuthSessionId());
        $this->assertSame(
            1,
            $this->db->selectRow(
                sql: 'SELECT COUNT(*) AS n FROM auth_audit_log WHERE action=? AND target_user_id=?',
                parameters: [AuditActionEnum::IMPERSONATION_STARTED->value, $memberId],
            )?->getInt(column: 'n'),
        );

        // The website shows the link of the backend that ends the impersonation
        $cancelHref = $renderer->actraBackend->getCancelSessionChangeHref(viewContext: $viewContext)
            ?? AccessControlTest::fail('No link to cancel the session change.');
        $this->assertStringStartsWith('/backend/userImpersonateEnd.html?' . CsrfTokenSource::FIELD_NAME . '=', $cancelHref);
        parse_str(string: (string) parse_url(url: $cancelHref, component: PHP_URL_QUERY), result: $query);
        $token = $query[CsrfTokenSource::FIELD_NAME] ?? null;
        $this->assertIsString($token);

        try {
            $renderer->render(
                languageCode: 'de',
                fileTitle: 'userImpersonateEnd',
                pathVars: [],
                session: $session,
                queryParameters: [CsrfTokenSource::FIELD_NAME => $token],
            );
            AccessControlTest::fail('The end of the impersonation redirects.');
        } catch (ResponseSentException) {
        }
        $this->assertSame($ownSessionId, $authSession->getAuthSessionId());
        $this->assertNull($renderer->actraBackend->getCancelSessionChangeHref(viewContext: $viewContext));
    }

    /**
     * A member of the website on the backend path (its default page `login`) gets the page of the project, no error.
     */
    public function testUserWithoutBackendPageLeavesTheBackendPathForTheProjectPage(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings());
        $session = new Session(storage: new ArraySessionStorage());
        $renderer->logIn(session: $session, userId: $this->createUserWithProjectRight(withAdministratorGroup: false));
        $responseSender = new RecordingResponseSender();

        try {
            $renderer->render(
                languageCode: 'de',
                fileTitle: 'login',
                pathVars: [],
                session: $session,
                responseSender: $responseSender,
            );
            AccessControlTest::fail('The backend path redirects.');
        } catch (ResponseSentException) {
        }
        $this->assertSame('https://example.com/', $responseSender->sentResponse?->getHeader(key: 'Location'));
    }

    public function testImpersonationEndsWhenTheImpersonatorLosesTheRight(): void
    {
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings());
        $session = new Session(storage: new ArraySessionStorage());
        $adminId = $this->logIn(renderer: $renderer, session: $session);
        $authSession = new AuthSession(session: $session);
        $otherUserId = $this->testUsers->create(email: AccessControlTest::email());
        $authSession->logIn(
            authSessionId: $renderer->actraBackend->getRepositories()->sessions()->insert(
                parentId: $authSession->getAuthSessionId(),
                userId: $otherUserId,
                clientData: BackendPageRenderer::createClientData(),
            ),
        );
        $this->db->execute(sql: 'UPDATE auth_users SET is_active=0 WHERE id=?', parameters: [$adminId]);

        try {
            $renderer->render(languageCode: 'de', fileTitle: 'profile', pathVars: [], session: $session);
            AccessControlTest::fail('The impersonation goes on.');
        } catch (UnauthorizedException) {
        }
        $this->assertFalse($authSession->isLoggedIn());
    }
}
