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
use actra\yuf\auth\AccessRightCollection;
use actra\yuf\exception\NotFoundException;
use actra\yuf\html\HtmlText;

/**
 * Server-side confirmation page for removing one of the own API keys (`profileRemoveApiKey-<public ID>.html`; without
 * JavaScript the link opens it; with JavaScript the dialog fetches it and submits its form).
 *
 * @internal
 */
final class profileRemoveApiKey extends ConfirmationView
{
    #[\Override]
    protected const int MAX_ALLOWED_PATH_VARS = 1;

    private ?DbAuthApiKey $dbAuthApiKey = null;

    public function __construct(BackendViewContext $context)
    {
        parent::__construct(
            context: $context,
            activeHtmlIdList: [
                'profile',
            ],
            useNavigator: true,
        );
    }

    #[\Override]
    protected static function getRequiredAccessRights(): AccessRightCollection
    {
        return AccessRightCollection::createFromStringArray(input: [
            ActraBackend::RIGHT_BACKEND_ACCESS,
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
        $this->getDbAuthApiKey();
    }

    private function getDbAuthApiKey(): DbAuthApiKey
    {
        if ($this->dbAuthApiKey !== null) {
            return $this->dbAuthApiKey;
        }
        $dbAuthApiKey = $this->backendContext->actraBackend->actraBackendSettings->hasApi
            ? $this->backendContext->repositories->apiKeys()->findOfUser(
                userId: $this->backendContext->getCurrentUser()->dbAuthUser->id,
                publicId: $this->getRequiredPathVarAsString(nr: 1),
            )
            : null;

        return $this->dbAuthApiKey = $dbAuthApiKey ?? throw new NotFoundException();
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
        return $this->backendContext->paths->profile();
    }

    #[\Override]
    protected function confirm(): string
    {
        $dbAuthApiKey = $this->getDbAuthApiKey();
        $this->backendContext->repositories->apiKeys()->delete(dbAuthApiKey: $dbAuthApiKey);
        $this->backendContext->auditLog->log(
            action: AuditActionEnum::API_KEY_REMOVED,
            target: $this->backendContext->getCurrentUser()->dbAuthUser,
            details: [
                AuditDetailEnum::API_KEY_ID->value => $dbAuthApiKey->publicId,
                AuditDetailEnum::API_KEY_NAME->value => $dbAuthApiKey->name,
            ],
        );

        return $this->backendContext->paths->profile() . '?' . profile::PARAM_CHANGED;
    }
}
