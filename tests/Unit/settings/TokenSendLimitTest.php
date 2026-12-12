<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\settings;

use actra\backend\settings\TokenSendLimit;
use actra\yuf\security\RateLimit;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class TokenSendLimitTest extends TestCase
{
    public function testDefaultIsFiveTokensWithinFifteenMinutes(): void
    {
        $tokenSendLimit = new TokenSendLimit();

        $this->assertSame(5, $tokenSendLimit->maxTokens);
        $this->assertSame(15, $tokenSendLimit->withinMinutes);
        $this->assertSame(30, $tokenSendLimit->maxTokensPerDay);
    }

    public function testDefaultClientLimitsAreThreePerFifteenMinutesAndTenPerDay(): void
    {
        $this->assertEquals(
            [new RateLimit(maxHits: 3, windowSeconds: 900), new RateLimit(maxHits: 10, windowSeconds: 86400)],
            new TokenSendLimit()->clientLimits,
        );
    }

    #[TestWith([0, 15, 30])]
    #[TestWith([5, 0, 30])]
    #[TestWith([-1, 15, 30])]
    #[TestWith([5, 15, 0])]
    public function testValuesMustBePositive(int $maxTokens, int $withinMinutes, int $maxTokensPerDay): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TokenSendLimit(maxTokens: $maxTokens, withinMinutes: $withinMinutes, maxTokensPerDay: $maxTokensPerDay);
    }

    public function testKnownClientsCountNinetyDaysByDefault(): void
    {
        $this->assertSame(90, new TokenSendLimit()->knownClientDays);
        $this->assertNull(new TokenSendLimit(knownClientDays: null)->knownClientDays);
    }

    public function testKnownClientDaysMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TokenSendLimit(knownClientDays: 0);
    }
}
