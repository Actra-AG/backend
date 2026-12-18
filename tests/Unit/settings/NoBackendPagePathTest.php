<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\settings;

use actra\backend\settings\ActraBackendSettings;
use actra\backend\tests\Double\ActraBackendTestInstance;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The page for a logged-in user without a page in the backend is a local path, by default the home page.
 */
final class NoBackendPagePathTest extends TestCase
{
    public function testTheDefaultIsTheHomePage(): void
    {
        $this->assertSame('/', NoBackendPagePathTest::createSettings()->noBackendPagePath);
    }

    public function testAcceptsALocalPath(): void
    {
        $this->assertSame(
            '/de/members.html',
            NoBackendPagePathTest::createSettings(path: '/de/members.html')->noBackendPagePath,
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedPaths(): array
    {
        return [
            'empty' => [''],
            'relative' => ['members.html'],
            'absolute URL' => ['https://example.com/'],
            'protocol-relative' => ['//example.com/'],
            'backslash' => ['/\\example.com'],
        ];
    }

    #[DataProvider('refusedPaths')]
    public function testRefusesOtherPaths(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);

        NoBackendPagePathTest::createSettings(path: $path);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pathsIntoTheBackend(): array
    {
        return [
            'backend path' => ['/backend/'],
            'backend path without slash' => ['/backend'],
            'page of the backend' => ['/backend/users.html'],
            'backend path with query' => ['/backend?x=1'],
        ];
    }

    /**
     * Users without a page in the backend would be redirected back to the backend endlessly.
     */
    #[DataProvider('pathsIntoTheBackend')]
    public function testTheBackendRefusesAPathIntoItself(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);

        ActraBackendTestInstance::create(path: '/backend/', noBackendPagePath: $path);
    }

    public function testTheBackendAcceptsAPathBesideIt(): void
    {
        $this->assertSame(
            '/backend-info.html',
            ActraBackendTestInstance::create(path: '/backend/', noBackendPagePath: '/backend-info.html')
                ->actraBackendSettings->noBackendPagePath,
        );
    }

    private static function createSettings(string $path = '/'): ActraBackendSettings
    {
        return new ActraBackendSettings(
            ipWhitelist: [],
            backendName: 'Backend',
            javaScriptPaths: [],
            stylesPaths: [],
            loginRateLimit: null,
            loginHandOver: null,
            sharedLogin: null,
            footerLinks: null,
            userScope: null,
            noBackendPagePath: $path,
        );
    }
}
