<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\libs\auth;

use actra\backend\libs\audit\AuditLog;
use actra\backend\libs\auth\UserController;
use actra\backend\libs\auth\UserScopeGuard;
use actra\backend\libs\db\BackendRepositories;
use actra\backend\tests\Double\RecordingUserDeleteHandler;
use actra\backend\tests\Double\TestDatabase;
use actra\backend\tests\Double\TestUsers;
use actra\yuf\auth\AuthSession;
use actra\yuf\session\ArraySessionStorage;
use actra\yuf\session\Session;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The `UserDeleteHandler` of the project runs inside the delete transaction, on the repositories of the controller.
 */
final class UserControllerTest extends TestCase
{
    private BackendRepositories $repositories;
    private TestUsers $testUsers;

    #[\Override]
    protected function setUp(): void
    {
        $this->repositories = BackendRepositories::fromDb(db: TestDatabase::connect());
        $this->testUsers = new TestUsers(db: $this->repositories->db());
    }

    private function createController(RecordingUserDeleteHandler $handler): UserController
    {
        return new UserController(
            repositories: $this->repositories,
            userDeleteHandler: $handler,
            authSession: new AuthSession(session: new Session(storage: new ArraySessionStorage())),
            currentUser: null,
            userScopeGuard: new UserScopeGuard(userScope: null, actor: null, repositories: $this->repositories),
            auditLog: new AuditLog(repositories: $this->repositories, actor: null, ipAddress: '192.0.2.1'),
        );
    }

    private function userExists(int $userId): bool
    {
        return $this->repositories->db()->selectRow(
            sql: 'SELECT id FROM auth_users WHERE id=?',
            parameters: [$userId],
        ) !== null;
    }

    public function testHandlerGetsTheUserIdAndTheRepositoriesOfTheTransaction(): void
    {
        $userId = $this->testUsers->create(email: 'user-controller-delete@example.invalid');
        $handler = new RecordingUserDeleteHandler();

        $this->createController(handler: $handler)->deleteUser(userId: $userId);

        $this->assertSame($userId, $handler->userId);
        $this->assertSame($this->repositories, $handler->repositories);
        $this->assertTrue($handler->wasInTransaction);
        $this->assertFalse($this->userExists(userId: $userId));
    }

    public function testExceptionOfTheHandlerRollsBackAndKeepsTheUser(): void
    {
        $userId = $this->testUsers->create(email: 'user-controller-rollback@example.invalid');
        $handler = new RecordingUserDeleteHandler(fail: true);

        try {
            $this->createController(handler: $handler)->deleteUser(userId: $userId);
            UserControllerTest::fail('The exception of the handler was not rethrown.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('Handler failed.', $runtimeException->getMessage());
        }

        $this->assertFalse($this->repositories->db()->inTransaction());
        $this->assertTrue($this->userExists(userId: $userId));
        $this->assertSame(
            1,
            $this->repositories->db()->selectRow(
                sql: 'SELECT COUNT(*) AS amount FROM auth_group_user WHERE user_id=?',
                parameters: [$userId],
            )?->getInt(column: 'amount'),
        );
    }

    public function testAUserWithSentAndReceivedNotificationsCanBeDeleted(): void
    {
        $senderId = $this->testUsers->create(email: 'user-controller-sender@example.invalid');
        $recipientId = $this->testUsers->create(email: 'user-controller-recipient@example.invalid');
        $sentId = $this->repositories->notifications()->insert(
            authGroupId: 1,
            sentByUserId: $senderId,
            subject: 'Sent',
            message: 'Message',
        );
        $sentRecipientId = $this->repositories->notificationRecipients()->insert(
            notificationId: $sentId,
            authUserId: $recipientId,
            email: 'user-controller-recipient@example.invalid',
        );
        $this->repositories->notificationRecipients()->claim(
            recipientId: $sentRecipientId,
            sentAt: new DateTimeImmutable(),
            email: 'user-controller-recipient@example.invalid',
        );
        $queuedId = $this->repositories->notificationRecipients()->insert(
            notificationId: $sentId,
            authUserId: $recipientId,
            email: 'user-controller-recipient@example.invalid',
        );
        $controller = $this->createController(handler: new RecordingUserDeleteHandler());

        $controller->deleteUser(userId: $senderId);
        $controller->deleteUser(userId: $recipientId);

        $this->assertFalse($this->userExists(userId: $senderId));
        $this->assertFalse($this->userExists(userId: $recipientId));
        $db = $this->repositories->db();
        // The history stays without the user; a mail not sent yet is not sent to a deleted user
        $this->assertNull($db->selectRow(sql: 'SELECT sent_by_user_id FROM auth_user_notifications WHERE id=?', parameters: [$sentId])?->getNullableInt(column: 'sent_by_user_id'));
        $this->assertNull($db->selectRow(sql: 'SELECT user_id FROM auth_user_notification_recipients WHERE id=?', parameters: [$sentRecipientId])?->getNullableInt(column: 'user_id'));
        $this->assertNull($db->selectRow(sql: 'SELECT id FROM auth_user_notification_recipients WHERE id=?', parameters: [$queuedId]));
    }
}
