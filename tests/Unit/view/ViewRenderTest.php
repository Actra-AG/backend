<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\view;

use actra\backend\settings\AuthTokenTypeEnum;
use actra\backend\settings\LoginHandOverSettings;
use actra\backend\tests\Double\BackendPageRenderer;
use actra\backend\tests\Double\TestApiKeys;
use actra\backend\tests\Double\TestDatabase;
use actra\backend\tests\Double\TestUsers;
use actra\yuf\auth\LoginHandOver;
use actra\yuf\clock\SystemClock;
use actra\yuf\mailer\SentMail;
use actra\yuf\session\ArraySessionStorage;
use actra\yuf\session\Session;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Renders every view of the backend in all four languages, logged out and logged in where the view allows it: a
 * missing replacement or a broken template fails (`TemplateException`), as does a placeholder left in the output.
 */
final class ViewRenderTest extends TestCase
{
    private const array LOGGED_OUT_VIEWS = [
        'login',
        'loginPassword',
        'loginToken',
        'loginPasswordToken',
        'loginTicket',
        'logout',
        'passwordForgotten',
        'passwordForgottenRes',
        'passwordReset',
        'passwordResetRes',
    ];
    /** login and loginToken redirect a logged-in user, profileCreatePassword is rendered without password */
    private const array LOGGED_IN_VIEWS = [
        'auditLog',
        'loginPassword',
        'loginPasswordToken',
        'logout',
        'passwordForgotten',
        'passwordForgottenRes',
        'passwordReset',
        'passwordResetRes',
        'notification',
        'notificationSend',
        'notifications',
        'profile',
        'profileChangePassword',
        'profileGenerateApiKey',
        'profileRemoveApiKey',
        'profileRemovePassword',
        'sentEmails',
        'tokens',
        'user',
        'userAdd',
        'userDelete',
        'userGenerateApiKey',
        'userInvite',
        'userMod',
        'userRemoveApiKey',
        'users',
        'visits',
    ];
    private BackendPageRenderer $renderer;
    private TestUsers $testUsers;

    #[\Override]
    protected function setUp(): void
    {
        $this->testUsers = new TestUsers(db: TestDatabase::connect());
        $this->renderer = new BackendPageRenderer(
            dbSettings: TestDatabase::settings(),
            // loginTicket without ticket: the page with the link to the login page, the directory is not used
            loginHandOver: new LoginHandOverSettings(
                loginHandOver: new LoginHandOver(directory: sys_get_temp_dir() . '/backend-unused-hand-over', clock: new SystemClock()),
                allowedHosts: [],
            ),
            languageCodes: ['de', 'en', 'fr', 'it'],
        );
    }

    private static function email(string $name): string
    {
        return $name . '-' . bin2hex(string: random_bytes(length: 4)) . '@example.com';
    }

    /**
     * @return iterable<string, array{string, string, ?bool}> Language, file title and login (`null`: logged out,
     *     otherwise whether the user has a password)
     */
    public static function views(): iterable
    {
        foreach (['de', 'en', 'fr', 'it'] as $languageCode) {
            foreach (ViewRenderTest::LOGGED_OUT_VIEWS as $fileTitle) {
                yield $languageCode . ' ' . $fileTitle . ' logged out' => [$languageCode, $fileTitle, null];
            }
            foreach (ViewRenderTest::LOGGED_IN_VIEWS as $fileTitle) {
                yield $languageCode . ' ' . $fileTitle . ' logged in' => [$languageCode, $fileTitle, true];
            }
            yield $languageCode . ' profileCreatePassword logged in' => [$languageCode, 'profileCreatePassword', false];
        }
    }

    #[DataProvider('views')]
    public function testViewIsRendered(string $languageCode, string $fileTitle, ?bool $withPassword): void
    {
        $session = new Session(storage: new ArraySessionStorage());
        $userId = $withPassword === null ? null : $this->logIn(session: $session, withPassword: $withPassword);

        $html = $this->renderer->render(
            languageCode: $languageCode,
            fileTitle: $fileTitle,
            pathVars: $this->createPathVars(fileTitle: $fileTitle, userId: $userId),
            session: $session,
        );

        $this->assertStringContainsString(' lang="' . $languageCode . '">', $html);
        $this->assertStringContainsString('</html>', $html);
        // The default message of notificationSend keeps [firstName] and [lastName] for the recipients
        $this->assertDoesNotMatchRegularExpression(
            '/\[[a-zA-Z][a-zA-Z0-9]*]/',
            (string) preg_replace(pattern: '/<textarea.*?<\/textarea>/s', replacement: '', subject: $html),
        );
    }

    public function testPasswordResetResLinksToTheLogin(): void
    {
        $html = $this->renderer->render(
            languageCode: 'de',
            fileTitle: 'passwordResetRes',
            pathVars: [],
            session: new Session(storage: new ArraySessionStorage()),
        );

        $this->assertStringContainsString('<a href="/backend/loginPassword.html">Anmelden</a>', $html);
    }

    /**
     * The name column of the user list and of the notification list: "[firstName] [lastName]" filled.
     */
    #[TestWith(['users'])]
    #[TestWith(['notifications'])]
    public function testNameColumnShowsFirstAndLastName(string $fileTitle): void
    {
        $session = new Session(storage: new ArraySessionStorage());
        $email = ViewRenderTest::email(name: 'name');
        $userId = $this->logIn(session: $session, withPassword: true, email: $email);
        $this->renderer->actraBackend->getRepositories()->notifications()->insert(
            authGroupId: 1,
            sentByUserId: $userId,
            subject: 'Subject',
            message: 'Message',
        );

        $html = $this->renderer->render(
            languageCode: 'de',
            fileTitle: $fileTitle,
            pathVars: [],
            session: $session,
            postParameters: $fileTitle === 'users' ? ['searchQuery' => $email] : [],
        );

        $this->assertStringContainsString('>Test User<', $html);
        $this->assertStringNotContainsString('[lastName]', $html);
    }

