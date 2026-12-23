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
 * Confirmation page for another API key of a user: name, rights (a subset of the user's) and expiry date. The other
 * keys stay valid. After the redirect, the user page shows the new key once. 404 above
 * `DbAuthApiKeyRepository::MAX_KEYS_PER_USER`.
 *
 * @internal
 */
final class userGenerateApiKey extends ConfirmationView
{
    #[\Override]
    protected const int MAX_ALLOWED_PATH_VARS = 1;

    private ?NewApiKeyFields $fields = null;
    private ?DbAuthUser $dbAuthUser = null;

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
        return HtmlText::fromText(text: $this->backendContext->messages->common->generateApiKeyTitle);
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
        if (
            !$this->backendContext->actraBackend->actraBackendSettings->hasApi
            || !$this->backendContext->actraBackend->actraBackendSettings->apiKeyIpPolicy->allowsApiKey(
                ipWhitelist: $dbAuthUser->ipWhitelist,
            )
            || !new ApiKeyIssuer(context: $this->backendContext)->canAddKey(dbAuthUser: $dbAuthUser)
        ) {
            throw new NotFoundException();
        }

        return $this->dbAuthUser = $dbAuthUser;
    }

    private function getFields(): NewApiKeyFields
    {
        return $this->fields ??= new NewApiKeyFields(context: $this->backendContext, dbAuthUser: $this->getDbAuthUser());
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
        return $this->backendContext->paths->user(id: $this->getDbAuthUser()->id);
    }

    #[\Override]
    protected function confirm(): string
    {
        new ApiKeyIssuer(context: $this->backendContext)->issue(dbAuthUser: $this->getDbAuthUser(), fields: $this->getFields());

        return $this->backendContext->paths->user(id: $this->getDbAuthUser()->id);
    }
}
