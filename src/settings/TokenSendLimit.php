<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\settings;

use actra\yuf\security\RateLimit;
use InvalidArgumentException;

/**
 * How many one-time tokens of one type (login code, password reset link) the backend sends to a user within a time
 * window and a day, in all and per client IP address. Above a limit, the forms answer as before but send nothing, so a known
 * address cannot be flooded with mails, and one client cannot use up the budget of a user.
 */
final readonly class TokenSendLimit
{
    /**
     * @param int $maxTokens The most tokens of one type per user within the window
     * @param int $withinMinutes The length of the window
     * @param int $maxTokensPerDay The most tokens of one type per user within 24 hours: limits the mails to a user that
     *     several clients request together
     * @param list<RateLimit> $clientLimits The tokens of one type per user and client IP address (IPv6 per /64),
     *     counted before `$maxTokens`: a request above them sends nothing and uses up nothing of the user's budget.
     *     Counted with the `RateLimiter` and fail mode of `ActraBackendSettings::$loginRateLimit` (no limit without
     *     it); `[]` turns them off. By default 3 per 15 minutes (below `$maxTokens`, so one client alone cannot block
     *     the codes of a user) and 10 per day
     * @param ?int $knownClientDays A client IP address (IPv6 per /64) from which the user logged in successfully within
     *     this many days skips `$maxTokens` and `$maxTokensPerDay` (`$clientLimits` still apply): others cannot block
     *     the codes of the user there by using up the budget. Needs the login log (`auth_logins`, kept
     *     `LogRetention::$loginDays`); `null` turns it off
     *
     * @throws InvalidArgumentException if a value is not positive
     */
    public function __construct(
        public int $maxTokens = 5,
        public int $withinMinutes = 15,
        public int $maxTokensPerDay = 30,
        public array $clientLimits = [
            new RateLimit(maxHits: 3, windowSeconds: 900),
            new RateLimit(maxHits: 10, windowSeconds: 86400),
        ],
        public ?int $knownClientDays = 90,
    ) {
        if ($maxTokens < 1 || $withinMinutes < 1 || $maxTokensPerDay < 1 || ($knownClientDays !== null && $knownClientDays < 1)) {
            throw new InvalidArgumentException(message: 'The token send limit needs positive values.');
        }
    }
}
