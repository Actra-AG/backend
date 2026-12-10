<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\libs\common;

use actra\backend\libs\common\CsrfLinkToken;
use PHPUnit\Framework\TestCase;

/**
 * A link token works for its path and session only, and reveals not the CSRF token of the session.
 */
final class CsrfLinkTokenTest extends TestCase
{
    private const string CSRF_TOKEN = 'session-token';
    private const string PATH = '/backend/userImpersonate-7.html';

    public function testTheTokenIsValidForItsPathOnly(): void
    {
        $token = CsrfLinkToken::create(csrfToken: CsrfLinkTokenTest::CSRF_TOKEN, path: CsrfLinkTokenTest::PATH);

        $this->assertTrue(CsrfLinkToken::isValid(
            csrfToken: CsrfLinkTokenTest::CSRF_TOKEN,
            path: CsrfLinkTokenTest::PATH,
            token: $token,
        ));
        $this->assertFalse(CsrfLinkToken::isValid(
            csrfToken: CsrfLinkTokenTest::CSRF_TOKEN,
            path: '/backend/userImpersonate-8.html',
            token: $token,
        ));
        $this->assertFalse(CsrfLinkToken::isValid(
            csrfToken: 'other-session-token',
            path: CsrfLinkTokenTest::PATH,
            token: $token,
        ));
    }

    public function testTheTokenOfTheSessionIsNoLinkToken(): void
    {
        $this->assertFalse(CsrfLinkToken::isValid(
            csrfToken: CsrfLinkTokenTest::CSRF_TOKEN,
            path: CsrfLinkTokenTest::PATH,
            token: CsrfLinkTokenTest::CSRF_TOKEN,
        ));
        $this->assertStringNotContainsString(
            CsrfLinkTokenTest::CSRF_TOKEN,
            CsrfLinkToken::create(csrfToken: CsrfLinkTokenTest::CSRF_TOKEN, path: CsrfLinkTokenTest::PATH),
        );
    }
}
