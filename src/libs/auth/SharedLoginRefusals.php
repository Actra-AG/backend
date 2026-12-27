<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\auth;

use actra\backend\ActraBackend;
use actra\yuf\security\RateLimit;
use actra\yuf\security\RateLimiter;
use InvalidArgumentException;
use RuntimeException;

/**
 * Refused steps of the shared login (yuf's `SharedLogin`): mostly link and mail scanners, double clicks or the back
 * button, with no one logged in, so a single one goes to PHP's `error_log()` only. A client IP that reaches
 * `SharedLoginSettings::$refusedStepAlarm` writes one message to the logger of the backend (`ActraBackend::logMessage()`),
 * once per window. Counted with the `RateLimiter` of `ActraBackendSettings::$loginRateLimit` (no alarm without it).
 * A request without the browser cookie of the shared login is logged but not counted: bots that drop cookies.
 *
 * @internal Used by `BackendLogin::handOverSharedLogin()`
 */
final readonly class SharedLoginRefusals
{
    private const string COUNTER_KEY_PREFIX = 'sharedLogin|refused|ip|';
    private const string ALARM_KEY_PREFIX = 'sharedLogin|alarm|ip|';

    public function __construct(private ActraBackend $actraBackend) {}

    /**
     * @param bool $hasBrowserCookie Whether the request sent yuf's `LoginHandOver::BROWSER_COOKIE_NAME`
     */
    public function record(string $failure, string $ipAddress, bool $hasBrowserCookie): void
    {
        error_log(message: 'Shared login: ' . $failure . ' (IP ' . $ipAddress . ')');
        if (!$hasBrowserCookie) {
            return;
        }
        $settings = $this->actraBackend->actraBackendSettings;
        $alarm = $settings->sharedLogin?->refusedStepAlarm;
        $rateLimiter = $settings->loginRateLimit?->rateLimiter;
        if ($alarm === null || $rateLimiter === null) {
            return;
        }
        try {
            $bucket = RateLimiter::ipBucket(ipAddress: $ipAddress);
            // Counts up to one below the alarm: the first blocked hit reaches it
            $isReached = $alarm->maxHits === 1 || !$rateLimiter->consume(
                SharedLoginRefusals::COUNTER_KEY_PREFIX . $bucket,
                new RateLimit(maxHits: $alarm->maxHits - 1, windowSeconds: $alarm->windowSeconds),
            )->isAllowed;
            // Once per window (both windows have the same length and are aligned to the Unix epoch)
            if (
                !$isReached
                || !$rateLimiter->consume(
                    SharedLoginRefusals::ALARM_KEY_PREFIX . $bucket,
                    new RateLimit(maxHits: 1, windowSeconds: $alarm->windowSeconds),
                )->isAllowed
            ) {
                return;
            }
        } catch (InvalidArgumentException|RuntimeException $exception) {
            error_log(message: 'Shared login: refused steps not counted: ' . $exception->getMessage());

            return;
        }
        $this->actraBackend->logMessage(
            message: 'Shared login: ' . $alarm->maxHits . ' refused steps from ' . $ipAddress . ' within '
                . SharedLoginRefusals::describeWindow(seconds: $alarm->windowSeconds) . ', last: ' . $failure,
        );
    }

    private static function describeWindow(int $seconds): string
    {
        [$count, $unit] = match (true) {
            $seconds % 3600 === 0 => [intdiv(num1: $seconds, num2: 3600), 'hour'],
            $seconds % 60 === 0 => [intdiv(num1: $seconds, num2: 60), 'minute'],
            default => [$seconds, 'second'],
        };

        return $count . ' ' . $unit . ($count === 1 ? '' : 's');
    }
}
