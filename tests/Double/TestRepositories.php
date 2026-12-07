<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Double;

use actra\yuf\db\DbSettings;
use actra\yuf\db\FrameworkDb;
use actra\yuf\db\Repositories;
use Override;

/**
 * Repositories of an `App` whose databases are the test database (`TestDatabase`; the test is skipped without one)
 */
final class TestRepositories extends Repositories
{
    #[Override]
    protected function createDb(DbSettings $dbSettings): FrameworkDb
    {
        return TestDatabase::connect();
    }
}
