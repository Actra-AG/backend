<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Double;

use actra\yuf\clock\SystemClock;
use actra\yuf\mailer\AbstractMail;
use actra\yuf\mailer\AbstractMailer;
use actra\yuf\mailer\FixedServerNameResolver;
use actra\yuf\mailer\MailMimeBody;
use actra\yuf\mailer\MailMimeHeader;
use actra\yuf\mailer\RecordingMailer;

/**
 * The mailer of one simulated request: like in production each request has its own `ActraBackend` and mailer (one
 * backend per mailer), while the mails of all requests of a test are recorded in one `RecordingMailer`.
 */
final class ForwardingMailer extends AbstractMailer
{
    public function __construct(private readonly RecordingMailer $recordingMailer)
    {
        parent::__construct(
            serverAddress: '192.0.2.1',
            clock: new SystemClock(),
            serverNameResolver: new FixedServerNameResolver(),
        );
    }

    #[\Override]
    public function headerHasTo(): bool
    {
        return $this->recordingMailer->headerHasTo();
    }

    #[\Override]
    public function headerHasSubject(): bool
    {
        return $this->recordingMailer->headerHasSubject();
    }

    #[\Override]
    public function headerHasBcc(): bool
    {
        return $this->recordingMailer->headerHasBcc();
    }

    #[\Override]
    public function getMaxLineLength(): int
    {
        return $this->recordingMailer->getMaxLineLength();
    }

    #[\Override]
    public function sendMail(
        AbstractMail $abstractMail,
        MailMimeHeader $mailMimeHeader,
        MailMimeBody $mailMimeBody,
    ): void {
        $this->recordingMailer->sendMail(
            abstractMail: $abstractMail,
            mailMimeHeader: $mailMimeHeader,
            mailMimeBody: $mailMimeBody,
        );
    }
}
