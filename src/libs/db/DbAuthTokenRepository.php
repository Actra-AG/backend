<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\db;

use actra\backend\settings\AuthTokenTypeEnum;
use actra\backend\settings\TokenSendLimit;
use actra\yuf\auth\SecretTokenHash;
use actra\yuf\clock\Clock;
use actra\yuf\clock\SystemClock;
use actra\yuf\common\StringUtils;
use actra\yuf\db\DbDateTime;
use actra\yuf\db\DbQuery;
use actra\yuf\db\FrameworkDb;
use DateTimeImmutable;
use Throwable;

/**
 * The one-time tokens (login codes, password reset and activation links). Only the SHA-256 hash of a token is stored
 * (`token_hash`); the secret goes to the user by mail.
 */
final class DbAuthTokenRepository
{
    private const int LOGIN_CODE_LENGTH = 6;
    private const int MINUTES_PER_DAY = 1440;
    private const string LOGIN_CODE_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    // 22 letters and digits (about 131 bits): short enough for one line in text mails, no '-' or '_' that mail
    // clients break at or that ends a double-click selection
    private const int LINK_TOKEN_LENGTH = 22;
    private const string LINK_TOKEN_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    private const string LINK_TOKEN_PATTERN = '/^[A-Za-z0-9]{22}$/D';

    public function __construct(private readonly FrameworkDb $db) {}

    public function getDbQuery(): DbQuery
    {
        return DbQuery::createFromSqlQuery(
            query: '
				        SELECT auth_tokens.user_id,
				               auth_tokens.created_at,
				               auth_tokens.created_client,
				               auth_tokens.type,
				               auth_tokens.claimed_at,
				               auth_tokens.claimed_client
				        FROM auth_tokens
				            INNER JOIN auth_users ON auth_users.id=auth_tokens.user_id
				    ',
        );
    }

    /**
     * Creates a token and returns its secret. A login code has 6 characters (it is only valid in the session that
     * requested it); password reset and activation links get 22 letters and digits (about 131 bits), because the
     * link works without that session.
     */
    public function createToken(
        DbAuthUser $dbAuthUser,
        AuthTokenTypeEnum $authTokenTypeEnum,
        ClientData $clientData,
        Clock $clock = new SystemClock(),
    ): string {
        $token = DbAuthTokenRepository::createSecret(authTokenType: $authTokenTypeEnum);
        $this->db->execute(
            sql: '
                INSERT into auth_tokens
                SET auth_tokens.user_id=?,
                    auth_tokens.type=?,
                    auth_tokens.token_hash=?,
                    auth_tokens.created_at=?,
                    auth_tokens.created_client=?
            ',
            parameters: [
                $dbAuthUser->id,
                $authTokenTypeEnum->value,
                SecretTokenHash::fromSecret(secret: $token)->hash,
                DbDateTime::toDateTimeString(dateTime: $clock->now()),
                $clientData->toJson(),
            ],
        );

        return $token;
    }

    /**
     * Like `createToken()`, but only below the send limit (within its window and within 24 hours): counting and
     * inserting happen under a lock of the user row,
     * so parallel requests cannot exceed the limit. `null` if the limit is reached (nothing is created).
     */
    public function createTokenWithinLimit(
        DbAuthUser $dbAuthUser,
        AuthTokenTypeEnum $authTokenTypeEnum,
        ClientData $clientData,
        TokenSendLimit $tokenSendLimit,
        Clock $clock = new SystemClock(),
    ): ?string {
        $db = $this->db;
        $db->beginTransaction();
        try {
            $db->selectRow(sql: 'SELECT id FROM auth_users WHERE id=? FOR UPDATE', parameters: [$dbAuthUser->id]);
            $token = null;
            if (
                $this->isBelowSendLimit(
                    userId: $dbAuthUser->id,
                    authTokenType: $authTokenTypeEnum,
                    tokenSendLimit: $tokenSendLimit,
                    clock: $clock,
                )
            ) {
                $token = $this->createToken(
                    dbAuthUser: $dbAuthUser,
                    authTokenTypeEnum: $authTokenTypeEnum,
                    clientData: $clientData,
                    clock: $clock,
                );
            }
            $db->commit();
        } catch (Throwable $throwable) {
            $db->rollBack();
            throw $throwable;
        }

        return $token;
    }

