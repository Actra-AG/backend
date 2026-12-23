<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Unit\view;

use actra\backend\tests\Double\BackendPageRenderer;
use actra\backend\tests\Double\TestDatabase;
use actra\backend\tests\Double\TestUsers;
use actra\yuf\exception\NotFoundException;
use actra\yuf\session\ArraySessionStorage;
use actra\yuf\session\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The backend route answers 404 for a page without view, also if the project has a content file with that name: no
 * content is shown without the access checks of a view.
 */
final class PageWithoutViewTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function pagesWithoutView(): iterable
    {
        yield 'content file of the project' => ['withoutView'];
        yield 'no content file' => ['unknownPage'];
        yield 'no class name' => ['unknown_page'];
    }

    #[DataProvider('pagesWithoutView')]
    public function testPageWithoutViewIsNotFound(string $fileTitle): void
    {
        $testUsers = new TestUsers(db: TestDatabase::connect());
        $renderer = new BackendPageRenderer(dbSettings: TestDatabase::settings());
        $session = new Session(storage: new ArraySessionStorage());
        $renderer->logIn(session: $session, userId: $testUsers->create(
            email: 'without-view-' . bin2hex(string: random_bytes(length: 4)) . '@example.com',
        ));

        $this->expectException(NotFoundException::class);
        $renderer->render(languageCode: 'de', fileTitle: $fileTitle, pathVars: [], session: $session);
    }
}
