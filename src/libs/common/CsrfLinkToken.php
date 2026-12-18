<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\common;

use actra\yuf\security\CsrfTokenSource;

/**
 * The token of a one-click link (`BackendView::createCsrfLink()`): derived from the CSRF token of the session and the
 * path of the link, so a link that ends up in an access log or the browser history reveals neither the token of the
 * forms nor a token for another link.
 *
 * @internal
 */
final class CsrfLinkToken
{
    /**
     * The path with the token for it in its query (`CsrfTokenSource::FIELD_NAME`)
     */
    public static function createLink(#[\SensitiveParameter] string $csrfToken, string $path): string
    {
        return $path . '?' . CsrfTokenSource::FIELD_NAME . '=' . CsrfLinkToken::create(
            csrfToken: $csrfToken,
            path: $path,
        );
    }

    public static function create(#[\SensitiveParameter] string $csrfToken, string $path): string
    {
        return hash_hmac(algo: 'sha256', data: 'backend-link:' . $path, key: $csrfToken);
    }

    public static function isValid(
        #[\SensitiveParameter]
        string $csrfToken,
        string $path,
        #[\SensitiveParameter]
        string $token,
    ): bool {
        return hash_equals(known_string: CsrfLinkToken::create(csrfToken: $csrfToken, path: $path), user_string: $token);
    }
}