    /**
     * Counts the tokens of the window and of the last 24 hours in one query.
     */
    private function isBelowSendLimit(
        int $userId,
        AuthTokenTypeEnum $authTokenType,
        TokenSendLimit $tokenSendLimit,
        Clock $clock,
    ): bool {
        $now = DbDateTime::toDateTimeString(dateTime: $clock->now());
        $row = $this->db->selectRow(
            sql: '
				SELECT COALESCE(SUM(auth_tokens.created_at>=DATE_SUB(?, INTERVAL ? MINUTE)), 0) AS window_amount,
				       COALESCE(SUM(auth_tokens.created_at>=DATE_SUB(?, INTERVAL ? MINUTE)), 0) AS day_amount
				FROM auth_tokens
				WHERE auth_tokens.user_id=?
				  AND auth_tokens.type=?
				  AND auth_tokens.created_at>=DATE_SUB(?, INTERVAL ? MINUTE)
			',
            parameters: [
                $now,
                $tokenSendLimit->withinMinutes,
                $now,
                DbAuthTokenRepository::MINUTES_PER_DAY,
                $userId,
                $authTokenType->value,
                $now,
                max($tokenSendLimit->withinMinutes, DbAuthTokenRepository::MINUTES_PER_DAY),
            ],
        );

        return ($row?->getInt(column: 'window_amount') ?? 0) < $tokenSendLimit->maxTokens
            && ($row?->getInt(column: 'day_amount') ?? 0) < $tokenSendLimit->maxTokensPerDay;
    }

    private static function createSecret(AuthTokenTypeEnum $authTokenType): string
    {
        return match ($authTokenType) {
            AuthTokenTypeEnum::LOGIN => StringUtils::randomFromAlphabet(
                length: DbAuthTokenRepository::LOGIN_CODE_LENGTH,
                alphabet: DbAuthTokenRepository::LOGIN_CODE_ALPHABET,
            ),
            AuthTokenTypeEnum::PASSWORD, AuthTokenTypeEnum::ACTIVATION => StringUtils::randomFromAlphabet(
                length: DbAuthTokenRepository::LINK_TOKEN_LENGTH,
                alphabet: DbAuthTokenRepository::LINK_TOKEN_ALPHABET,
            ),
        };
    }

    /**
     * The tokens of a type registered for a user within the last minutes (claimed or not).
     */
    public function countRegisteredWithin(
        int $userId,
        AuthTokenTypeEnum $authTokenType,
        int $minutes,
        Clock $clock = new SystemClock(),
    ): int {
        return $this->db->selectRow(
            sql: '
				SELECT COUNT(*) AS amount
				FROM auth_tokens
				WHERE auth_tokens.user_id=?
				  AND auth_tokens.type=?
				  AND auth_tokens.created_at>=DATE_SUB(?, INTERVAL ? MINUTE)
			',
            parameters: [
                $userId,
                $authTokenType->value,
                DbDateTime::toDateTimeString(dateTime: $clock->now()),
                $minutes,
            ],
        )?->getInt(column: 'amount') ?? 0;
    }

