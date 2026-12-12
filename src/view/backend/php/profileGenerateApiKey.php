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
use actra\backend\libs\auth\ApiKeyIssuer;
use actra\backend\libs\db\DbAuthUser;
use actra\backend\libs\form\component\NewApiKeyFields;
use actra\yuf\auth\AccessRightCollection;
use actra\yuf\exception\NotFoundException;
use actra\yuf\html\HtmlText;

/**
 * Confirmation page for another own API key: name, rights (a subset of the own) and expiry date. The other keys stay
 * valid. After the redirect, the profile shows the new key once. 404 above
 * `DbAuthApiKeyRepository::MAX_KEYS_PER_USER`.
 *
 * @internal
 */
final class profileGenerateApiKey extends ConfirmationView
{
    private ?NewApiKeyFields $fields = null;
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
        return HtmlText::fromText(text: $this->backendContext->messages->common->generateApiKeyTitle);
    }

    #[\Override]
    protected function prepareConfirmation(): void
    {
        if (
            !$this->backendContext->actraBackend->actraBackendSettings->hasApi
            || !$this->backendContext->actraBackend->actraBackendSettings->apiKeyIpPolicy->allowsApiKey(
                ipWhitelist: $this->getUser()->ipWhitelist,
            )
            || !new ApiKeyIssuer(context: $this->backendContext)->canAddKey(dbAuthUser: $this->getUser())
        ) {
            throw new NotFoundException();
        }
    }

    private function getUser(): DbAuthUser
    {
        return $this->backendContext->getCurrentUser()->dbAuthUser;
    }

    private function getFields(): NewApiKeyFields
    {
        return $this->fields ??= new NewApiKeyFields(context: $this->backendContext, dbAuthUser: $this->getUser());
    }

    #[\Override]
    protected function createFields(): array
    {
        return $this->getFields()->getFields();
    }

    #[\Override]
    protected function validateFields(): bool
    {
        return $this->getFields()->isValid();
    }

    #[\Override]
    protected function getQuestion(): string
    {
        return $this->backendContext->messages->common->generateApiKeyConfirm;
    }

    #[\Override]
    protected function getConfirmLabel(): string
    {
        return $this->backendContext->messages->common->generateApiKeyTitle;
    }

    #[\Override]
    protected function getCancelLink(): string
    {
        return $this->backendContext->paths->profile();
    }

    #[\Override]
    protected function confirm(): string
    {
        new ApiKeyIssuer(context: $this->backendContext)->issue(dbAuthUser: $this->getUser(), fields: $this->getFields());

        return $this->backendContext->paths->profile();
    }
}
