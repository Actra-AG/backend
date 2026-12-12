<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\tests\Double;

use actra\backend\libs\db\BackendRepositories;
use DateTimeImmutable;
use LogicException;

/**
 * API keys in the `TestDatabase`.
 */
final readonly class TestApiKeys
{
    /** The fields of a new key on `userGenerateApiKey` / `profileGenerateApiKey` (POST) */
    public const array FORM_FIELDS = ['apiKeyName' => 'Test key', 'apiKeyRights' => ['backend_access']];

    /**
     * Creates a key and returns its bearer token.
     *
     * @param ?list<string> $rightNames `null` for all current rights of the user (like `db/updates/8.0.0.sql` for the
     *     keys that existed before)
     */
    public static function create(
        BackendRepositories $repositories,
        int $userId,
        ?DateTimeImmutable $expiresAt = null,
        ?array $rightNames = null,
        string $name = 'Test key',
    ): string {
        $rightNames ??= array_map(
            callback: static fn($row): string => $row->getString(column: 'right_name'),
            array: $repositories->db()->selectRows(
                sql: '
                    SELECT DISTINCT auth_group_right.right_name
                    FROM auth_group_user
                    JOIN auth_group_right ON auth_group_right.group_id=auth_group_user.group_id
                    WHERE auth_group_user.user_id=?
                ',
                parameters: [$userId],
            ),
        );

        return $repositories->apiKeys()->create(
            userId: $userId,
            name: $name,
            rightNames: $rightNames === [] ? ['backend_access'] : $rightNames,
            expiresAt: $expiresAt,
        ) ?? throw new LogicException(message: 'The user has the most keys.');
    }

    /**
     * The public ID of a bearer token (`api_key_<public ID>_<secret>`), e.g. for the path of a remove page.
     */
    public static function publicId(string $apiKey): string
    {
        return explode(separator: '_', string: $apiKey)[2] ?? throw new LogicException(message: 'No API key.');
    }
}
