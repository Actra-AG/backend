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
use actra\backend\libs\audit\AuditActionEnum;
use actra\backend\libs\audit\AuditDetailEnum;
use actra\backend\libs\auth\GeneratedApiKeyFlash;
use actra\backend\libs\db\DbAuthUser;
use actra\backend\libs\email\EmailSecurityNotice;
use actra\backend\libs\form\component\ApiKeyExpiryField;
use actra\yuf\auth\AccessRightCollection;
use actra\yuf\exception\NotFoundException;
use actra\yuf\html\HtmlText;

/**
 * Server-side confirmation page for generating (or replacing) the API key of a user (without JavaScript the link opens
 * it; with JavaScript the dialog fetches it and submits its form). After the redirect, the target page shows the new
 * key once.
 *
 * @internal
 */
final class userGenerateApiKey extends ConfirmationView
{
    protected const int MAX_ALLOWED_PATH_VARS = 1;

    private ?ApiKeyExpiryField $expiryField = null;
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
        ) {
            throw new NotFoundException();
        }

        return $this->dbAuthUser = $dbAuthUser;
    }

    private function getExpiryField(): ApiKeyExpiryField
    {
        return $this->expiryField ??= new ApiKeyExpiryField(context: $this->backendContext);
    }

    #[\Override]
    protected function createFields(): array
    {
        return [$this->getExpiryField()->field];
    }

    #[\Override]
    protected function validateFields(): bool
    {
        return $this->getExpiryField()->isValid();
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
        $userId = $this->getDbAuthUser()->id;
        GeneratedApiKeyFlash::store(
            session: $this->backendContext->session,
            userId: $userId,
            apiKey: $this->backendContext->repositories->apiKeys()->createForUserId(
                userId: $userId,
                expiresAt: $this->getExpiryField()->getExpiresAt(),
            ),
        );
        EmailSecurityNotice::sendApiKeyCreated(context: $this->backendContext, dbAuthUser: $this->getDbAuthUser());
        $expiresAt = $this->getExpiryField()->getExpiresAt();
        $this->backendContext->auditLog->log(
            action: AuditActionEnum::API_KEY_CREATED,
            target: $this->getDbAuthUser(),
            details: $expiresAt === null ? [] : [
                AuditDetailEnum::VALID_UNTIL->value => $expiresAt->modify(modifier: '-1 day')->format(format: 'Y-m-d'),
            ],
        );

        return $this->backendContext->paths->user(id: $userId);
    }
}
