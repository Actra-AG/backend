<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\libs\table;

use actra\backend\libs\table\TokenTable;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The client data of the token log (`auth_tokens.created_client`, `claimed_client`).
 */
final class TokenTableTest extends TestCase
{
    public function testTheClientDataIsListedEncoded(): void
    {
        $this->assertSame(
            'userAgent: &lt;b&gt;x&lt;/b&gt;<br>sessionId: 0123456789abcdef',
            TokenTable::renderClient(clientJson: '{"userAgent":"<b>x</b>","sessionId":"0123456789abcdef"}'),
        );
    }

    /**
     * Old versions wrote client data that is no JSON object: shown as stored, never an exception
     */
    #[TestWith([null, ''])]
    #[TestWith(['', ''])]
    #[TestWith(['not json <script>', 'not json &lt;script&gt;'])]
    #[TestWith(['"text"', '&quot;text&quot;'])]
    public function testClientDataThatIsNoJsonObjectIsShownAsStored(?string $clientJson, string $expected): void
    {
        $this->assertSame($expected, TokenTable::renderClient(clientJson: $clientJson));
    }
}
