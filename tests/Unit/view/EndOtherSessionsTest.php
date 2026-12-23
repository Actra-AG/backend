<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\view;

use actra\backend\libs\db\BackendRepositories;
use actra\backend\settings\AuthTokenTypeEnum;
use actra\backend\tests\Double\BackendPageRenderer;
use actra\backend\tests\Double\RecordingResponseSender;
use actra\backend\tests\Double\ResponseSentException;
use actra\backend\tests\Double\TestDatabase;
use actra\backend\tests\Double\TestUsers;
use actra\backend\tests\Double\ViewContextFactory;
use actra\yuf\auth\AuthSession;
use actra\yuf\security\CsrfTokenSource;
use actra\yuf\session\ArraySessionStorage;
use actra\yuf\session\Session;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A user who changes his password or his own email address stays logged in; his other sessions, the impersonation
 * sessions started from them and his open tokens end (on a connection in safe update mode, the default of yuf).
 */
final class EndOtherSessionsTest extends TestCase
{
    private const string PASSWORD = 'correct horse battery staple';
    private const string NEW_PASSWORD = 'another horse battery staple';
    private TestUsers $testUsers;
    private BackendPageRenderer $renderer;
    private BackendRepositories $repositories;

    #[\Override]
    protected function setUp(): void
    {
        $this->testUsers = new TestUsers(db: TestDatabase::connect());
        $this->renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings());
        $this->repositories = $this->renderer->actraBackend->getRepositories();
    }

    /**
     * @return iterable<string, array{string, ?string, array<string, string>, ?string}>
     */
    public static function passwordChanges(): iterable
    {
        $newPassword = [
            'newPassword' => EndOtherSessionsTest::NEW_PASSWORD,
            'newPasswordConfirm' => EndOtherSessionsTest::NEW_PASSWORD,
        ];
        $oldPassword = ['oldPassword' => EndOtherSessionsTest::PASSWORD];

        yield 'create' => ['profileCreatePassword', null, $newPassword, EndOtherSessionsTest::NEW_PASSWORD];
        yield 'change' => [
            'profileChangePassword',
            EndOtherSessionsTest::PASSWORD,
            [...$oldPassword, ...$newPassword],
            EndOtherSessionsTest::NEW_PASSWORD,
        ];
        yield 'remove' => ['profileRemovePassword', EndOtherSessionsTest::PASSWORD, $oldPassword, null];
    }

    /**
     * @param array<string, string> $postParameters
     */
    #[DataProvider('passwordChanges')]
    public function testPasswordChangeEndsTheOtherSessions(
        string $fileTitle,
        ?string $password,
        array $postParameters,
        ?string $expectedPassword,
    ): void {
        $userId = $this->testUsers->create(email: $this->email(), password: $password);

        $this->assertRequestEndsOtherSessions(
            userId: $userId,
            fileTitle: $fileTitle,
            pathVars: [],
            postParameters: [...$postParameters, 'save' => ''],
            formName: 'ProfilePasswordForm',
        );

        $storedPassword = $this->repositories->users()->selectById(id: $userId)?->password;
        if ($expectedPassword === null) {
            $this->assertNull($storedPassword);
        } else {
            $this->assertTrue($storedPassword?->isValid(rawPassword: $expectedPassword));
        }
    }

    public function testChangeOfTheOwnEmailAddressEndsTheOtherSessions(): void
    {
        $userId = $this->testUsers->create(email: $this->email());
        $newEmail = $this->email();

        $this->assertRequestEndsOtherSessions(
            userId: $userId,
            fileTitle: 'userMod',
            pathVars: [(string) $userId],
            postParameters: [
                'firstName' => 'Test',
                'lastName' => 'User',
                'email' => $newEmail,
                'phone' => '',
                'active' => ['checked'],
                'userGroups' => ['1'],
                'ipWhitelistField' => '',
                'save' => '',
            ],
            formName: 'UserModForm-' . $userId,
        );

        $this->assertSame($newEmail, $this->repositories->users()->selectById(id: $userId)?->email);
    }

    /**
     * @param list<string> $pathVars
     * @param array<string, string|list<string>> $postParameters
     */
    private function assertRequestEndsOtherSessions(
        int $userId,
        string $fileTitle,
        array $pathVars,
        array $postParameters,
        string $formName,
    ): void {
        $sessions = $this->repositories->sessions();
        $clientData = BackendPageRenderer::createClientData();
        $session = new Session(storage: new ArraySessionStorage());
        $this->renderer->logIn(session: $session, userId: $userId);
        $currentId = new AuthSession(session: $session)->getAuthSessionId();
        $otherId = $sessions->insert(parentId: null, userId: $userId, clientData: $clientData);
        $impersonatedUserId = $this->testUsers->create(email: $this->email());
        $impersonationId = $sessions->insert(parentId: $otherId, userId: $impersonatedUserId, clientData: $clientData);
        $foreignId = $sessions->insert(parentId: null, userId: $impersonatedUserId, clientData: $clientData);
        $token = $this->repositories->tokens()->createToken(
            dbAuthUser: $this->repositories->users()->selectById(id: $userId)
                ?? throw new LogicException(message: 'The user was not created.'),
            authTokenTypeEnum: AuthTokenTypeEnum::PASSWORD,
            clientData: $clientData,
        );

        $responseSender = new RecordingResponseSender();
        try {
            $html = $this->renderer->render(
                languageCode: 'en',
                fileTitle: $fileTitle,
                pathVars: $pathVars,
                session: $session,
                postParameters: [
                    CsrfTokenSource::FIELD_NAME => ViewContextFactory::csrfToken(session: $session),
                    ...$postParameters,
                ],
                formName: $formName,
                responseSender: $responseSender,
            );
            self::fail('The form was not saved: ' . $html);
        } catch (ResponseSentException) {
            // The saved form redirects
        }

        $this->assertSame($currentId, new AuthSession(session: $session)->getAuthSessionId());
        $this->assertNotNull($sessions->selectById(id: $currentId), 'The current session stays.');
        $this->assertNotNull($sessions->selectById(id: $foreignId), 'The sessions of other users stay.');
        $this->assertNull($sessions->selectById(id: $otherId), 'The other sessions of the user end.');
        $this->assertNull($sessions->selectById(id: $impersonationId), 'Impersonations started from them end.');
        $this->assertNull(
            $this->repositories->tokens()->getClaimable(authTokenType: AuthTokenTypeEnum::PASSWORD, token: $token),
            'The open tokens of the user end.',
        );
    }

    private function email(): string
    {
        return 'end-sessions-' . bin2hex(string: random_bytes(length: 4)) . '@example.com';
    }
}
