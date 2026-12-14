<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\email;

use actra\backend\BackendViewContext;
use actra\backend\i18n\BackendMessages;
use actra\backend\i18n\MessageTemplate;
use actra\backend\libs\db\DbAuthUser;

/**
 * Tells a user about a change of the access to his account (new API key, changed IP whitelist), whoever made it: a
 * change from a taken-over session or by another user does not go unnoticed. Sent to the stored address, in the
 * language of the user, after the response.
 *
 * @internal
 */
final class EmailSecurityNotice
{
    public static function sendApiKeyCreated(BackendViewContext $context, DbAuthUser $dbAuthUser): void
    {
        $emailMessages = EmailSecurityNotice::messagesOf(context: $context, dbAuthUser: $dbAuthUser)->email;
        EmailSecurityNotice::send(
            context: $context,
            dbAuthUser: $dbAuthUser,
            subject: $emailMessages->apiKeyCreatedSubject,
            intro: MessageTemplate::fill(
                template: $emailMessages->apiKeyCreatedIntro,
                values: EmailSecurityNotice::requestValues(context: $context),
            ),
        );
    }

    /**
     * @param list<string> $ipWhitelist The new IP whitelist
     */
    public static function sendIpWhitelistChanged(
        BackendViewContext $context,
        DbAuthUser $dbAuthUser,
        array $ipWhitelist,
    ): void {
        $emailMessages = EmailSecurityNotice::messagesOf(context: $context, dbAuthUser: $dbAuthUser)->email;
        EmailSecurityNotice::send(
            context: $context,
            dbAuthUser: $dbAuthUser,
            subject: $emailMessages->ipWhitelistChangedSubject,
            // Intro, blank line, label, then one entry of the whitelist per line
            intro: implode(
                separator: PHP_EOL,
                array: [
                    MessageTemplate::fill(
                        template: $emailMessages->ipWhitelistChangedIntro,
                        values: EmailSecurityNotice::requestValues(context: $context),
                    ),
                    '',
                    $emailMessages->ipWhitelistNowReads,
                    ...($ipWhitelist === [] ? [$emailMessages->ipWhitelistEmpty] : $ipWhitelist),
                ],
            ),
        );
    }

    private static function send(
        BackendViewContext $context,
        DbAuthUser $dbAuthUser,
        string $subject,
        string $intro,
    ): void {
        $messages = EmailSecurityNotice::messagesOf(context: $context, dbAuthUser: $dbAuthUser);
        $emailMessages = $messages->email;
        $context->mailer->sendTextMailAfterResponse(
            recipient: $dbAuthUser->email,
            subject: $subject,
            textBody: implode(
                separator: PHP_EOL,
                array: [
                    $emailMessages->greeting,
                    '',
                    $intro,
                    '',
                    $emailMessages->securityNoticeContact,
                    '',
                    $messages->common->closingGreeting,
                    '',
                    $context->mailer->mailerSettings->createSignature(emailMessages: $emailMessages),
                ],
            ),
        );
    }

    /**
     * @return array{host: string, ip: string}
     */
    private static function requestValues(BackendViewContext $context): array
    {
        $httpRequest = $context->viewContext->httpRequest;

        return ['host' => $httpRequest->getHost(), 'ip' => $httpRequest->getRemoteAddress()];
    }

    private static function messagesOf(BackendViewContext $context, DbAuthUser $dbAuthUser): BackendMessages
    {
        $actraBackend = $context->actraBackend;

        return $actraBackend->getMessages(
            languageCode: $dbAuthUser->languageCode ?? $actraBackend->languages->getFirstLanguage()->code,
        );
    }
}
