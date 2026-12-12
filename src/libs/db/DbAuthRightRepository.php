<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\db;

use actra\yuf\db\FrameworkDb;

/**
 * The rights of the installation (`auth_rights`, defined by the backend and the project).
 */
final readonly class DbAuthRightRepository
{
    public function __construct(private FrameworkDb $db) {}

    /**
     * The titles of the rights by name, ordered by title.
     *
     * @return array<string, string>
     */
    public function selectTitles(): array
    {
        $titles = [];
        foreach (
            $this->db->selectRows(
                sql: 'SELECT auth_rights.name, auth_rights.title FROM auth_rights ORDER BY auth_rights.title',
            ) as $row
        ) {
            $titles[$row->getString(column: 'name')] = $row->getString(column: 'title');
        }

        return $titles;
    }
}
