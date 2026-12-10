<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\settings;

use InvalidArgumentException;

/**
 * How many days `ActraBackend::purgeLogs()` keeps the entries of each log (IP addresses, user agents, entered email
 * addresses). Sessions are kept from their last action, so open sessions stay.
 */
final readonly class LogRetention
{
    /**
     * @param int $loginDays Login attempts (`auth_logins`, page `visits`)
     * @param int $tokenDays Login codes and password reset links (`auth_tokens`, page `tokens`)
     * @param int $sessionDays Sessions without action for that long (`auth_sessions`)
     * @param int $sentEmailDays Sent emails (`sent_emails`, page `sentEmails`)
     * @param int $notificationRecipientDays Recipients of notifications (`auth_user_notification_recipients`), also
     *     those never sent
     * @param int $auditLogDays Audit log (`auth_audit_log`, page `auditLog`)
     *
     * @throws InvalidArgumentException if a value is not positive
     */
    public function __construct(
        public int $loginDays = 90,
        public int $tokenDays = 90,
        public int $sessionDays = 90,
        public int $sentEmailDays = 90,
        public int $auditLogDays = 365,
        public int $notificationRecipientDays = 90,
    ) {
        if (min($loginDays, $tokenDays, $sessionDays, $sentEmailDays, $auditLogDays, $notificationRecipientDays) < 1) {
            throw new InvalidArgumentException(message: 'The log retention needs positive values.');
        }
    }
}
