<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend\libs\db;

use actra\yuf\auth\AuthSession;
use actra\yuf\core\HttpRequest;

/**
 * The client of a request as stored with a session or a token: user agent, IP address and a hash of the session ID.
 */
final readonly class ClientData
{
    /**
     * @param string $sessionId The hash of the session ID (`hashSessionId()`), `''` without session
     */
    public function __construct(
        public string $userAgent,
        public string $ipAddress,
        public string $sessionId,
    ) {}

    /**
     * A short hash of a PHP session ID for the logs (`auth_logins`, `auth_sessions`, `auth_tokens`): it groups the rows
     * of one session, but a user manager who reads it cannot take the session over. `''` stays `''`.
     */
    public static function hashSessionId(#[\SensitiveParameter] string $sessionId): string
    {
        return $sessionId === '' ? '' : substr(string: hash(algo: 'sha256', data: $sessionId), offset: 0, length: 16);
    }

    public static function fromRequest(HttpRequest $httpRequest, AuthSession $authSession): ClientData
    {
        return new ClientData(
            userAgent: $httpRequest->getUserAgent(),
            ipAddress: $httpRequest->getRemoteAddress(),
            sessionId: ClientData::hashSessionId(sessionId: $authSession->getSessionId()),
        );
    }

    public function toJson(): string
    {
        return json_encode(
            value: ['userAgent' => $this->userAgent, 'ipAddress' => $this->ipAddress, 'sessionId' => $this->sessionId],
            flags: JSON_THROW_ON_ERROR,
        );
    }
}
