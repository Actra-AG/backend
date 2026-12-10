<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\table;

use actra\backend\BackendViewContext;
use actra\yuf\html\HtmlText;
use actra\yuf\table\column\DefaultColumn;

/**
 * @internal
 */
final class NotificationRecipientTable extends AbstractTable
{
    public function __construct(BackendViewContext $context, int $notificationId)
    {
        $dbQuery = $context->repositories->notificationRecipients()->getDbQuery();
        $context->userScopeGuard->restrictUserQuery(
            dbQuery: $dbQuery,
            userIdColumn: 'auth_user_notification_recipients.user_id',
        );
        $dbQuery->addWherePart(
            wherePart: 'auth_user_notification_recipients.user_notification_id=?',
            parameters: [$notificationId],
        );
        parent::__construct(
            context: $context,
            identifier: 'NotificationRecipientTable-' . $notificationId,
            dbQuery: $dbQuery,
            itemsPerPage: 100,
        );
        $this->addSortTieBreaker(column: 'auth_user_notification_recipients.id', ascending: false);
        $messages = $context->messages;
        $sentDateColumn = $this->createDateColumn(
            identifier: 'sent_at',
            label: HtmlText::fromText(text: $messages->notification->dateLabel),
            withTime: true,
            isSortable: true,
            sortAscendingByDefault: false,
        );
        $sentDateColumn->setEmptyValueText(htmlText: HtmlText::fromText(text: $messages->notification->notSentYet));
        $this->addColumn(
            abstractTableColumn: $sentDateColumn,
            isDefaultSortColumn: true,
        );
        $this->addColumn(
            abstractTableColumn: new DefaultColumn(
                identifier: 'email',
                label: HtmlText::fromText(text: $messages->common->emailLabel),
                isSortable: true,
            ),
        );
        $this->addColumn(
            abstractTableColumn: new DefaultColumn(
                identifier: 'first_name',
                label: HtmlText::fromText(text: $messages->common->firstNameLabel),
                isSortable: true,
            ),
        );
        $this->addColumn(
            abstractTableColumn: new DefaultColumn(
                identifier: 'last_name',
                label: HtmlText::fromText(text: $messages->common->lastNameLabel),
                isSortable: true,
            ),
        );
    }
}
