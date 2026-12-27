<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\libs\auth;

use actra\backend\libs\auth\SharedLoginRefusals;
use actra\backend\settings\SharedLoginSettings;
use actra\backend\tests\Double\ActraBackendTestInstance;
use actra\backend\tests\Double\RecordingLogger;
use actra\yuf\auth\LoginRateLimit;
use actra\yuf\auth\SharedLogin;
use actra\yuf\clock\FixedClock;
use actra\yuf\security\RateLimiter;
use actra\yuf\security\RateLimitFailModeEnum;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Refused steps of the shared login: a single one goes to `error_log()` only, the tenth of one client IP within the
 * hour writes one message to the logger. No database needed.
 */
final class SharedLoginRefusalsTest extends TestCase
{
    private const string FAILURE = 'Answer of another browser';
    private const string IP_ADDRESS = '192.0.2.30';
    private const string OTHER_IP_ADDRESS = '192.0.2.31';
    private string $directory;
    private string $errorLogFile;
    private string|false $previousErrorLog;
    private RecordingLogger $logger;
    private SharedLoginRefusals $refusals;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/backend-shared-login-refusals-' . bin2hex(string: random_bytes(length: 8));
        $this->errorLogFile = $this->directory . '-error.log';
        // error_log() writes to this file instead of the output of PHPUnit
        $this->previousErrorLog = ini_set('error_log', $this->errorLogFile);
        $this->logger = new RecordingLogger();
        // In the middle of an hour window: all hits of a test are in the same window
        $clock = new FixedClock(now: new DateTimeImmutable(datetime: '@' . (1_800_000_000 + 1800)));
        $this->refusals = new SharedLoginRefusals(actraBackend: ActraBackendTestInstance::create(
            loginRateLimit: new LoginRateLimit(
                rateLimiter: new RateLimiter(
                    directory: $this->directory,
                    secret: str_repeat(string: 's', times: 32),
                    clock: $clock,
                    purgeProbabilityPercent: 0,
                ),
                failMode: RateLimitFailModeEnum::CLOSED,
                logger: new RecordingLogger(),
            ),
            logger: $this->logger,
            sharedLogin: new SharedLoginSettings(
                sharedLogin: new SharedLogin(directory: $this->directory . '-shared', loginLifetimeInSeconds: 3600, clock: $clock),
                allowedHosts: ['site.example.net'],
                site: null,
            ),
        ));
    }

    #[\Override]
    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
        if (is_file(filename: $this->errorLogFile)) {
            unlink(filename: $this->errorLogFile);
        }
        if (!is_dir(filename: $this->directory)) {
            return;
        }
        $files = glob(pattern: $this->directory . '/*');
        foreach ($files === false ? [] : $files as $file) {
            unlink(filename: $file);
        }
        rmdir(directory: $this->directory);
    }

    public function testSingleRefusalIsOnlyWrittenToTheErrorLog(): void
    {
        $this->refusals->record(
            failure: SharedLoginRefusalsTest::FAILURE,
            ipAddress: SharedLoginRefusalsTest::IP_ADDRESS,
            hasBrowserCookie: true,
        );

        $this->assertSame([], $this->logger->messages);
        $this->assertStringContainsString(
            'Shared login: Answer of another browser (IP 192.0.2.30)',
            (string) file_get_contents(filename: $this->errorLogFile),
        );
    }

    public function testTenthRefusalOfOneIpWritesOneMessage(): void
    {
        $this->recordTimes(times: 9, ipAddress: SharedLoginRefusalsTest::IP_ADDRESS);
        $this->assertSame([], $this->logger->messages);

        $this->refusals->record(
            failure: 'Step expired',
            ipAddress: SharedLoginRefusalsTest::IP_ADDRESS,
            hasBrowserCookie: true,
        );
        $this->assertSame(
            ['Shared login: 10 refused steps from 192.0.2.30 within 1 hour, last: Step expired'],
            $this->logger->messages,
        );

        // No further message within the window
        $this->recordTimes(times: 5, ipAddress: SharedLoginRefusalsTest::IP_ADDRESS);
        $this->assertCount(1, $this->logger->messages);
    }

    public function testRefusalsWithoutBrowserCookieAreLoggedButNotCounted(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->refusals->record(
                failure: SharedLoginRefusalsTest::FAILURE,
                ipAddress: SharedLoginRefusalsTest::IP_ADDRESS,
                hasBrowserCookie: false,
            );
        }
        $this->assertSame([], $this->logger->messages);
        $this->assertSame(20, substr_count(
            haystack: (string) file_get_contents(filename: $this->errorLogFile),
            needle: 'Shared login: Answer of another browser (IP 192.0.2.30)',
        ));

        // They do not bring the refusals with the cookie closer to the alarm
        $this->recordTimes(times: 9, ipAddress: SharedLoginRefusalsTest::IP_ADDRESS);
        $this->assertSame([], $this->logger->messages);
        $this->recordTimes(times: 1, ipAddress: SharedLoginRefusalsTest::IP_ADDRESS);
        $this->assertCount(1, $this->logger->messages);
    }

    public function testOtherIpCountsSeparately(): void
    {
        $this->recordTimes(times: 9, ipAddress: SharedLoginRefusalsTest::IP_ADDRESS);
        $this->recordTimes(times: 9, ipAddress: SharedLoginRefusalsTest::OTHER_IP_ADDRESS);
        $this->assertSame([], $this->logger->messages);

        $this->recordTimes(times: 1, ipAddress: SharedLoginRefusalsTest::OTHER_IP_ADDRESS);
        $this->assertSame(
            ['Shared login: 10 refused steps from 192.0.2.31 within 1 hour, last: Answer of another browser'],
            $this->logger->messages,
        );
    }

    private function recordTimes(int $times, string $ipAddress): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->refusals->record(
                failure: SharedLoginRefusalsTest::FAILURE,
                ipAddress: $ipAddress,
                hasBrowserCookie: true,
            );
        }
    }
}
