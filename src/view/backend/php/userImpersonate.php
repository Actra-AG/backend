<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\view\backend\php;

use actra\backend\ActraBackend;
use actra\backend\BackendView;
use actra\backend\libs\audit\AuditActionEnum;
use actra\backend\libs\auth\MyAuthUser;
use actra\yuf\auth\AccessRightCollection;
use actra\yuf\core\HttpResponse;
use actra\yuf\exception\NotFoundException;
use actra\yuf\html\HtmlDocument;
use actra\yuf\html\HtmlText;

/**
 * Starts the impersonation of a user with one click on the link of the user page; the link carries the token of its
 * path (`BackendView::createCsrfLink()`), without it the page answers 404.
 *
 * @internal
 */
final class userImpersonate extends BackendView
{
    #[\Override]
    protected const int MAX_ALLOWED_PATH_VARS = 1;

    #[\Override]
    protected static function getRequiredAccessRights(): AccessRightCollection
    {
        return AccessRightCollection::createFromStringArray(input: [
            ActraBackend::RIGHT_MANAGE_USERS,
        ]);
    }

    #[\Override]
    protected function getPageTitle(): HtmlText
    {
        return HtmlText::fromText(text: $this->backendContext->messages->user->impersonateButton);
    }

    #[\Override]
    protected function prepareHtmlDocument(HtmlDocument $htmlDocument): void
    {
        $context = $this->backendContext;
        $dbAuthUser = $context->requireManageableUser(userId: $this->getRequiredPathVarAsInt(nr: 1));
        if (
            !$this->hasValidCsrfLinkToken(path: $context->paths->userImpersonate(id: $dbAuthUser->id))
            || !$context->getCurrentUser()->canImpersonateUser(dbAuthUser: $dbAuthUser)
        ) {
            throw new NotFoundException();
        }
        $authSession = $context->authSession;
        $ownSessionId = $authSession->getAuthSessionId();
        // The page of the impersonated user (with its own user scope), before the session changes
        $targetUri = new MyAuthUser(
            dbAuthUser: $dbAuthUser,
            parentSessionId: $ownSessionId,
            repositories: $context->repositories,
            clientData: $context->clientData,
        )->getFirstPage(context: $context);
        $context->auditLog->log(action: AuditActionEnum::IMPERSONATION_STARTED, target: $dbAuthUser);
        $authSession->logIn(
            authSessionId: $context->repositories->sessions()->insert(
                parentId: $ownSessionId,
                userId: $dbAuthUser->id,
                clientData: $context->clientData,
            ),
        );
        HttpResponse::redirectAndExit(
            relativeOrAbsoluteUri: $targetUri,
            httpRequest: $this->context->httpRequest,
            responseSender: $this->context->responseSender,
        );
    }
}
