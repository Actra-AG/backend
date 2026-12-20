<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\audit;

use actra\backend\i18n\LogMessages;

/**
 * The security-relevant actions of the audit log (`auth_audit_log.action`).
 */
enum AuditActionEnum: string
{
    case USER_CREATED = 'user_created';
    case USER_CHANGED = 'user_changed';
    case USER_DELETED = 'user_deleted';
    case IMPERSONATION_STARTED = 'impersonation_started';
    case IMPERSONATION_ENDED = 'impersonation_ended';
    case API_KEY_CREATED = 'api_key_created';
    case API_KEY_REMOVED = 'api_key_removed';
    case API_AUTHENTICATION_FAILED = 'api_authentication_failed';
    /** Content of the project (e.g. a page, a news item, a media file) deleted; what: `AuditDetailEnum::CONTENT_*` */
    case CONTENT_DELETED = 'content_deleted';

    public function label(LogMessages $messages): string
    {
        return match ($this) {
            AuditActionEnum::USER_CREATED => $messages->auditUserCreated,
            AuditActionEnum::USER_CHANGED => $messages->auditUserChanged,
            AuditActionEnum::USER_DELETED => $messages->auditUserDeleted,
            AuditActionEnum::IMPERSONATION_STARTED => $messages->auditImpersonationStarted,
            AuditActionEnum::IMPERSONATION_ENDED => $messages->auditImpersonationEnded,
            AuditActionEnum::API_KEY_CREATED => $messages->auditApiKeyCreated,
            AuditActionEnum::API_KEY_REMOVED => $messages->auditApiKeyRemoved,
            AuditActionEnum::API_AUTHENTICATION_FAILED => $messages->auditApiAuthenticationFailed,
            AuditActionEnum::CONTENT_DELETED => $messages->auditContentDeleted,
        };
    }
}
