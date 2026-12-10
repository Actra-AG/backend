<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\db;

/**
 * A recipient of a notification that is not sent yet (`ActraBackend::sendQueuedNotifications()`).
 */
final readonly class QueuedNotification
{
    /** After so many failed mails a recipient is no longer sent; the waits between them: 1, 2, 4 and 8 hours */
    public const int MAX_FAILED_ATTEMPTS = 5;

    public function __construct(
        public int $recipientId,
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $subject,
        public string $message,
    ) {}

    /**
     * The message with the placeholders `[firstName]` and `[lastName]` of the recipient filled in.
     */
    public function personalMessage(): string
    {
        return str_replace(
            search: ['[firstName]', '[lastName]'],
            replace: [$this->firstName, $this->lastName],
            subject: $this->message,
        );
    }
}
