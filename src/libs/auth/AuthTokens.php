<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\auth;

use actra\backend\BackendViewContext;
use actra\backend\libs\db\DbAuthToken;
use actra\backend\libs\db\DbAuthUser;
use actra\backend\libs\email\EmailLoginToken;
use actra\backend\libs\email\EmailPasswordResetLink;
use actra\backend\settings\AuthTokenTypeEnum;
use actra\backend\settings\TokenSendLimit;
use actra\yuf\auth\SecretTokenHash;
use actra\yuf\clock\SystemClock;
use actra\yuf\security\RateLimiter;
use actra\yuf\security\RateLimitFailModeEnum;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * Creates the one-time tokens of the backend (login code, password reset link), keeps the expected token in the
 * session and claims it.
 *
 * @internal
 */
final readonly class AuthTokens
{
    public function __construct(private BackendViewContext $context) {}

    /**
     * Creates the token, keeps it in the session and mails it. Above the `TokenSendLimit` of the settings (first per
     * client IP address and user, then per user) it does nothing: the session keeps the token sent before, which stays
     * valid until it expires.
     */
    public function createAndSend(AuthTokenTypeEnum $type, DbAuthUser $dbAuthUser, bool $usedPasswordLogin): void
    {
        $context = $this->context;
        $tokens = $context->repositories->tokens();
        $tokenSendLimit = $context->actraBackend->actraBackendSettings->tokenSendLimit;
        // Before the user's budget is counted: a client above its limit uses up nothing of it
        if (
            $tokenSendLimit !== null
            && !$this->consumeClientSend(type: $type, dbAuthUser: $dbAuthUser, tokenSendLimit: $tokenSendLimit)
        ) {
            return;
        }
        // A client the user logged in from before skips the user's budget, so others cannot block the codes there
        $token = $tokenSendLimit === null || $this->isKnownClient(dbAuthUser: $dbAuthUser, tokenSendLimit: $tokenSendLimit)
            ? $tokens->createToken(dbAuthUser: $dbAuthUser, authTokenTypeEnum: $type, clientData: $context->clientData)
            : $tokens->createTokenWithinLimit(
                dbAuthUser: $dbAuthUser,
                authTokenTypeEnum: $type,
                clientData: $context->clientData,
                tokenSendLimit: $tokenSendLimit,
            );
        if ($token === null) {
            return;
        }
        // The session keeps only the hash of the token and the user it was sent to
        $context->session->set(
            key: AuthTokens::getTokenKey(type: $type),
            value: SecretTokenHash::fromSecret(secret: $token)->hash,
        );
        $context->session->set(key: AuthTokens::getUserIdKey(type: $type), value: $dbAuthUser->id);
        $context->session->set(key: AuthTokens::getFailedAttemptsKey(type: $type), value: 0);
        match ($type) {
            AuthTokenTypeEnum::LOGIN => EmailLoginToken::send(
                context: $context,
                dbAuthUser: $dbAuthUser,
                token: $token,
                expirationInMinutes: $type->getExpirationInMinutes(),
                usedPasswordLogin: $usedPasswordLogin,
            ),
            AuthTokenTypeEnum::PASSWORD => EmailPasswordResetLink::send(
                context: $context,
                dbAuthUser: $dbAuthUser,
                token: $token,
                expirationInMinutes: $type->getExpirationInMinutes(),
            ),
            AuthTokenTypeEnum::ACTIVATION => throw new LogicException(
                message: 'The backend sends no activation tokens; projects that use AuthTokenTypeEnum::ACTIVATION '
                    . 'send them.',
            ),
        };
    }

    /**
     * Counts one token of the type for the user from the client IP address (`TokenSendLimit::$clientLimits`, key
     * `token|send|<type>|ip|<ip bucket>|user|<user ID>`); `false` if a limit is reached, or if it cannot be counted and
     * the fail mode of the login rate limit is `CLOSED`.
     */
    private function consumeClientSend(
        AuthTokenTypeEnum $type,
        DbAuthUser $dbAuthUser,
        TokenSendLimit $tokenSendLimit,
    ): bool {
        $loginRateLimit = $this->context->actraBackend->actraBackendSettings->loginRateLimit;
        if ($loginRateLimit === null || $tokenSendLimit->clientLimits === []) {
            return true;
        }
        try {
            $ipBucket = RateLimiter::ipBucket(ipAddress: $this->context->viewContext->httpRequest->getRemoteAddress());

            return $loginRateLimit->rateLimiter->consume(
                'token|send|' . $type->value . '|ip|' . $ipBucket . '|user|' . $dbAuthUser->id,
                ...$tokenSendLimit->clientLimits,
            )->isAllowed;
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $loginRateLimit->logger->logException(throwable: $exception);

            return $loginRateLimit->failMode === RateLimitFailModeEnum::OPEN;
        }
    }

    /**
     * Whether the user logged in successfully from the IP bucket of the request within
     * `TokenSendLimit::$knownClientDays`.
     */
    private function isKnownClient(DbAuthUser $dbAuthUser, TokenSendLimit $tokenSendLimit): bool
    {
        if ($tokenSendLimit->knownClientDays === null) {
            return false;
        }
        try {
            $ipBucket = RateLimiter::ipBucket(ipAddress: $this->context->viewContext->httpRequest->getRemoteAddress());
        } catch (InvalidArgumentException) {
            return false;
        }

        return $this->context->repositories->logins()->hasSuccessfulLoginFromIpBucket(
            userId: $dbAuthUser->id,
            ipBucket: $ipBucket,
            since: new SystemClock()->now()->modify(modifier: '-' . $tokenSendLimit->knownClientDays . ' days'),
        );
    }

    /**
     * The ID of the user the session's token was sent to, without claiming it; `null` if the session has none.
     */
    public function findPendingUserId(AuthTokenTypeEnum $type): ?int
    {
        return $this->context->session->getInt(key: AuthTokens::getUserIdKey(type: $type));
    }

    /**
     * The token if it is the one kept in the session and still claimable, `null` otherwise (counted as failed attempt).
     */
    public function claim(AuthTokenTypeEnum $type, #[\SensitiveParameter] string $inputToken): ?DbAuthToken
    {
        $session = $this->context->session;
        $failedAttempts = $session->getInt(key: AuthTokens::getFailedAttemptsKey(type: $type)) ?? 0;
        if ($failedAttempts >= $this->context->actraBackend->actraBackendSettings->maxAllowedLoginAttempts) {
            return null;
        }
        $tokenHash = SecretTokenHash::tryFrom(hash: $session->getString(key: AuthTokens::getTokenKey(type: $type)) ?? '');
        $userId = $session->getInt(key: AuthTokens::getUserIdKey(type: $type));
        if ($tokenHash === null || $userId === null || $inputToken === '' || !$tokenHash->isValid(secret: $inputToken)) {
            $session->set(key: AuthTokens::getFailedAttemptsKey(type: $type), value: $failedAttempts + 1);

            return null;
        }
        $session->remove(key: AuthTokens::getTokenKey(type: $type));
        $session->remove(key: AuthTokens::getUserIdKey(type: $type));
        $tokens = $this->context->repositories->tokens();
        $dbAuthToken = $tokens->getClaimable(authTokenType: $type, token: $inputToken, userId: $userId);
        if (
            $dbAuthToken === null
            || !$tokens->claim(dbAuthToken: $dbAuthToken, clientData: $this->context->clientData)
        ) {
            return null;
        }

        return $dbAuthToken;
    }

    private static function getTokenKey(AuthTokenTypeEnum $type): string
    {
        return 'auth_token_' . $type->value;
    }

    private static function getUserIdKey(AuthTokenTypeEnum $type): string
    {
        return 'auth_token_user_' . $type->value;
    }

    private static function getFailedAttemptsKey(AuthTokenTypeEnum $type): string
    {
        return 'failed_attempts_' . $type->value;
    }
}
