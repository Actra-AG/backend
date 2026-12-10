<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\libs\db;

use actra\backend\libs\db\BackendRepositories;
use actra\backend\tests\Double\TestDatabase;
use actra\backend\tests\Double\TestUsers;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The counter of wrong passwords (`auth_users.wrong_login_attempts`, tinyint) stops at 255: one attempt after every
 * lock-out never makes the update fail, so the right password keeps working after the lock-out.
 */
final class WrongPasswordAttemptsTest extends TestCase
{
    public function testTheCounterStopsAtItsMaximum(): void
    {
        $db = TestDatabase::connect();
        $userId = new TestUsers(db: $db)->create(
            email: 'wrong-attempts-' . bin2hex(string: random_bytes(length: 4)) . '@example.com',
            wrongLoginAttempts: 255,
        );
        $db->execute(
            sql: 'UPDATE auth_users SET last_wrong_login_attempt=NOW() - INTERVAL 1 HOUR WHERE id=?',
            parameters: [$userId],
        );
        $now = new DateTimeImmutable();

        $registered = BackendRepositories::fromDb(db: $db)->users()->registerWrongPasswordAttempt(
            id: $userId,
            maxAllowedWrongPasswordAttempts: 5,
            lockedBefore: $now->modify(modifier: '-15 minutes'),
            attemptTime: $now,
        );

        $this->assertTrue($registered);
        $this->assertSame(255, $db->selectRow(
            sql: 'SELECT wrong_login_attempts FROM auth_users WHERE id=?',
            parameters: [$userId],
        )?->getInt(column: 'wrong_login_attempts'));
    }
}