    /**
     * The token if it is not claimed and not expired, `null` otherwise. A link (password reset, invitation) must also be
     * the newest unclaimed token of its type and user; a login code is checked against the session first
     * (`AuthTokens::claim()`).
     *
     * @param ?int $userId Only a token of this user (`null`: the user is not known yet, e.g. a password reset link)
     */
    public function getClaimable(
        AuthTokenTypeEnum $authTokenType,
        #[\SensitiveParameter]
        string $token,
        ?int $userId = null,
        Clock $clock = new SystemClock(),
    ): ?DbAuthToken {
        if (
            $token === ''
            || (
                $authTokenType !== AuthTokenTypeEnum::LOGIN
                && preg_match(pattern: DbAuthTokenRepository::LINK_TOKEN_PATTERN, subject: $token) !== 1
            )
        ) {
            return null;
        }
        $dbQuery = DbQuery::createFromSqlQuery(
            query: '
				SELECT auth_tokens.id,
				       auth_tokens.user_id,
				       auth_users.email
				FROM auth_tokens
				    INNER JOIN auth_users ON auth_tokens.user_id = auth_users.id
			',
        );
        $dbQuery->addWherePart(
            wherePart: 'auth_tokens.type=?
				  AND auth_tokens.token_hash=?
				  AND auth_tokens.created_at>=DATE_SUB(?, INTERVAL ? MINUTE)
				  AND auth_tokens.claimed_at IS NULL',
            parameters: [
                $authTokenType->value,
                SecretTokenHash::fromSecret(secret: $token)->hash,
                DbDateTime::toDateTimeString(dateTime: $clock->now()),
                $authTokenType->getExpirationInMinutes(),
            ],
        );
        if ($authTokenType !== AuthTokenTypeEnum::LOGIN) {
            // Only the newest link of its type; a login code is bound to the session that requested it (its hash is
            // kept there), so a code requested by someone else for the same user does not end it
            $dbQuery->addWherePart(
                wherePart: 'auth_tokens.id=(SELECT last.id
				                     FROM auth_tokens last
				                     WHERE last.user_id=auth_tokens.user_id
				                       AND last.type=auth_tokens.type
				                       AND last.claimed_at IS NULL
				                     ORDER BY last.created_at DESC, last.id DESC
				                     LIMIT 1)',
                parameters: [],
            );
        }
        if ($userId !== null) {
            $dbQuery->addWherePart(wherePart: 'auth_tokens.user_id=?', parameters: [$userId]);
        }
        $rows = $dbQuery->selectRowsFromDb(db: $this->db, offset: 0, rowCount: 2);
        if (count(value: $rows) !== 1) {
            return null;
        }
        $row = $rows[0];

        return new DbAuthToken(
            id: $row->getInt(column: 'id'),
            userId: $row->getInt(column: 'user_id'),
            email: $row->getString(column: 'email'),
        );
    }

    /**
     * Marks the token as claimed, atomically: `false` if it was claimed before (e.g. by a parallel request), then it
     * must not be used.
     */
    public function claim(DbAuthToken $dbAuthToken, ClientData $clientData, Clock $clock = new SystemClock()): bool
    {
        return $this->db->execute(
            sql: '
                UPDATE auth_tokens
                SET auth_tokens.claimed_at=?,
                    auth_tokens.claimed_client=?
                WHERE auth_tokens.id=?
                  AND auth_tokens.claimed_at IS NULL
            ',
            parameters: [
                DbDateTime::toDateTimeString(dateTime: $clock->now()),
                $clientData->toJson(),
                $dbAuthToken->id,
            ],
        )->rowCount() === 1;
    }

    /**
     * Deletes the unclaimed tokens of a user (e.g. after a new password), the claimed ones stay in the log.
     */
    public function deleteUnclaimedByUserId(int $userId): void
    {
        $this->db->execute(
            sql: 'DELETE FROM auth_tokens WHERE user_id=? AND claimed_at IS NULL',
            parameters: [$userId],
        );
    }

    public function deleteByUserId(int $userId): void
    {
        $this->db->execute(
            sql: '
                DELETE FROM auth_tokens
                       WHERE user_id=?
            ',
            parameters: [
                $userId,
            ],
        );
    }

    /**
     * Deletes the tokens created before the given time (`ActraBackend::purgeLogs()`); returns how many.
     */
    public function deleteOlderThan(DateTimeImmutable $before): int
    {
        return $this->db->execute(
            sql: 'DELETE FROM auth_tokens WHERE created_at<?',
            parameters: [DbDateTime::toDateTimeString(dateTime: $before)],
        )->rowCount();
    }
}
