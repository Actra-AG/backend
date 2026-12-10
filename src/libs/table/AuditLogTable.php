<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\table;

use actra\backend\BackendViewContext;
use actra\backend\i18n\LogMessages;
use actra\backend\i18n\MessageTemplate;
use actra\backend\libs\audit\ApiAuthFailureEnum;
use actra\backend\libs\audit\AuditActionEnum;
use actra\backend\libs\audit\AuditDetailEnum;
use actra\backend\libs\form\AuditLogSearchForm;
use actra\yuf\common\SearchQueryBuilder;
use actra\yuf\html\HtmlText;
use actra\yuf\table\column\CallbackColumn;
use actra\yuf\table\column\DefaultColumn;
use actra\yuf\table\TableItem;

/**
 * @internal
 */
final class AuditLogTable extends AbstractTable
{
    /** Instead of the name and address of an actor outside the scope of a restricted user */
    public const string HIDDEN = '–';

    public function __construct(BackendViewContext $context, string $identifier, AuditLogSearchForm $searchForm)
    {
        $dbQuery = $context->repositories->auditLog()->getDbQuery();
        // A restricted user sees only the entries about the users of the scope, no entries without user
        $context->userScopeGuard->restrictUserQuery(dbQuery: $dbQuery, userIdColumn: 'auth_audit_log.target_user_id');
        $action = $searchForm->action;
        if ($action !== null) {
            $dbQuery->addWherePart(wherePart: 'auth_audit_log.action=?', parameters: [$action->value]);
        }
        $searchQuery = $searchForm->searchQuery;
        if ($searchQuery !== '') {
            $booleanQuery = SearchQueryBuilder::createBooleanQuery(
                // A restricted user cannot search for actors or addresses it may not see
                spaceSeparatedFieldNames: $context->userScopeGuard->isRestricted()
                    ? 'auth_audit_log.target_name auth_audit_log.details'
                    : 'auth_audit_log.actor_name auth_audit_log.impersonator_name auth_audit_log.target_name '
                        . 'auth_audit_log.ip_address auth_audit_log.details',
                queryText: $searchQuery,
            );
            $dbQuery->addWherePart(wherePart: $booleanQuery->query, parameters: $booleanQuery->params);
        }
        parent::__construct(context: $context, identifier: $identifier, dbQuery: $dbQuery, itemsPerPage: 100);
        $this->addSortTieBreaker(column: 'auth_audit_log.id', ascending: false);
        $log = $context->messages->log;
        $userScopeGuard = $context->userScopeGuard;
        // A restricted user sees actors outside the scope (e.g. a platform administrator) without name and address
        /** @var array<int, bool> $visibleByUserId */
        $visibleByUserId = [];
        $isVisible = static function (?int $userId) use ($userScopeGuard, &$visibleByUserId): bool {
            if ($userId === null || !$userScopeGuard->isRestricted()) {
                return true;
            }

            return $visibleByUserId[$userId] ??= $userScopeGuard->containsUser(userId: $userId);
        };
        $this->addColumn(
            abstractTableColumn: $this->createDateColumn(
                identifier: 'created_at',
                label: HtmlText::fromText(text: $log->auditDateColumn),
                withTime: true,
                isSortable: true,
                sortAscendingByDefault: false,
            ),
            isDefaultSortColumn: true,
        );
        $this->addColumn(
            abstractTableColumn: new CallbackColumn(
                identifier: 'action',
                label: HtmlText::fromText(text: $log->auditActionColumn),
                callbackFunction: static fn(TableItem $tableItem): string => HtmlText::fromText(
                    text: $tableItem->getRow()->getEnum(column: 'action', enumClass: AuditActionEnum::class)->label(
                        messages: $log,
                    ),
                )->render(),
            ),
        );
        $this->addColumn(
            abstractTableColumn: new CallbackColumn(
                identifier: 'actor_name',
                label: HtmlText::fromText(text: $log->auditActorColumn),
                callbackFunction: static function (TableItem $tableItem) use ($log, $isVisible): string {
                    $row = $tableItem->getRow();
                    $actorName = $isVisible($row->getNullableInt(column: 'actor_user_id'))
                        ? $row->getString(column: 'actor_name')
                        : AuditLogTable::HIDDEN;
                    $impersonatorName = $row->getString(column: 'impersonator_name');
                    if ($impersonatorName !== '' && !$isVisible($row->getNullableInt(column: 'impersonator_user_id'))) {
                        $impersonatorName = AuditLogTable::HIDDEN;
                    }

                    return HtmlText::fromText(text: $impersonatorName === ''
                        ? $actorName
                        : $actorName . ' (' . MessageTemplate::fill(
                            template: $log->auditImpersonatedBy,
                            values: ['name' => $impersonatorName],
                        ) . ')')->render();
                },
            ),
        );
        $this->addColumn(
            abstractTableColumn: new DefaultColumn(
                identifier: 'target_name',
                label: HtmlText::fromText(text: $log->auditTargetColumn),
                isSortable: true,
            ),
        );
        $this->addColumn(
            abstractTableColumn: new CallbackColumn(
                identifier: 'ip_address',
                label: HtmlText::fromText(text: $log->auditIpAddressColumn),
                // The address is that of the impersonating user if there is one
                callbackFunction: static fn(TableItem $tableItem): string => HtmlText::fromText(
                    text: $isVisible($tableItem->getRow()->getNullableInt(column: 'actor_user_id'))
                        && $isVisible($tableItem->getRow()->getNullableInt(column: 'impersonator_user_id'))
                        ? $tableItem->getRow()->getString(column: 'ip_address')
                        : AuditLogTable::HIDDEN,
                )->render(),
                isSortable: true,
            ),
        );
        $this->addColumn(
            abstractTableColumn: new CallbackColumn(
                identifier: 'details',
                label: HtmlText::fromText(text: $log->auditDetailsColumn),
                callbackFunction: static fn(TableItem $tableItem): string => AuditLogTable::renderDetails(
                    json: $tableItem->getRow()->getString(column: 'details'),
                    messages: $log,
                ),
            ),
        );
    }

    /**
     * The details as "Label: value" lines, escaped; unknown keys (of a later version) are skipped.
     */
    public static function renderDetails(string $json, LogMessages $messages): string
    {
        $details = json_decode(json: $json, associative: true);
        if (!is_array(value: $details)) {
            return '';
        }
        $lines = [];
        foreach ($details as $key => $value) {
            $detail = AuditDetailEnum::tryFrom((string) $key);
            if ($detail === null || !is_string(value: $value)) {
                continue;
            }
            $text = match ($detail) {
                AuditDetailEnum::ACTIVE => $value === '1' ? $messages->auditYes : $messages->auditNo,
                AuditDetailEnum::REASON => ApiAuthFailureEnum::tryFrom($value)?->label(messages: $messages) ?? $value,
                default => $value,
            };
            $lines[] = HtmlText::fromText(text: $detail->label(messages: $messages) . ': ' . $text)->render();
        }

        return implode(separator: '<br>', array: $lines);
    }
}
