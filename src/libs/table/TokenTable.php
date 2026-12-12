<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\table;

use actra\backend\BackendViewContext;
use actra\backend\libs\form\TokenSearchForm;
use actra\backend\settings\AuthTokenTypeEnum;
use actra\yuf\common\SearchQueryBuilder;
use actra\yuf\html\HtmlEncoder;
use actra\yuf\html\HtmlText;
use actra\yuf\table\column\CallbackColumn;
use actra\yuf\table\TableItem;

/**
 * @internal
 */
final class TokenTable extends AbstractTable
{
    public function __construct(
        BackendViewContext $context,
        string $identifier,
        ?int $filterUserId,
        TokenSearchForm $tokenSearchForm,
    ) {
        $dbQuery = $context->repositories->tokens()->getDbQuery();
        $context->userScopeGuard->restrictUserQuery(dbQuery: $dbQuery, userIdColumn: 'auth_tokens.user_id');
        if ($filterUserId !== null) {
            $dbQuery->addWherePart(
                wherePart: 'auth_tokens.user_id=?',
                parameters: [
                    $filterUserId,
                ],
            );
        }
        $authTokenTypeEnum = $tokenSearchForm->authTokenTypeEnum;
        if ($authTokenTypeEnum !== null) {
            $dbQuery->addWherePart(
                wherePart: 'auth_tokens.type=?',
                parameters: [
                    $authTokenTypeEnum->value,
                ],
            );
        }
        $searchQuery = $tokenSearchForm->searchQuery;
        if ($searchQuery !== '') {
            $booleanQuery = SearchQueryBuilder::createBooleanQuery(
                spaceSeparatedFieldNames: 'auth_users.first_name auth_users.last_name auth_tokens.created_client '
                    . 'auth_tokens.claimed_client',
                queryText: $searchQuery,
            );
            $dbQuery->addWherePart(
                wherePart: $booleanQuery->query,
                parameters: $booleanQuery->params,
            );
        }
        parent::__construct(
            context: $context,
            identifier: $identifier,
            dbQuery: $dbQuery,
            itemsPerPage: 100,
        );
        $this->addSortTieBreaker(column: 'auth_tokens.id', ascending: false);
        $messages = $context->messages;
        $registeredColumn = $this->createDateColumn(
            identifier: 'created_at',
            label: HtmlText::fromText(text: $messages->log->tokenCreatedDateColumn),
            withTime: true,
            isSortable: true,
            sortAscendingByDefault: false,
        );
        $this->addColumn(abstractTableColumn: $registeredColumn, isDefaultSortColumn: true);
        $this->addColumn(
            abstractTableColumn: new CallbackColumn(
                identifier: 'created_client',
                label: HtmlText::fromText(text: $messages->log->tokenCreatedClientColumn),
                callbackFunction: static fn(TableItem $tableItem): string => TokenTable::renderClient(
                    clientJson: $tableItem->getRow()->getNullableString(column: 'created_client'),
                ),
                isSortable: true,
            ),
        );
        $this->addColumn(
            abstractTableColumn: new CallbackColumn(
                identifier: 'type',
                label: HtmlText::fromText(text: $messages->log->typeLabel),
                callbackFunction: static fn(TableItem $tableItem): string => HtmlEncoder::encode(
                    value: $tableItem->getRow()->getEnum(
                        column: 'type',
                        enumClass: AuthTokenTypeEnum::class,
                    )->render(messages: $messages->log),
                ),
                isSortable: true,
            ),
        );
        $claimedColumn = $this->createDateColumn(
            identifier: 'claimed_at',
            label: HtmlText::fromText(text: $messages->log->tokenClaimedDateColumn),
            withTime: true,
            isSortable: true,
        );
        $this->addColumn(abstractTableColumn: $claimedColumn);
        $this->addColumn(
            abstractTableColumn: new CallbackColumn(
                identifier: 'claimed_client',
                label: HtmlText::fromText(text: $messages->log->tokenClaimedClientColumn),
                callbackFunction: static fn(TableItem $tableItem): string => TokenTable::renderClient(
                    clientJson: $tableItem->getRow()->getNullableString(column: 'claimed_client'),
                ),
                isSortable: true,
            ),
        );
    }

    /**
     * Lists the JSON client data as "key: value" lines (HTML, every value encoded). Client data that is no JSON object
     * (e.g. plain text written by old versions) is shown encoded as stored.
     */
    public static function renderClient(?string $clientJson): string
    {
        if ($clientJson === null || $clientJson === '') {
            return '';
        }
        $client = json_decode(json: $clientJson);
        if (!is_object(value: $client)) {
            return HtmlEncoder::encode(value: $clientJson);
        }
        $list = [];
        foreach (get_object_vars(object: $client) as $key => $value) {
            // Client data is sent by the browser: always encode it
            $list[] = HtmlEncoder::encode(
                value: $key . ': ' . (is_scalar(value: $value) ? (string) $value : json_encode(value: $value)),
            );
        }

        return implode(separator: '<br>', array: $list);
    }
}
