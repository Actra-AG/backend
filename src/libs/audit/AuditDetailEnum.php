<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\audit;

use actra\backend\i18n\LogMessages;

/**
 * The details of an entry of the audit log (keys of `auth_audit_log.details`, a JSON object of strings).
 */
enum AuditDetailEnum: string
{
    case EMAIL = 'email';
    case ACTIVE = 'active';
    case GROUPS = 'groups';
    case GROUPS_ADDED = 'groupsAdded';
    case GROUPS_REMOVED = 'groupsRemoved';
    case IP_WHITELIST = 'ipWhitelist';
    case API_KEY_ID = 'apiKeyId';
    case API_KEY_NAME = 'apiKeyName';
    case RIGHTS = 'rights';
    case VALID_UNTIL = 'validUntil';
    case REASON = 'reason';

    public function label(LogMessages $messages): string
    {
        return match ($this) {
            AuditDetailEnum::EMAIL => $messages->auditDetailEmail,
            AuditDetailEnum::ACTIVE => $messages->auditDetailActive,
            AuditDetailEnum::GROUPS => $messages->auditDetailGroups,
            AuditDetailEnum::GROUPS_ADDED => $messages->auditDetailGroupsAdded,
            AuditDetailEnum::GROUPS_REMOVED => $messages->auditDetailGroupsRemoved,
            AuditDetailEnum::IP_WHITELIST => $messages->auditDetailIpWhitelist,
            AuditDetailEnum::API_KEY_ID => $messages->auditDetailApiKeyId,
            AuditDetailEnum::API_KEY_NAME => $messages->auditDetailApiKeyName,
            AuditDetailEnum::RIGHTS => $messages->auditDetailRights,
            AuditDetailEnum::VALID_UNTIL => $messages->auditDetailValidUntil,
            AuditDetailEnum::REASON => $messages->auditDetailReason,
        };
    }
}
