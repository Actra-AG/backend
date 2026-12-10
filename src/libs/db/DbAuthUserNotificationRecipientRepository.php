<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\db;

use actra\yuf\db\DbDateTime;
use actra\yuf\db\DbQuery;
use actra\yuf\db\DbRow;
use actra\yuf\db\FrameworkDb;
use DateTimeImmutable;

final class DbAuthUserNotificationRecipientRepository
{
    public function __construct(private readonly FrameworkDb $db) {}

    public function getDbQuery(): DbQuery
    {
        return DbQuery::createFromSqlQuery(
            query: '
                SELECT auth_user_notification_recipients.id,
                       auth_user_notification_recipients.sent_at,
                       auth_user_notification_recipients.email,
                       COALESCE(auth_users.first_name, \'\') AS first_name,
                       COALESCE(auth_users.last_name, \'\') AS last_name
                FROM auth_user_notification_recipients
                    LEFT JOIN auth_users ON auth_users.id = auth_user_notification_recipients.user_id
            ',
        );
    }

    public function insert(
        int $notificationId,
        int $authUserId,
        string $email,
    ): int {
        $db = $this->db;
        $db->execute(
            sql: '
                INSERT INTO auth_user_notification_recipients
                SET user_notification_id=?,
                    user_id=?,
                    email=?,
                    sent_at=NULL
            ',
            parameters: [
                $notificationId,
                $authUserId,
                $email,
            ],
        );
        return $db->getLastInsertId();
    }

    /**
     * The oldest recipients not sent yet, with the text of their notification, their names and their current email
     * address; without inactive users, recipients whose mail failed too often and those waiting for their next try.
     *
     * @return list<QueuedNotification>
     */
    public function listQueued(int $limit, DateTimeImmutable $now): array
    {
        $queued = [];
        foreach (
            $this->db->selectRows(
                sql: '
                    SELECT auth_user_notification_recipients.id,
                           auth_users.email,
                           auth_users.first_name,
                           auth_users.last_name,
                           auth_user_notifications.subject,
                           auth_user_notifications.message
                    FROM auth_user_notification_recipients
                        INNER JOIN auth_users ON auth_users.id=auth_user_notification_recipients.user_id
                        INNER JOIN auth_user_notifications
                            ON auth_user_notifications.id=auth_user_notification_recipients.user_notification_id
                    WHERE auth_user_notification_recipients.sent_at IS NULL
                      AND auth_user_notification_recipients.failed_attempts<?
                      AND (
                          auth_user_notification_recipients.next_attempt_at IS NULL
                          OR auth_user_notification_recipients.next_attempt_at<=?
                      )
                      AND auth_users.is_active=1
                    ORDER BY auth_user_notification_recipients.id
                    LIMIT ?
                ',
                parameters: [
                    QueuedNotification::MAX_FAILED_ATTEMPTS,
                    DbDateTime::toDateTimeString(dateTime: $now),
                    $limit,
                ],
            ) as $row
        ) {
            $queued[] = new QueuedNotification(
                recipientId: $row->getInt(column: 'id'),
                email: $row->getString(column: 'email'),
                firstName: $row->getString(column: 'first_name'),
                lastName: $row->getString(column: 'last_name'),
                subject: $row->getString(column: 'subject'),
                message: $row->getString(column: 'message'),
            );
        }

        return $queued;
    }

    /**
     * Marks the recipient as sent to the address if no other run took it; `false` if it was taken already.
     */
    public function claim(int $recipientId, DateTimeImmutable $sentAt, string $email): bool
    {
        return $this->db->execute(
            sql: 'UPDATE auth_user_notification_recipients SET sent_at=?, email=? WHERE id=? AND sent_at IS NULL',
            parameters: [DbDateTime::toDateTimeString(dateTime: $sentAt), $email, $recipientId],
        )->rowCount() === 1;
    }

    /**
     * Puts a claimed recipient back into the queue after a failed mail and counts the failure; the next try waits 1,
     * 2, 4, then 8 hours, after `QueuedNotification::MAX_FAILED_ATTEMPTS` failures it is no longer sent.
     */
    public function release(int $recipientId, DateTimeImmutable $now): void
    {
        $this->db->execute(
            sql: '
                UPDATE auth_user_notification_recipients
                SET sent_at=NULL,
                    -- Before the counter: MySQL assigns from left to right
                    next_attempt_at=? + INTERVAL POW(2, LEAST(failed_attempts, 10)) HOUR,
                    failed_attempts=LEAST(failed_attempts+1, 255)
                WHERE id=?
            ',
            parameters: [DbDateTime::toDateTimeString(dateTime: $now), $recipientId],
        );
    }

    /**
     * For a user who is deleted: removes the mails not sent yet and the link to the user from the sent ones (their
     * address stays in the history).
     */
    public function detachUser(int $userId): void
    {
        $this->db->execute(
            sql: 'DELETE FROM auth_user_notification_recipients WHERE user_id=? AND sent_at IS NULL',
            parameters: [$userId],
        );
        $this->db->execute(
            sql: 'UPDATE auth_user_notification_recipients SET user_id=NULL WHERE user_id=?',
            parameters: [$userId],
        );
    }

    /**
     * Deletes the recipients sent before the given time and those never sent of notifications older than that
     * (`ActraBackend::purgeLogs()`); returns how many.
     */
    public function deleteOlderThan(DateTimeImmutable $before): int
    {
        $parameters = [DbDateTime::toDateTimeString(dateTime: $before)];
        $deleted = $this->db->execute(
            sql: 'DELETE FROM auth_user_notification_recipients WHERE sent_at<?',
            parameters: $parameters,
        )->rowCount();
        // Selected first: a DELETE with a join is refused in safe update mode
        $ids = array_map(
            callback: static fn(DbRow $row): int => $row->getInt(column: 'id'),
            array: $this->db->selectRows(
                sql: '
                    SELECT auth_user_notification_recipients.id
                    FROM auth_user_notification_recipients
                        INNER JOIN auth_user_notifications
                            ON auth_user_notifications.id=auth_user_notification_recipients.user_notification_id
                    WHERE auth_user_notification_recipients.sent_at IS NULL
                      AND auth_user_notifications.sent_at<?
                ',
                parameters: $parameters,
            ),
        );
        foreach (array_chunk(array: $ids, length: 500) as $chunk) {
            $deleted += $this->db->execute(
                sql: 'DELETE FROM auth_user_notification_recipients WHERE id IN (' . implode(
                    separator: ',',
                    array: array_fill(start_index: 0, count: count(value: $chunk), value: '?'),
                ) . ')',
                parameters: $chunk,
            )->rowCount();
        }

        return $deleted;
    }
}
