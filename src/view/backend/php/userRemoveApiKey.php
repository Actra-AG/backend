<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\view\backend\php;

use actra\backend\ActraBackend;
use actra\backend\BackendViewContext;
use actra\backend\ConfirmationView;
use actra\backend\i18n\MessageTemplate;
use actra\backend\libs\audit\AuditActionEnum;
use actra\backend\libs\audit\AuditDetailEnum;
use actra\backend\libs\db\DbAuthApiKey;
use actra\backend\libs\db\DbAuthUser;
use actra\yuf\auth\AccessRightCollection;
use actra\yuf\exception\NotFoundException;
use actra\yuf\html\HtmlText;

/**
 * Server-side confirmation page for removing one API key of a user (`userRemoveApiKey-<user ID>-<public ID>.html`;
 * without JavaScript the link opens it; with JavaScript the dialog fetches it and submits its form).
 *
 * @internal
 */
final class userRemoveApiKey extends ConfirmationView
{
    #[\Override]
    protected const int MAX_ALLOWED_PATH_VARS = 2;

    private ?DbAuthUser $dbAuthUser = null;
    private ?DbAuthApiKey $dbAuthApiKey = null;

    public function __construct(BackendViewContext $context)
    {
        parent::__construct(
            context: $context,
            activeHtmlIdList: [
                'users',
                'userList',
            ],
            useNavigator: true,
        );
    }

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
        return HtmlText::fromText(text: $this->backendContext->messages->common->removeApiKeyTitle);
    }

    #[\Override]
    protected function prepareConfirmation(): void
    {
        $this->getDbAuthUser();
    }

    private function getDbAuthUser(): DbAuthUser
    {
        if ($this->dbAuthUser !== null) {
            return $this->dbAuthUser;
        }
        $dbAuthUser = $this->backendContext->requireManageableUser(userId: $this->getRequiredPathVarAsInt(nr: 1));
        $dbAuthApiKey = $this->backendContext->actraBackend->actraBackendSettings->hasApi
            ? $this->backendContext->repositories->apiKeys()->findOfUser(
                userId: $dbAuthUser->id,
                publicId: $this->getRequiredPathVarAsString(nr: 2),
            )
            : null;
        $this->dbAuthApiKey = $dbAuthApiKey ?? throw new NotFoundException();

        return $this->dbAuthUser = $dbAuthUser;
    }

    private function getDbAuthApiKey(): DbAuthApiKey
    {
        $this->getDbAuthUser();

        return $this->dbAuthApiKey ?? throw new NotFoundException();
    }

    #[\Override]
    protected function getQuestion(): string
    {
        return MessageTemplate::fill(
            template: $this->backendContext->messages->common->removeApiKeyConfirm,
            values: ['name' => $this->getDbAuthApiKey()->name],
        );
    }

    #[\Override]
    protected function getConfirmLabel(): string
    {
        return $this->backendContext->messages->common->removeApiKeyTitle;
    }

    #[\Override]
    protected function getCancelLink(): string
    {
        return $this->backendContext->paths->user(id: $this->getDbAuthUser()->id);
    }

    #[\Override]
    protected function confirm(): string
    {
        $dbAuthApiKey = $this->getDbAuthApiKey();
        $this->backendContext->repositories->apiKeys()->delete(dbAuthApiKey: $dbAuthApiKey);
        $this->backendContext->auditLog->log(
            action: AuditActionEnum::API_KEY_REMOVED,
            target: $this->getDbAuthUser(),
            details: [
                AuditDetailEnum::API_KEY_ID->value => $dbAuthApiKey->publicId,
                AuditDetailEnum::API_KEY_NAME->value => $dbAuthApiKey->name,
            ],
        );

        return $this->backendContext->paths->user(id: $this->getDbAuthUser()->id) . '?' . user::PARAM_CHANGED;
    }
}
