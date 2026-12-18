<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\settings;

use actra\backend\settings\ActraBackendSettings;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The page after impersonating a user without a page in the backend is a local path, by default the home page.
 */
final class ImpersonationFallbackPathTest extends TestCase
{
    public function testTheDefaultIsTheHomePage(): void
    {
        $this->assertSame('/', ImpersonationFallbackPathTest::createSettings()->impersonationFallbackPath);
    }

    public function testAcceptsALocalPath(): void
    {
        $this->assertSame(
            '/de/members.html',
            ImpersonationFallbackPathTest::createSettings(path: '/de/members.html')->impersonationFallbackPath,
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

        ImpersonationFallbackPathTest::createSettings(path: $path);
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
            impersonationFallbackPath: $path,
        );
    }
}
