<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\form\component;

use actra\backend\BackendViewContext;
use actra\backend\i18n\MessageTemplate;
use actra\yuf\clock\Clock;
use actra\yuf\clock\SystemClock;
use actra\yuf\form\component\field\DateField;
use actra\yuf\html\HtmlText;
use DateTimeImmutable;

/**
 * The "valid until" date of a new API key on its confirmation page: after today, required and at most
 * `ActraBackendSettings::$apiKeyValidDays` away if that is set (then also the default), optional and at most
 * `MAX_DAYS` away otherwise.
 *
 * @internal
 */
final readonly class ApiKeyExpiryField
{
    /** The latest date without `apiKeyValidDays` (ten years), so the stored time stays valid */
    public const int MAX_DAYS = 3650;

    public DateField $field;
    private ?int $validDays;
    private DateTimeImmutable $today;

    public function __construct(private BackendViewContext $context, Clock $clock = new SystemClock())
    {
        $this->validDays = $context->actraBackend->actraBackendSettings->apiKeyValidDays;
        $this->today = $clock->now()->setTime(hour: 0, minute: 0);
        $common = $context->messages->common;
        $this->field = new DateField(
            name: 'validUntil',
            label: HtmlText::fromText(text: $common->apiKeyValidUntilLabel),
            value: $this->validDays === null ? null : $this->today->modify(modifier: '+' . $this->validDays . ' days'),
            invalidError: HtmlText::fromText(text: $common->apiKeyValidUntilInvalid),
            requiredError: $this->validDays === null
                ? null
                : HtmlText::fromText(text: $common->apiKeyValidUntilRequired),
        );
    }

    /**
     * Checks the entered date against today and the longest validity; adds the error to the field.
     */
    public function isValid(): bool
    {
        $validUntil = $this->field->getValueAsDateTimeImmutable();
        if ($validUntil === null) {
            return true;
        }
        $common = $this->context->messages->common;
        if ($validUntil <= $this->today) {
            $this->field->addError(errorMessage: HtmlText::fromText(text: $common->apiKeyValidUntilPast));

            return false;
        }
        $maxDays = $this->validDays ?? ApiKeyExpiryField::MAX_DAYS;
        if ($validUntil > $this->today->modify(modifier: '+' . $maxDays . ' days')) {
            $this->field->addError(errorMessage: HtmlText::fromText(text: MessageTemplate::fill(
                template: $common->apiKeyValidUntilTooLate,
                values: ['days' => (string) $maxDays],
            )));

            return false;
        }

        return true;
    }

    /**
     * When the key expires: 00:00 of the day after the entered date, so it is valid through that date; `null` for no
     * expiry.
     */
    public function getExpiresAt(): ?DateTimeImmutable
    {
        return $this->field->getValueAsDateTimeImmutable()?->modify(modifier: '+1 day');
    }
}
