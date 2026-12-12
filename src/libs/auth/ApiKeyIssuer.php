<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\auth;

use actra\backend\BackendViewContext;
use actra\backend\libs\audit\AuditActionEnum;
use actra\backend\libs\audit\AuditDetailEnum;
use actra\backend\libs\db\DbAuthApiKeyRepository;
use actra\backend\libs\db\DbAuthUser;
use actra\backend\libs\email\EmailSecurityNotice;
use actra\backend\libs\form\component\NewApiKeyFields;

/**
 * Creates an API key of the confirmation pages `userGenerateApiKey` and `profileGenerateApiKey`: keeps it for one
 * display (`GeneratedApiKeyFlash`), tells the user by mail and writes the audit log.
 *
 * @internal
 */
final readonly class ApiKeyIssuer
{
    public function __construct(private BackendViewContext $context) {}

    /**
     * Whether the user may get another key (below `DbAuthApiKeyRepository::MAX_KEYS_PER_USER`).
     */
    public function canAddKey(DbAuthUser $dbAuthUser): bool
    {
        return $this->context->repositories->apiKeys()->countByUserId(userId: $dbAuthUser->id)
            < DbAuthApiKeyRepository::MAX_KEYS_PER_USER;
    }

    public function issue(DbAuthUser $dbAuthUser, NewApiKeyFields $fields): void
    {
        $context = $this->context;
        $apiKeys = $context->repositories->apiKeys();
        $rightNames = $fields->getRightNames();
        $expiresAt = $fields->getExpiresAt();
        $apiKey = $apiKeys->create(
            userId: $dbAuthUser->id,
            name: $fields->getName(),
            rightNames: $rightNames,
            expiresAt: $expiresAt,
        );
        if ($apiKey === null) {
            // A parallel request reached the limit first: the page shows the keys without a new one
            return;
        }
        GeneratedApiKeyFlash::store(session: $context->session, userId: $dbAuthUser->id, apiKey: $apiKey);
        EmailSecurityNotice::sendApiKeyCreated(context: $context, dbAuthUser: $dbAuthUser);
        $details = [
            AuditDetailEnum::API_KEY_ID->value => $apiKeys->findPublicId(bearer: $apiKey) ?? '',
            AuditDetailEnum::API_KEY_NAME->value => $fields->getName(),
            AuditDetailEnum::RIGHTS->value => implode(separator: ', ', array: $rightNames),
        ];
        if ($expiresAt !== null) {
            // Valid through the day before expires_at
            $details[AuditDetailEnum::VALID_UNTIL->value] = $expiresAt->modify(modifier: '-1 day')->format(
                format: 'Y-m-d',
            );
        }
        $context->auditLog->log(action: AuditActionEnum::API_KEY_CREATED, target: $dbAuthUser, details: $details);
    }
}
