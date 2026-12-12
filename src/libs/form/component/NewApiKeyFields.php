<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\form\component;

use actra\backend\BackendViewContext;
use actra\backend\libs\db\DbAuthApiKeyRepository;
use actra\backend\libs\db\DbAuthUser;
use actra\yuf\form\component\field\CheckboxOptionsField;
use actra\yuf\form\component\field\TextField;
use actra\yuf\form\component\FormField;
use actra\yuf\form\FormOptions;
use actra\yuf\html\HtmlText;
use DateTimeImmutable;

/**
 * The fields of a new API key on its confirmation page: a name, the rights of the key (only rights of its user, none
 * ticked, at least one) and the "valid until" date (`ApiKeyExpiryField`).
 *
 * @internal
 */
final readonly class NewApiKeyFields
{
    public TextField $nameField;
    public CheckboxOptionsField $rightsField;
    private ApiKeyExpiryField $expiryField;

    public function __construct(private BackendViewContext $context, private DbAuthUser $dbAuthUser)
    {
        $common = $context->messages->common;
        $this->nameField = new TextField(
            name: 'apiKeyName',
            label: HtmlText::fromText(text: $common->apiKeyNameLabel),
            requiredError: HtmlText::fromText(text: $common->apiKeyNameRequired),
            maxLength: DbAuthApiKeyRepository::NAME_MAX_LENGTH,
        );
        $formOptions = new FormOptions();
        foreach ($context->repositories->rights()->selectTitles() as $rightName => $title) {
            if ($dbAuthUser->accessRightCollection->hasAccessRight(accessRight: $rightName)) {
                $formOptions->addItem(key: $rightName, htmlText: HtmlText::fromText(text: $title));
            }
        }
        $this->rightsField = new CheckboxOptionsField(
            name: 'apiKeyRights',
            label: HtmlText::fromText(text: $common->apiKeyRightsLabel),
            formOptions: $formOptions,
            initialValues: [],
            requiredError: HtmlText::fromText(text: $common->apiKeyRightsRequired),
        );
        $this->expiryField = new ApiKeyExpiryField(context: $context);
    }

    /**
     * @return list<FormField>
     */
    public function getFields(): array
    {
        return [$this->nameField, $this->rightsField, $this->expiryField->field];
    }

    /**
     * Checks the date (the fields check the rest) and that every selected right is one of the user.
     */
    public function isValid(): bool
    {
        if (!$this->expiryField->isValid()) {
            return false;
        }
        foreach ($this->rightsField->getValues() as $rightName) {
            if (!$this->dbAuthUser->accessRightCollection->hasAccessRight(accessRight: $rightName)) {
                $this->rightsField->addError(
                    errorMessage: HtmlText::fromText(text: $this->context->messages->common->apiKeyRightsRequired),
                );

                return false;
            }
        }

        return true;
    }

    public function getName(): string
    {
        return trim(string: $this->nameField->getValueAsString());
    }

    /**
     * @return list<string>
     */
    public function getRightNames(): array
    {
        return $this->rightsField->getValues();
    }

    public function getExpiresAt(): ?DateTimeImmutable
    {
        return $this->expiryField->getExpiresAt();
    }
}
