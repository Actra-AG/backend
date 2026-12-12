<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\audit;

use actra\backend\i18n\LogMessages;

/**
 * Why an API request with a bearer token was refused (detail `AuditDetailEnum::REASON` of the audit log).
 */
enum ApiAuthFailureEnum: string
{
    case INVALID_KEY = 'invalid_key';
    case EXPIRED_KEY = 'expired_key';
    case INACTIVE_USER = 'inactive_user';
    case IP_NOT_ALLOWED = 'ip_not_allowed';
    /** The user no longer has any of the rights of the key */
    case NO_RIGHTS = 'no_rights';

    public function label(LogMessages $messages): string
    {
        return match ($this) {
            ApiAuthFailureEnum::INVALID_KEY => $messages->auditReasonInvalidKey,
            ApiAuthFailureEnum::EXPIRED_KEY => $messages->auditReasonExpiredKey,
            ApiAuthFailureEnum::INACTIVE_USER => $messages->auditReasonInactiveUser,
            ApiAuthFailureEnum::IP_NOT_ALLOWED => $messages->auditReasonIpNotAllowed,
            ApiAuthFailureEnum::NO_RIGHTS => $messages->auditReasonNoRights,
        };
    }
}
