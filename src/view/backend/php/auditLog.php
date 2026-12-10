<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\view\backend\php;

use actra\backend\ActraBackend;
use actra\backend\BackendPaths;
use actra\backend\BackendView;
use actra\backend\BackendViewContext;
use actra\backend\i18n\BackendMessages;
use actra\backend\libs\form\AuditLogSearchForm;
use actra\backend\libs\table\AuditLogTable;
use actra\yuf\auth\AccessRightCollection;
use actra\yuf\html\HtmlDocument;
use actra\yuf\html\HtmlText;
use actra\yuf\layout\NavigationItem;

/**
 * The audit log of security-relevant actions (impersonation, API keys, changes of access, deleted users, failed API
 * logins); a restricted user sees the entries about the users of the scope.
 *
 * @internal
 */
final class auditLog extends BackendView
{
    private const string PAGE_IDENTIFIER = 'AuditLogSearch';

    public function __construct(BackendViewContext $context)
    {
        parent::__construct(
            context: $context,
            activeHtmlIdList: [
                'users',
                'auditLog',
            ],
            useNavigator: true,
        );
    }

    public static function getNavigationItem(BackendPaths $paths, BackendMessages $messages): NavigationItem
    {
        return new NavigationItem(
            navKey: 'auditLog',
            href: $paths->auditLog() . '?reset',
            svgPath: '',
            title: HtmlText::fromText(text: $messages->log->auditNavigationTitle),
            requiredAccessRights: auditLog::getRequiredAccessRights(),
        );
    }

    #[\Override]
    public static function getRequiredAccessRights(): AccessRightCollection
    {
        return AccessRightCollection::createFromStringArray(input: [
            ActraBackend::RIGHT_MANAGE_USERS,
        ]);
    }

    #[\Override]
    protected function getPageTitle(): HtmlText
    {
        return HtmlText::fromText(text: $this->backendContext->messages->log->auditPageTitle);
    }

    #[\Override]
    protected function prepareHtmlDocument(HtmlDocument $htmlDocument): void
    {
        $searchForm = new AuditLogSearchForm(context: $this->backendContext, name: auditLog::PAGE_IDENTIFIER . 'Form');
        $replacements = $htmlDocument->replacements;
        $replacements->addHtml(identifier: 'searchForm', html: $searchForm->render());
        $replacements->addHtml(
            identifier: 'table',
            html: new AuditLogTable(
                context: $this->backendContext,
                identifier: auditLog::PAGE_IDENTIFIER . 'Table',
                searchForm: $searchForm,
            )->render(),
        );
    }
}
