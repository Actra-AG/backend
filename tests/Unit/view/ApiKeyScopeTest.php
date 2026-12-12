<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\view;

use actra\backend\libs\db\DbAuthApiKeyRepository;
use actra\backend\libs\form\ConfirmationForm;
use actra\backend\tests\Double\BackendPageRenderer;
use actra\backend\tests\Double\ResponseSentException;
use actra\backend\tests\Double\TestApiKeys;
use actra\backend\tests\Double\TestDatabase;
use actra\backend\tests\Double\TestUsers;
use actra\backend\tests\Double\ViewContextFactory;
use actra\yuf\db\FrameworkDb;
use actra\yuf\exception\NotFoundException;
use actra\yuf\security\CsrfTokenSource;
use actra\yuf\session\ArraySessionStorage;
use actra\yuf\session\Session;
use PHPUnit\Framework\TestCase;

/**
 * Several API keys per user, each with a name and a subset of the rights of its user.
 */
final class ApiKeyScopeTest extends TestCase
{
    private FrameworkDb $db;
    private BackendPageRenderer $renderer;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = TestDatabase::connect();
        $this->renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings());
    }

    public function testTheFormOffersOnlyTheRightsOfTheUserAndNoneIsTicked(): void
    {
        $userId = $this->createUser(rightNames: ['backend_access', 'view_sent_emails']);

        $html = $this->render(fileTitle: 'userGenerateApiKey', pathVars: [(string) $userId]);

        $this->assertStringContainsString('Zugriff ins Backend', $html);
        $this->assertStringContainsString('Gesendete E-Mails ansehen', $html);
        $this->assertStringNotContainsString('Benutzer verwalten', $html);
        $this->assertStringNotContainsString('checked', $html);
    }

    public function testAKeyGetsTheSelectedRightsAndTheOtherKeysStay(): void
    {
        $userId = $this->createUser(rightNames: ['backend_access', 'view_sent_emails']);
        $existingKey = TestApiKeys::create(repositories: $this->renderer->actraBackend->getRepositories(), userId: $userId);

        $this->render(fileTitle: 'userGenerateApiKey', pathVars: [(string) $userId], postParameters: [
            'apiKeyName' => ' Shop export ',
            'apiKeyRights' => ['view_sent_emails'],
        ]);

        $apiKeys = $this->renderer->actraBackend->getRepositories()->apiKeys();
        $this->assertNotNull($apiKeys->findByBearer(bearer: $existingKey));
        $names = [];
        foreach ($apiKeys->selectByUserId(userId: $userId)->items as $dbAuthApiKey) {
            $names[$dbAuthApiKey->name] = $dbAuthApiKey->rightNames;
        }
        $this->assertSame(['Shop export' => ['view_sent_emails'], 'Test key' => ['backend_access', 'view_sent_emails']], $names);
        $html = $this->render(fileTitle: 'user', pathVars: [(string) $userId]);
        $this->assertStringContainsString('Shop export', $html);
        $this->assertStringContainsString('Rechte: Gesendete E-Mails ansehen', $html);
    }

    public function testARightTheUserDoesNotHaveIsRefused(): void
    {
        $userId = $this->createUser(rightNames: ['backend_access']);

        $html = $this->render(fileTitle: 'userGenerateApiKey', pathVars: [(string) $userId], postParameters: [
            'apiKeyName' => 'Shop export',
            'apiKeyRights' => ['manage_users'],
        ]);

        $this->assertStringContainsString('<form', $html);
        $this->assertFalse($this->renderer->actraBackend->getRepositories()->apiKeys()->hasByUserId(userId: $userId));
    }

    public function testNameAndRightsAreRequired(): void
    {
        $userId = $this->createUser(rightNames: ['backend_access']);

        $html = $this->render(fileTitle: 'userGenerateApiKey', pathVars: [(string) $userId], postParameters: [
            'apiKeyName' => ' ',
        ]);

        $this->assertStringContainsString('Bitte einen Namen für den Key eingeben', $html);
        $this->assertStringContainsString('Bitte mindestens ein Recht auswählen.', $html);
        $this->assertFalse($this->renderer->actraBackend->getRepositories()->apiKeys()->hasByUserId(userId: $userId));
    }

    public function testOnlyTheSelectedKeyIsRemoved(): void
    {
        $userId = $this->createUser(rightNames: ['backend_access']);
        $repositories = $this->renderer->actraBackend->getRepositories();
        $keptKey = TestApiKeys::create(repositories: $repositories, userId: $userId, name: 'Kept');
        $removedKey = TestApiKeys::create(repositories: $repositories, userId: $userId, name: 'Removed');

        $html = $this->render(fileTitle: 'userRemoveApiKey', pathVars: [(string) $userId, TestApiKeys::publicId(apiKey: $removedKey)]);
        $this->assertStringContainsString('Den API-Key «Removed» wirklich entfernen?', $html);
        $this->render(
            fileTitle: 'userRemoveApiKey',
            pathVars: [(string) $userId, TestApiKeys::publicId(apiKey: $removedKey)],
            postParameters: [],
            confirm: true,
        );

        $this->assertNotNull($repositories->apiKeys()->findByBearer(bearer: $keptKey));
        $this->assertNull($repositories->apiKeys()->findByBearer(bearer: $removedKey));
    }

    public function testTheKeyOfAnotherUserCannotBeRemovedThroughThePath(): void
    {
        $userId = $this->createUser(rightNames: ['backend_access']);
        $otherKey = TestApiKeys::create(
            repositories: $this->renderer->actraBackend->getRepositories(),
            userId: $this->createUser(rightNames: ['backend_access']),
        );

        $this->expectException(NotFoundException::class);
        $this->render(fileTitle: 'userRemoveApiKey', pathVars: [(string) $userId, TestApiKeys::publicId(apiKey: $otherKey)]);
    }

    public function testNoMoreKeysAboveTheLimit(): void
    {
        $userId = $this->createUser(rightNames: ['backend_access']);
        for ($i = 0; $i < DbAuthApiKeyRepository::MAX_KEYS_PER_USER; $i++) {
            TestApiKeys::create(repositories: $this->renderer->actraBackend->getRepositories(), userId: $userId);
        }

        $html = $this->render(fileTitle: 'user', pathVars: [(string) $userId]);
        $this->assertStringContainsString('Ein Benutzer kann höchstens 10 API-Keys haben.', $html);
        $this->assertStringNotContainsString('userGenerateApiKey-' . $userId . '.html', $html);
        $this->expectException(NotFoundException::class);
        $this->render(fileTitle: 'userGenerateApiKey', pathVars: [(string) $userId]);
    }

    /**
     * A user with an IP whitelist in a new group with these rights.
     *
     * @param list<string> $rightNames
     */
    private function createUser(array $rightNames): int
    {
        $userId = new TestUsers(db: $this->db)->create(
            email: 'api-scope-' . bin2hex(string: random_bytes(length: 4)) . '@example.com',
            withRights: false,
            ipWhitelist: ['192.0.2.40'],
        );
        $this->db->execute(sql: 'INSERT INTO auth_groups SET title=?', parameters: ['Scope ' . $userId]);
        $groupId = $this->db->getLastInsertId();
        $this->db->execute(sql: 'INSERT INTO auth_group_user SET user_id=?, group_id=?', parameters: [$userId, $groupId]);
        foreach ($rightNames as $rightName) {
            $this->db->execute(
                sql: 'INSERT INTO auth_group_right SET group_id=?, right_name=?',
                parameters: [$groupId, $rightName],
            );
        }

        return $userId;
    }

    /**
     * As an administrator; with `$postParameters` or `$confirm` the confirmation form is sent.
     *
     * @param list<string> $pathVars
     * @param ?array<string, string|list<string>> $postParameters
     */
    private function render(string $fileTitle, array $pathVars, ?array $postParameters = null, bool $confirm = false): string
    {
        $session = new Session(storage: new ArraySessionStorage());
        $actorId = new TestUsers(db: $this->db)->create(
            email: 'api-scope-admin-' . bin2hex(string: random_bytes(length: 4)) . '@example.com',
            ipWhitelist: [BackendPageRenderer::IP_ADDRESS],
        );
        $this->renderer->logIn(session: $session, userId: $actorId);
        $send = $postParameters !== null || $confirm;
        try {
            return $this->renderer->render(
                languageCode: 'de',
                fileTitle: $fileTitle,
                pathVars: $pathVars,
                session: $session,
                postParameters: $send ? [
                    CsrfTokenSource::FIELD_NAME => ViewContextFactory::csrfToken(session: $session),
                    ...($postParameters ?? []),
                    ConfirmationForm::CONTROL_NAME => '',
                ] : [],
                formName: $send ? ConfirmationForm::NAME : null,
            );
        } catch (ResponseSentException) {
            return '';
        }
    }
}
