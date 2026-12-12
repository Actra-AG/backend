<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\auth;

use actra\backend\BackendViewContext;
use actra\backend\i18n\MessageTemplate;
use actra\backend\libs\db\DbAuthApiKey;
use actra\yuf\clock\Clock;
use actra\yuf\clock\SystemClock;
use actra\yuf\html\HtmlDataObject;
use actra\yuf\html\HtmlDataObjectCollection;
use Closure;

/**
 * The API keys of a user for the user page and the profile: per key its name, its rights (titles), expiry and last use,
 * and the link to remove it (`''` where the viewer may not remove it).
 *
 * @internal
 */
final readonly class ApiKeyList
{
    public function __construct(private BackendViewContext $context, private Clock $clock = new SystemClock()) {}

    /**
     * @param ?Closure(DbAuthApiKey): string $removeHref The link to remove a key, `null` without remove links
     */
    public function render(int $userId, ?Closure $removeHref): HtmlDataObjectCollection
    {
        $context = $this->context;
        $common = $context->messages->common;
        $htmlDataObjectCollection = new HtmlDataObjectCollection();
        $dbAuthApiKeyCollection = $context->repositories->apiKeys()->selectByUserId(userId: $userId);
        if ($dbAuthApiKeyCollection->isEmpty()) {
            return $htmlDataObjectCollection;
        }
        $rightTitles = $context->repositories->rights()->selectTitles();
        $now = $this->clock->now();
        foreach ($dbAuthApiKeyCollection->items as $dbAuthApiKey) {
            $rights = MessageTemplate::fill(
                template: $common->apiKeyRights,
                values: ['rights' => implode(separator: ', ', array: array_map(
                    callback: static fn(string $rightName): string => $rightTitles[$rightName] ?? $rightName,
                    array: $dbAuthApiKey->rightNames,
                ))],
            );
            $htmlDataObject = new HtmlDataObject();
            $htmlDataObject->addText(propertyName: 'name', text: $dbAuthApiKey->name);
            $htmlDataObject->addText(
                propertyName: 'details',
                text: $dbAuthApiKey->describe(messages: $common, dateFormatter: $context->dateFormatter, now: $now)
                    . '; ' . $rights,
            );
            $htmlDataObject->addText(
                propertyName: 'removeHref',
                text: $removeHref === null ? '' : $removeHref($dbAuthApiKey),
            );
            $htmlDataObject->addText(
                propertyName: 'removeConfirm',
                text: MessageTemplate::fill(
                    template: $common->removeApiKeyConfirm,
                    values: ['name' => $dbAuthApiKey->name],
                ),
            );
            $htmlDataObjectCollection->add(htmlDataObject: $htmlDataObject);
        }

        return $htmlDataObjectCollection;
    }
}
