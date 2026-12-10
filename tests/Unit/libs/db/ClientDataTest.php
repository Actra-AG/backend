<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\libs\db;

use actra\backend\libs\db\ClientData;
use PHPUnit\Framework\TestCase;

/**
 * The logs keep a short hash of the session ID, never the ID.
 */
final class ClientDataTest extends TestCase
{
    public function testTheSessionIdIsHashed(): void
    {
        $hash = ClientData::hashSessionId(sessionId: 'abc');

        $this->assertSame('ba7816bf8f01cfea', $hash);
        $this->assertSame($hash, ClientData::hashSessionId(sessionId: 'abc'));
        $this->assertSame('', ClientData::hashSessionId(sessionId: ''));
    }
}
