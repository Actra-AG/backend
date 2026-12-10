<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\libs\db;

use actra\backend\settings\LogRetention;
use actra\backend\tests\Double\ActraBackendTestInstance;
use actra\backend\tests\Double\TestDatabase;
use actra\backend\tests\Double\TestUsers;
use actra\yuf\clock\FixedClock;
use actra\yuf\db\FrameworkDb;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * `ActraBackend::purgeLogs()` deletes the log entries older than their retention and keeps the newer ones and the
 * sessions still in use.
 */
final class PurgeLogsTest extends TestCase
{
    private const string NOW = '2030-06-01 12:00:00';
    private FrameworkDb $db;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = TestDatabase::connect();
    }

    public function testEntriesOlderThanTheirRetentionAreDeleted(): void
    {
        $userId = new TestUsers(db: $this->db)->create(email: 'purge-' . bin2hex(string: random_bytes(length: 4)) . '@example.com');
        $old = '2030-02-01 12:00:00'; // 120 days before NOW
        $recent = '2030-05-01 12:00:00'; // 31 days before NOW
        foreach ([$old, $recent] as $date) {
            $this->db->execute(
                sql: "INSERT INTO auth_logins SET user_id=?, created_at=?, php_session_id='', ip_address='192.0.2.1', email='purge@example.com', result=1",
                parameters: [$userId, $date],
            );
            $this->db->execute(
                sql: "INSERT INTO auth_tokens SET user_id=?, created_at=?, created_client='{}', type='login', token_hash=?",
                parameters: [$userId, $date, hash(algo: 'sha256', data: random_bytes(length: 16))],
            );
            $this->db->execute(
                sql: "INSERT INTO sent_emails SET sent_at=?, from_email='a@example.com', to_emails='purge@example.com', cc_emails='', bcc_emails='', subject='Purge'",
                parameters: [$date],
            );
            $this->db->execute(
                sql: "INSERT INTO auth_audit_log SET created_at=?, action='user_changed', target_user_id=?, ip_address='192.0.2.1', details='{}'",
                parameters: [$date === $old ? '2029-05-01 12:00:00' : $date, $userId],
            );
        }
        // An old notification: one recipient sent long ago, one never sent; a recent one sent recently
        $this->db->execute(sql: "INSERT INTO auth_user_notifications SET group_id=1, sent_by_user_id=?, sent_at=?, subject='Old', message=''", parameters: [$userId, $old]);
        $oldNotificationId = $this->db->getLastInsertId();
        $this->db->execute(sql: "INSERT INTO auth_user_notification_recipients SET user_notification_id=?, user_id=?, sent_at=?, email=''", parameters: [$oldNotificationId, $userId, $old]);
        $this->db->execute(sql: "INSERT INTO auth_user_notification_recipients SET user_notification_id=?, user_id=?, sent_at=NULL, email=''", parameters: [$oldNotificationId, $userId]);
        $this->db->execute(sql: "INSERT INTO auth_user_notification_recipients SET user_notification_id=?, user_id=?, sent_at=?, email=''", parameters: [$oldNotificationId, $userId, $recent]);
        // An old parent session with a recent impersonation session, and an old pair
        $usedParent = $this->insertSession(userId: $userId, parentId: null, lastActionAt: $old);
        $this->insertSession(userId: $userId, parentId: $usedParent, lastActionAt: $recent);
        $oldParent = $this->insertSession(userId: $userId, parentId: null, lastActionAt: $old);
        $this->insertSession(userId: $userId, parentId: $oldParent, lastActionAt: $old);

        $deleted = ActraBackendTestInstance::create(
            dbSettings: TestDatabase::settings(),
            logRetention: new LogRetention(),
        )->purgeLogs(clock: new FixedClock(now: new DateTimeImmutable(datetime: PurgeLogsTest::NOW)));

        $this->assertSame(1, $this->countRows(sql: 'SELECT COUNT(*) AS n FROM auth_logins WHERE user_id=?', userId: $userId));
        $this->assertSame(1, $this->countRows(sql: 'SELECT COUNT(*) AS n FROM auth_tokens WHERE user_id=?', userId: $userId));
        $this->assertSame(1, $this->countRows(sql: 'SELECT COUNT(*) AS n FROM auth_audit_log WHERE target_user_id=?', userId: $userId));
        $this->assertSame(2, $this->countRows(sql: 'SELECT COUNT(*) AS n FROM auth_sessions WHERE user_id=?', userId: $userId));
        $this->assertSame(1, $this->countRows(sql: 'SELECT COUNT(*) AS n FROM auth_user_notification_recipients WHERE user_id=?', userId: $userId));
        $this->assertSame(0, $this->countRows(sql: 'SELECT COUNT(*) AS n FROM auth_sessions WHERE id=? OR parent_id=?', userId: $oldParent, secondId: $oldParent));
        $this->assertGreaterThanOrEqual(1, $deleted['sent_emails']);
        $this->assertGreaterThanOrEqual(2, $deleted['auth_sessions']);
    }

    public function testTheRetentionMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LogRetention(loginDays: 0);
    }

    private function insertSession(int $userId, ?int $parentId, string $lastActionAt): int
    {
        $this->db->execute(
            sql: "INSERT INTO auth_sessions SET parent_id=?, user_id=?, last_action_at=?, php_session_id='', ip_address='192.0.2.1'",
            parameters: [$parentId, $userId, $lastActionAt],
        );

        return $this->db->getLastInsertId();
    }

    private function countRows(string $sql, int $userId, ?int $secondId = null): int
    {
        return $this->db->selectRow(sql: $sql, parameters: $secondId === null ? [$userId] : [$userId, $secondId])
            ?->getInt(column: 'n') ?? -1;
    }
}
