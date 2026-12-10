<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\libs\db;

use actra\backend\libs\db\BackendRepositories;
use actra\backend\libs\db\QueuedNotification;
use actra\backend\tests\Double\TestDatabase;
use actra\backend\tests\Double\TestUsers;
use actra\yuf\db\FrameworkDb;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The queue of notification recipients: a recipient is sent once, by the run that claims it, and goes back into the
 * queue when sending fails.
 */
final class NotificationQueueTest extends TestCase
{
    private FrameworkDb $db;
    private BackendRepositories $repositories;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = TestDatabase::connect();
        $this->repositories = BackendRepositories::fromDb(db: $this->db);
    }

    public function testAQueuedRecipientIsClaimedOnceAndCanBeReleased(): void
    {
        $email = 'queue-' . bin2hex(string: random_bytes(length: 4)) . '@example.com';
        $userId = new TestUsers(db: $this->db)->create(email: $email);
        $notificationId = $this->repositories->notifications()->insert(
            authGroupId: 1,
            sentByUserId: $userId,
            subject: 'Queue',
            message: 'Hello [firstName] [lastName]',
        );
        $recipientId = $this->repositories->notificationRecipients()->insert(
            notificationId: $notificationId,
            authUserId: $userId,
            email: $email,
        );
        $recipients = $this->repositories->notificationRecipients();
        $queued = array_values(array_filter(
            array: $recipients->listQueued(limit: 10000, now: new DateTimeImmutable()),
            callback: static fn(QueuedNotification $item): bool => $item->recipientId === $recipientId,
        ));
        $this->assertCount(1, $queued);
        $this->assertStringStartsWith('Hello ', $queued[0]->personalMessage());
        $this->assertStringNotContainsString('[firstName]', $queued[0]->personalMessage());

        $now = new DateTimeImmutable();
        $this->assertTrue($recipients->claim(recipientId: $recipientId, sentAt: $now, email: $email));
        $this->assertFalse($recipients->claim(recipientId: $recipientId, sentAt: $now, email: $email));
        $recipients->release(recipientId: $recipientId, now: $now);
        $this->assertTrue($recipients->claim(recipientId: $recipientId, sentAt: $now, email: $email));
    }

    public function testARecipientWhoseMailFailsTooOftenOrWhoIsInactiveIsNotSent(): void
    {
        $failingId = $this->queue(email: 'queue-failing-' . bin2hex(string: random_bytes(length: 4)) . '@example.com', isActive: true);
        $inactiveId = $this->queue(email: 'queue-inactive-' . bin2hex(string: random_bytes(length: 4)) . '@example.com', isActive: false);
        $recipients = $this->repositories->notificationRecipients();
        $now = new DateTimeImmutable();
        for ($i = 0; $i < QueuedNotification::MAX_FAILED_ATTEMPTS; $i++) {
            $this->assertContains($failingId, $this->queuedIds(now: $now));
            $recipients->claim(recipientId: $failingId, sentAt: $now, email: 'x@example.com');
            $recipients->release(recipientId: $failingId, now: $now);
            // It waits 1, 2, 4, 8 hours before the next try
            $this->assertNotContains($failingId, $this->queuedIds(now: $now->modify(modifier: '+' . (2 ** $i) . ' hours -1 minute')));
            $now = $now->modify(modifier: '+' . (2 ** $i) . ' hours');
        }

        $this->assertNotContains($failingId, $this->queuedIds(now: $now->modify(modifier: '+1 year')));
        $this->assertNotContains($inactiveId, $this->queuedIds(now: $now));
    }

    private function queue(string $email, bool $isActive): int
    {
        $userId = new TestUsers(db: $this->db)->create(email: $email, isActive: $isActive);
        $notificationId = $this->repositories->notifications()->insert(
            authGroupId: 1,
            sentByUserId: $userId,
            subject: 'Queue',
            message: 'Message',
        );

        return $this->repositories->notificationRecipients()->insert(
            notificationId: $notificationId,
            authUserId: $userId,
            email: $email,
        );
    }

    /**
     * @return list<int>
     */
    private function queuedIds(DateTimeImmutable $now): array
    {
        return array_map(
            callback: static fn(QueuedNotification $item): int => $item->recipientId,
            array: $this->repositories->notificationRecipients()->listQueued(limit: 100000, now: $now),
        );
    }
}
