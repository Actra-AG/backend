<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\view;

use actra\backend\libs\form\ConfirmationForm;
use actra\backend\tests\Double\BackendPageRenderer;
use actra\backend\tests\Double\RecordingResponseSender;
use actra\backend\tests\Double\ResponseSentException;
use actra\backend\tests\Double\TestApiKeys;
use actra\backend\tests\Double\TestDatabase;
use actra\backend\tests\Double\TestUsers;
use actra\backend\tests\Double\ViewContextFactory;
use actra\yuf\clock\SystemClock;
use actra\yuf\db\FrameworkDb;
use actra\yuf\mailer\RecordingMailer;
use actra\yuf\security\CsrfTokenSource;
use actra\yuf\session\ArraySessionStorage;
use actra\yuf\session\Session;
use PHPUnit\Framework\TestCase;

/**
 * A user gets an email when an API key is created for him or his IP whitelist changes, by himself or by a manager.
 */
final class SecurityNoticeTest extends TestCase
{
    private FrameworkDb $db;
    private RecordingMailer $mailer;
    private BackendPageRenderer $renderer;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = TestDatabase::connect();
        $this->mailer = new RecordingMailer(clock: new SystemClock());
        $this->renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings(), mailer: $this->mailer);
    }

    public function testAManagerCreatingAnApiKeyNotifiesTheUser(): void
    {
        $userId = $this->createUser();

        $this->post(
            actorId: $this->createUser(),
            fileTitle: 'userGenerateApiKey',
            userId: $userId,
            formName: ConfirmationForm::NAME,
            postParameters: [...TestApiKeys::FORM_FIELDS, ConfirmationForm::CONTROL_NAME => ''],
        );

        $this->assertNotice(userId: $userId, subject: 'Ein neuer API-Key für Ihr Konto');
    }

    public function testAUserCreatingHisApiKeyIsNotified(): void
    {
        $userId = $this->createUser();

        $this->post(
            actorId: $userId,
            fileTitle: 'profileGenerateApiKey',
            userId: null,
            formName: ConfirmationForm::NAME,
            postParameters: [...TestApiKeys::FORM_FIELDS, ConfirmationForm::CONTROL_NAME => ''],
        );

        $this->assertNotice(userId: $userId, subject: 'Ein neuer API-Key für Ihr Konto');
    }

    public function testAManagerChangingTheWhitelistNotifiesTheUserAtHisStoredAddress(): void
    {
        $userId = $this->createUser();
        $email = $this->email(userId: $userId);

        $this->post(
            actorId: $this->createUser(),
            fileTitle: 'userMod',
            userId: $userId,
            formName: 'UserModForm-' . $userId,
            postParameters: [
                'firstName' => 'Test',
                'lastName' => 'User',
                'email' => 'changed-' . $email,
                'phone' => '',
                'active' => ['checked'],
                'userGroups' => ['1'],
                'ipWhitelistField' => BackendPageRenderer::IP_ADDRESS . "\n192.0.2.7",
                'save' => '',
            ],
        );

        $this->assertNotice(
            userId: $userId,
            subject: 'Die IP-Whitelist Ihres Kontos wurde geändert',
            email: $email,
            // Blank line before the label, then one address per line
            bodyPart: BackendPageRenderer::IP_ADDRESS . ").\n\nSie lautet jetzt:\n" . BackendPageRenderer::IP_ADDRESS . "\n192.0.2.7\n\n",
        );
    }

    public function testAUserChangingHisWhitelistIsNotifiedOnlyForAChange(): void
    {
        $userId = $this->createUser();
        $profile = [
            'firstName' => 'Test',
            'lastName' => 'User',
            'phone' => '',
            'save' => '',
        ];

        // Only the phone changes
        $this->post(actorId: $userId, fileTitle: 'profile', userId: null, formName: 'ProfileForm', postParameters: [
            ...$profile,
            'phone' => '+41 44 000 00 00',
            'ipWhitelistField' => BackendPageRenderer::IP_ADDRESS,
        ]);
        $this->assertSame([], $this->mailer->sentMails);
        $this->post(actorId: $userId, fileTitle: 'profile', userId: null, formName: 'ProfileForm', postParameters: [
            ...$profile,
            'ipWhitelistField' => '',
        ]);

        $this->assertNotice(userId: $userId, subject: 'Die IP-Whitelist Ihres Kontos wurde geändert', bodyPart: "Sie lautet jetzt:\n(leer)\n");
    }

    private function assertNotice(int $userId, string $subject, ?string $email = null, ?string $bodyPart = null): void
    {
        $this->assertCount(1, $this->mailer->sentMails);
        $sentMail = $this->mailer->sentMails[0];
        $this->assertSame($subject, $sentMail->getSubject());
        $this->assertStringContainsString(BackendPageRenderer::IP_ADDRESS, $sentMail->getBody());
        if ($bodyPart !== null) {
            $this->assertStringContainsString($bodyPart, $sentMail->getBody());
        }
        $this->assertSame(
            $subject,
            $this->db->selectRow(
                sql: 'SELECT subject FROM sent_emails WHERE to_emails=? ORDER BY id DESC LIMIT 1',
                parameters: [$email ?? $this->email(userId: $userId)],
            )?->getString(column: 'subject'),
        );
    }

    private function createUser(): int
    {
        return new TestUsers(db: $this->db)->create(
            email: 'notice-' . bin2hex(string: random_bytes(length: 4)) . '@example.com',
            ipWhitelist: [BackendPageRenderer::IP_ADDRESS],
        );
    }

    private function email(int $userId): string
    {
        return (
            $this->renderer->actraBackend->getRepositories()->users()->selectById(id: $userId)
            ?? self::fail('No user ' . $userId)
        )->email;
    }

    /**
     * @param array<string, string|list<string>> $postParameters
     */
    private function post(
        int $actorId,
        string $fileTitle,
        ?int $userId,
        string $formName,
        array $postParameters,
    ): void {
        $session = new Session(storage: new ArraySessionStorage());
        $this->renderer->logIn(session: $session, userId: $actorId);
        $csrfToken = ViewContextFactory::csrfToken(session: $session);
        $responseSender = new RecordingResponseSender();
        try {
            $this->renderer->render(
                languageCode: 'de',
                fileTitle: $fileTitle,
                pathVars: $userId === null ? [] : [(string) $userId],
                session: $session,
                postParameters: [CsrfTokenSource::FIELD_NAME => $csrfToken, ...$postParameters],
                formName: $formName,
                queryParameters: [CsrfTokenSource::FIELD_NAME => $csrfToken],
                responseSender: $responseSender,
            );
        } catch (ResponseSentException) {
            // A saved form or a confirmed action redirects
        }
        $responseSender->runAfterResponseCallbacks();
    }
}