    /**
     * The log of sent emails is searched in the recipients and the subject, newest first.
     */
    public function testSentEmailsAreSearchedByRecipient(): void
    {
        $session = new Session(storage: new ArraySessionStorage());
        $this->logIn(session: $session, withPassword: true);
        $sentEmails = $this->renderer->actraBackend->getRepositories()->sentEmails();
        $recipient = ViewRenderTest::email(name: 'recipient');
        $sentEmail = static fn(string $to, string $subject, string $sentAt): SentMail => new SentMail(
            sentAt: new DateTimeImmutable(datetime: $sentAt),
            fromEmail: 'backend@example.com',
            toEmails: [$to],
            ccEmails: [],
            bccEmails: [],
            subject: $subject,
        );
        $sentEmails->insert(sentMail: $sentEmail($recipient, 'Older mail', '2026-01-01 10:00:00'));
        $sentEmails->insert(sentMail: $sentEmail($recipient, 'Newer mail', '2026-01-02 10:00:00'));
        $sentEmails->insert(sentMail: $sentEmail(ViewRenderTest::email(name: 'other'), 'Other mail', 'now'));

        $byRecipient = $this->renderer->render(
            languageCode: 'en',
            fileTitle: 'sentEmails',
            pathVars: [],
            session: $session,
            postParameters: ['searchQuery' => $recipient],
        );
        $bySubject = $this->renderer->render(
            languageCode: 'en',
            fileTitle: 'sentEmails',
            pathVars: [],
            session: $session,
            postParameters: ['searchQuery' => 'Older'],
        );

        $this->assertStringContainsString('>' . $recipient . '<', $byRecipient);
        $this->assertStringNotContainsString('>Other mail<', $byRecipient);
        $newer = strpos(haystack: $byRecipient, needle: '>Newer mail<');
        $older = strpos(haystack: $byRecipient, needle: '>Older mail<');
        $this->assertIsInt($newer);
        $this->assertIsInt($older);
        $this->assertLessThan($older, $newer);
        $this->assertStringContainsString('>Older mail<', $bySubject);
        $this->assertStringNotContainsString('>Newer mail<', $bySubject);
    }

    /**
     * Logs in a new user with backend rights, an IP whitelist and an API key; returns the ID of the user.
     */
    private function logIn(Session $session, bool $withPassword, ?string $email = null): int
    {
        $userId = $this->testUsers->create(
            email: $email ?? ViewRenderTest::email(name: 'render'),
            password: $withPassword ? 'correct horse battery staple' : null,
            ipWhitelist: [BackendPageRenderer::IP_ADDRESS],
        );
        TestApiKeys::create(repositories: $this->renderer->actraBackend->getRepositories(), userId: $userId);
        $this->renderer->logIn(session: $session, userId: $userId);

        return $userId;
    }

    /**
     * @return list<string>
     */
    private function createPathVars(string $fileTitle, ?int $userId): array
    {
        $repositories = $this->renderer->actraBackend->getRepositories();

        return match ($fileTitle) {
            'notification' => [
                (string) $repositories->notifications()->insert(
                    authGroupId: 1,
                    sentByUserId: $userId ?? throw new LogicException(message: 'The view needs a login.'),
                    subject: 'Subject',
                    message: "Line 1\nLine 2",
                ),
            ],
            'passwordReset' => [
                $repositories->tokens()->createToken(
                    dbAuthUser: $repositories->users()->selectById(
                        id: $this->testUsers->create(email: ViewRenderTest::email(name: 'reset')),
                    ) ?? throw new LogicException(message: 'The user was not created.'),
                    authTokenTypeEnum: AuthTokenTypeEnum::PASSWORD,
                    clientData: BackendPageRenderer::createClientData(),
                ),
            ],
            'user', 'userDelete', 'userGenerateApiKey', 'userInvite', 'userMod' => [
                (string) $this->createOtherUser(),
            ],
            'profileRemoveApiKey' => [
                TestApiKeys::publicId(apiKey: TestApiKeys::create(
                    repositories: $repositories,
                    userId: $userId ?? throw new LogicException(message: 'The view needs a login.'),
                )),
            ],
            'userRemoveApiKey' => $this->createOtherUserWithKey(),
            default => [],
        };
    }

    /**
     * A user with an IP whitelist and an API key, for the views of another user.
     */
    private function createOtherUser(): int
    {
        return $this->createOtherUserWithKeyId()['userId'];
    }

    /**
     * @return list<string> The path variables of the other user and its key
     */
    private function createOtherUserWithKey(): array
    {
        $ids = $this->createOtherUserWithKeyId();

        return [(string) $ids['userId'], $ids['publicId']];
    }

    /**
     * @return array{userId: int, publicId: string}
     */
    private function createOtherUserWithKeyId(): array
    {
        $userId = $this->testUsers->create(
            email: ViewRenderTest::email(name: 'other'),
            ipWhitelist: ['192.0.2.30'],
        );
        $apiKey = TestApiKeys::create(repositories: $this->renderer->actraBackend->getRepositories(), userId: $userId);

        return ['userId' => $userId, 'publicId' => TestApiKeys::publicId(apiKey: $apiKey)];
    }
}
