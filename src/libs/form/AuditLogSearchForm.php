<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\form;

use actra\backend\BackendViewContext;
use actra\backend\libs\audit\AuditActionEnum;
use actra\backend\libs\form\component\SearchQueryField;
use actra\yuf\form\component\field\SelectOptionsField;
use actra\yuf\form\component\FormControl;
use actra\yuf\form\FormOptions;
use actra\yuf\html\HtmlText;

/**
 * @internal
 */
final class AuditLogSearchForm extends AbstractSearchForm
{
    public readonly ?AuditActionEnum $action;
    /** Searched in the names of actor, impersonating user and target, the IP address and the details */
    public readonly string $searchQuery;
    private readonly SelectOptionsField $actionFilterField;
    private readonly SearchQueryField $searchQueryField;

    public function __construct(BackendViewContext $context, string $name)
    {
        parent::__construct(context: $context, name: $name);
        // Label and control in a <div>, the label points to the id of the control
        $this->useCompactFieldRenderer();
        $this->addCssClass(className: 'form-filter');
        $this->addCssClass(className: 'form-autosubmit');
        $messages = $this->backendContext->messages;
        $actionOptions = new FormOptions();
        foreach (AuditActionEnum::cases() as $auditAction) {
            $actionOptions->addItem(
                key: $auditAction->value,
                htmlText: HtmlText::fromText(text: $auditAction->label(messages: $messages->log)),
            );
        }
        $this->addField(
            formField: $this->actionFilterField = new SelectOptionsField(
                name: 'actionFilterField',
                label: HtmlText::fromText(text: $messages->log->auditActionColumn),
                formOptions: $actionOptions,
                initialValue: '',
                individualEmptyValueLabel: HtmlText::fromText(text: $messages->common->filterAll),
            ),
        );
        $action = $this->validateOptionsSearchField(searchField: $this->actionFilterField);
        $this->action = AuditActionEnum::tryFrom($action);
        $this->addField(formField: $this->searchQueryField = new SearchQueryField(messages: $messages->common));
        $this->searchQuery = $this->validateTextSearchField(searchField: $this->searchQueryField);
        $this->addComponent(
            formComponent: new FormControl(
                name: 'find',
                submitLabel: HtmlText::fromText(text: $messages->common->searchButton),
            ),
        );
    }
}
