<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit;

use actra\backend\ActraBackend;
use actra\backend\settings\ActraBackendSettings;
use actra\backend\tests\Double\TestDatabase;
use actra\backend\tests\Double\TestRepositories;
use actra\backend\tests\Double\TestUsers;
use actra\yuf\CliApp;
use actra\yuf\clock\FixedClock;
use actra\yuf\core\EnvironmentSettings;
use actra\yuf\core\HostPatterns;
use actra\yuf\security\RateLimitFailModeEnum;
use DateTimeImmutable;
use FilesystemIterator;
use Override;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A cron job of the project creates the backend with yuf's `CliApp` (no request) like the front controller with `App`.
 */
final class CliAppTest extends TestCase
{
    private string $directory;

    #[Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'backend-cli-test-'
            . bin2hex(string: random_bytes(length: 8)) . DIRECTORY_SEPARATOR;
        mkdir(directory: $this->directory . 'cache', recursive: true);
        mkdir(directory: $this->directory . 'logs');
    }

    #[Override]
    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            iterator: new RecursiveDirectoryIterator(directory: $this->directory, flags: FilesystemIterator::SKIP_DOTS),
            mode: RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }
            $entry->isDir() ? rmdir(directory: $entry->getPathname()) : unlink(filename: $entry->getPathname());
        }
        rmdir(directory: $this->directory);
    }

    private function createBackend(CliApp $cliApp): ActraBackend
    {
        return ActraBackend::fromApp(
            app: $cliApp,
            path: '/backend/',
            actraBackendSettings: new ActraBackendSettings(
                ipWhitelist: [],
                backendName: 'Example',
                javaScriptPaths: [],
                stylesPaths: [],
                loginRateLimit: null,
                loginHandOver: null,
                sharedLogin: null,
                footerLinks: null,
                userScope: null,
            ),
            senderEmail: 'info@example.com',
            senderName: 'Example',
        );
    }

    private function createCliApp(): CliApp
    {
        return CliApp::fromSettings(
            environmentSettings: new EnvironmentSettings(
                errorReporting: E_ALL,
                timeZone: 'UTC',
                allowedDomains: new HostPatterns(patterns: ['example.com']),
                logEmailRecipient: '',
                debug: false,
                robots: 'noindex',
                values: [
                    'mailer.hostname' => 'smtp.example.com',
                    'mailer.username' => 'example',
                    'mailer.password' => 'example',
                    'mailer.encryption' => 'starttls',
                    'mailer.port' => 587,
                    'rateLimit.secret' => str_repeat(string: 'x', times: 32),
                    // Read by Repositories::createDbSettings(); TestRepositories connects to the test database
                    'db.main.hostName' => 'db',
                    'db.main.databaseName' => 'test_backend',
                    'db.main.userName' => 'db',
                    'db.main.password' => 'db',
                ],
            ),
            cacheDirectory: $this->directory . 'cache' . DIRECTORY_SEPARATOR,
            logDirectory: $this->directory . 'logs' . DIRECTORY_SEPARATOR,
            serverAddress: '192.0.2.1',
            logMailSenderAddress: null,
        )->withLanguage(code: 'en', locale: 'en_GB')->withRepositories(class: TestRepositories::class);
    }

    public function testFromAppTakesTheServicesOfTheCliApp(): void
    {
        $cliApp = $this->createCliApp();

        $actraBackend = $this->createBackend(cliApp: $cliApp);

        $this->assertSame('en', $actraBackend->languages->getFirstLanguage()->code);
        $this->assertSame($cliApp->getSmtpMailer(), $actraBackend->mailerSettings->mailer);
        $loginRateLimit = $actraBackend->actraBackendSettings->loginRateLimit ?? CliAppTest::fail('No login rate limit');
        $this->assertSame(RateLimitFailModeEnum::CLOSED, $loginRateLimit->failMode);
        $this->assertSame($cliApp->getLogger(), $loginRateLimit->logger);
    }

    public function testPurgeLogsRunsInACronJob(): void
    {
        $db = TestDatabase::connect();
        $userId = new TestUsers(db: $db)->create(email: 'cli-' . bin2hex(string: random_bytes(length: 4)) . '@example.com');
        foreach (['2030-02-01 12:00:00', '2030-05-25 12:00:00'] as $createdAt) {
            $db->execute(
                sql: "INSERT INTO auth_logins SET user_id=?, created_at=?, php_session_id='', ip_address='192.0.2.1', email='cli@example.com', result=1",
                parameters: [$userId, $createdAt],
            );
        }

        $deleted = $this->createBackend(cliApp: $this->createCliApp())
            ->purgeLogs(clock: new FixedClock(now: new DateTimeImmutable(datetime: '2030-06-01 12:00:00')));

        $this->assertGreaterThanOrEqual(1, $deleted['auth_logins']);
        $remaining = $db->select(sql: 'SELECT created_at FROM auth_logins WHERE user_id=?', parameters: [$userId]);
        $this->assertCount(1, $remaining);
    }
}
