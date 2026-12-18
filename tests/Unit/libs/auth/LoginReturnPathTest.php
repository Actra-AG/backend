<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\libs\auth;

use actra\backend\libs\auth\MyAuthUser;
use actra\backend\libs\db\DbAuthUser;
use actra\backend\settings\BackendNavigation;
use actra\backend\tests\Double\ActraBackendTestInstance;
use actra\backend\tests\Double\ViewContextFactory;
use actra\yuf\auth\AccessRightCollection;
use actra\yuf\core\HttpRequest;
use actra\yuf\core\Language;
use actra\yuf\core\LanguageCollection;
use actra\yuf\core\LoginRedirect;
use actra\yuf\core\Route;
use actra\yuf\exception\UnauthorizedException;
use actra\yuf\html\HtmlText;
use actra\yuf\layout\NavigationItem;
use actra\yuf\layout\NavigationItemCollection;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The page after the login: the validated `returnTo` target of yuf's login redirect, otherwise (also for the backend
 * itself: its path or default page) the first page of the navigation, for a user without a page in the backend the
 * `noBackendPagePath` of the project.
 */
final class LoginReturnPathTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function returnTargets(): iterable
    {
        yield 'no target' => [null, '/backend/users.html?reset'];
        yield 'local path' => ['/backend/user-5.html', '/backend/user-5.html'];
        yield 'other host' => ['https://example.org/', '/backend/users.html?reset'];
        yield 'protocol-relative URL' => ['//example.org/', '/backend/users.html?reset'];
    }

    #[DataProvider('returnTargets')]
    public function testFirstAllowedPage(?string $returnTo, string $expected): void
    {
        $this->assertSame($expected, $this->findFirstAllowedPage(returnTo: $returnTo, languageCode: null));
    }

    /**
     * One path for all languages: a user with a language stays on the path (v4 moved the user to the route of the
     * language), the next request gets the language from the profile (`ProfileLanguageProvider`).
     */
    public function testUserWithLanguageKeepsThePath(): void
    {
        $this->assertSame(
            '/backend/user-5.html',
            $this->findFirstAllowedPage(returnTo: '/backend/user-5.html', languageCode: 'en'),
        );
        $this->assertSame(
            '/backend/users.html?reset',
            $this->findFirstAllowedPage(returnTo: null, languageCode: 'en'),
        );
    }

    /**
     * @return iterable<string, array{string, string, list<string>, string}>
     */
    public static function backendItselfTargets(): iterable
    {
        $userWithOnePage = ['backend_access', 'pocket_money_own'];
        $admin = ['backend_access', 'finance', 'pocket_money_own'];
        yield 'root, user with one page' => ['/', '/', $userWithOnePage, '/pocketMoney.html'];
        yield 'root with query, user with one page' => ['/', '/?x=1', $userWithOnePage, '/pocketMoney.html'];
        yield 'default page, user with one page' => ['/', '/balanceSheet.html', $userWithOnePage, '/pocketMoney.html'];
        yield 'root, admin' => ['/', '/', $admin, '/balanceSheet.html'];
        yield 'root with query, admin' => ['/', '/?x=1', $admin, '/balanceSheet.html'];
        yield 'default page, admin' => ['/', '/balanceSheet.html', $admin, '/balanceSheet.html'];
        yield 'other page' => ['/', '/user-5.html', $userWithOnePage, '/user-5.html'];
        yield 'backend path' => ['/backend/', '/backend/', $userWithOnePage, '/backend/pocketMoney.html'];
        yield 'page under backend path' => ['/backend/', '/backend/users.html', $userWithOnePage, '/backend/users.html'];
        yield 'backend path, member without page' => ['/backend/', '/backend/', ['member'], '/members/'];
        yield 'other page, member without page' => ['/backend/', '/members/a.html', ['member'], '/members/a.html'];
    }

    /**
     * The backend itself means no page: its default page (here one that needs `finance`) is not the target.
     *
     * @param list<string> $accessRights
     */
    #[DataProvider('backendItselfTargets')]
    public function testBackendItselfLeadsToTheFirstAllowedPage(
        string $path,
        string $returnTo,
        array $accessRights,
        string $expected,
    ): void {
        $this->assertSame($expected, $this->findFirstAllowedPage(
            returnTo: $returnTo,
            languageCode: null,
            path: $path,
            defaultFileTitle: 'balanceSheet',
            accessRights: $accessRights,
        ));
    }

    /**
     * A backend on the path `/` has no page outside it: a member without a page gets no redirect (it would come back
     * here endlessly).
     */
    public function testMemberWithoutPageOfABackendOnTheRootPathIsUnauthorized(): void
    {
        $this->expectException(UnauthorizedException::class);

        $this->findFirstAllowedPage(returnTo: '/', languageCode: null, path: '/', accessRights: ['member']);
    }

    /**
     * @param list<string> $accessRights
     */
    private function findFirstAllowedPage(
        ?string $returnTo,
        ?string $languageCode,
        string $path = '/backend/',
        string $defaultFileTitle = 'login',
        array $accessRights = ['backend_access', 'manage_users'],
    ): string {
        $actraBackend = ActraBackendTestInstance::create(
            languages: new LanguageCollection(languages: [
                new Language(code: 'de', locale: 'de_CH.UTF-8'),
                new Language(code: 'en', locale: 'en_GB.UTF-8'),
            ]),
            projectNavigation: $this->createProjectNavigation(path: $path),
            path: $path,
            defaultFileTitle: $defaultFileTitle,
            noBackendPagePath: '/members/',
        );
        $context = $actraBackend->createContext(
            viewContext: ViewContextFactory::create(
                route: new Route(path: $path, viewDirectory: __DIR__, requiresLogin: false),
                fileTitle: 'loginToken',
                httpRequest: new HttpRequest(
                    host: 'example.com',
                    uri: $path . 'loginToken.html',
                    queryParameters: $returnTo === null ? [] : ['returnTo' => $returnTo],
                ),
                navigationProvider: $actraBackend->createNavigation(...),
            ),
        );
        $myAuthUser = new MyAuthUser(
            dbAuthUser: new DbAuthUser(
                id: 1,
                createdAt: new DateTimeImmutable(),
                invitedAt: null,
                lastLogin: null,
                email: 'user@example.com',
                phone: '',
                isActive: true,
                accessRightCollection: AccessRightCollection::createFromStringArray(input: $accessRights),
                firstName: 'Test',
                lastName: 'User',
                languageCode: $languageCode,
                password: null,
                wrongLoginAttempts: 0,
                lastWrongLoginAttempt: null,
                ipWhitelist: [],
            ),
            parentSessionId: null,
            repositories: $context->repositories,
            clientData: $context->clientData,
        );

        return $myAuthUser->getFirstAllowedPage(
            context: $context,
            returnPath: LoginRedirect::findReturnPath(httpRequest: $context->viewContext->httpRequest),
        );
    }

    /**
     * A balance sheet for `finance` and a pocket money page for `pocket_money_own`, before the items of the backend.
     */
    private function createProjectNavigation(string $path): BackendNavigation
    {
        return new readonly class ($path) implements BackendNavigation {
            public function __construct(private string $path) {}

            #[\Override]
            public function addNavigationItems(
                NavigationItemCollection $navigationItemCollection,
                Language $language,
            ): void {
                foreach (['balanceSheet' => 'finance', 'pocketMoney' => 'pocket_money_own'] as $fileTitle => $right) {
                    $navigationItemCollection->addItem(navigationItem: new NavigationItem(
                        navKey: $fileTitle,
                        href: $this->path . $fileTitle . '.html',
                        svgPath: '',
                        title: HtmlText::fromText(text: $fileTitle),
                        requiredAccessRights: AccessRightCollection::createFromStringArray(input: [$right]),
                    ));
                }
            }
        };
    }
}
