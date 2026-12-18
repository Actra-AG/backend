<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend;

/**
 * The links to the pages of the backend (`/backend/user-5.html`).
 */
final readonly class BackendPaths
{
    public const string LOGIN_FILE_TITLE = 'login';
    /**
     * The pages of the password login, reset and profile; they answer 404 without password login
     * (`ActraBackendSettings::$passwordLogin`, `BackendViewFactory`), also a project view of the same name.
     */
    public const array PASSWORD_FILE_TITLES = [
        'loginPassword',
        'loginPasswordToken',
        'passwordForgotten',
        'passwordForgottenRes',
        'passwordReset',
        'passwordResetRes',
        'profileChangePassword',
        'profileCreatePassword',
        'profileRemovePassword',
    ];

    /**
     * @param string $path The path of the backend route, e.g. `/backend/`
     */
    public function __construct(public string $path) {}

    public function login(): string
    {
        return $this->path . BackendPaths::LOGIN_FILE_TITLE . '.html';
    }

    public function loginPassword(): string
    {
        return $this->path . 'loginPassword.html';
    }

    public function loginPasswordToken(): string
    {
        return $this->path . 'loginPasswordToken.html';
    }

    /**
     * The hand-over page of the shared login (`SharedLoginSettings`), on the login host and on the sites.
     */
    public function loginShared(): string
    {
        return $this->path . 'loginShared.html';
    }

    /**
     * The hand-over page of a site that logs in on another host (`ActraBackend::createRemoteLoginTarget()`).
     */
    public function loginTicket(): string
    {
        return $this->path . 'loginTicket.html';
    }

    public function loginToken(): string
    {
        return $this->path . 'loginToken.html';
    }

    public function language(): string
    {
        return $this->path . 'language.html';
    }

    public function logout(): string
    {
        return $this->path . 'logout.html';
    }

    public function notification(int $id): string
    {
        return $this->path . 'notification-' . $id . '.html';
    }

    public function notificationSend(): string
    {
        return $this->path . 'notificationSend.html';
    }

    public function notifications(): string
    {
        return $this->path . 'notifications.html';
    }

    public function passwordForgotten(): string
    {
        return $this->path . 'passwordForgotten.html';
    }

    public function passwordForgottenRes(): string
    {
        return $this->path . 'passwordForgottenRes.html';
    }

    public function passwordReset(string $token): string
    {
        return $this->path . 'passwordReset-' . $token . '.html';
    }

    public function passwordResetRes(): string
    {
        return $this->path . 'passwordResetRes.html';
    }

    public function profile(): string
    {
        return $this->path . 'profile.html';
    }

    public function profileChangePassword(): string
    {
        return $this->path . 'profileChangePassword.html';
    }

    public function profileCreatePassword(): string
    {
        return $this->path . 'profileCreatePassword.html';
    }

    public function profileGenerateApiKey(): string
    {
        return $this->path . 'profileGenerateApiKey.html';
    }

    public function profileRemoveApiKey(string $publicId): string
    {
        return $this->path . 'profileRemoveApiKey-' . $publicId . '.html';
    }

    public function profileRemovePassword(): string
    {
        return $this->path . 'profileRemovePassword.html';
    }

    public function auditLog(): string
    {
        return $this->path . 'auditLog.html';
    }

    public function sentEmails(): string
    {
        return $this->path . 'sentEmails.html';
    }

    public function tokens(?int $userId): string
    {
        return $this->path . ($userId === null ? 'tokens.html' : 'tokens-' . $userId . '.html');
    }

    public function user(int|string $id): string
    {
        return $this->path . 'user-' . $id . '.html';
    }

    public function userAdd(): string
    {
        return $this->path . 'userAdd.html';
    }

    public function userDelete(int $id): string
    {
        return $this->path . 'userDelete-' . $id . '.html';
    }

    public function userGenerateApiKey(int $id): string
    {
        return $this->path . 'userGenerateApiKey-' . $id . '.html';
    }

    public function userImpersonate(int $id): string
    {
        return $this->path . 'userImpersonate-' . $id . '.html';
    }

    /**
     * Whether the local path (with or without query) leads into the backend on this path: the path itself, also
     * without the closing slash, or a page below it
     */
    public static function leadsInto(string $path, string $localPath): bool
    {
        $localPath = explode(separator: '?', string: $localPath, limit: 2)[0];

        return str_starts_with(haystack: $localPath, needle: $path) || $localPath === rtrim(string: $path, characters: '/');
    }

    public function userImpersonateEnd(): string
    {
        return $this->path . 'userImpersonateEnd.html';
    }

    public function userInvite(int $id): string
    {
        return $this->path . 'userInvite-' . $id . '.html';
    }

    public function userMod(int $id): string
    {
        return $this->path . 'userMod-' . $id . '.html';
    }

    public function userRemoveApiKey(int $id, string $publicId): string
    {
        return $this->path . 'userRemoveApiKey-' . $id . '-' . $publicId . '.html';
    }

    public function users(): string
    {
        return $this->path . 'users.html';
    }

    public function visits(?int $userId): string
    {
        return $this->path . ($userId === null ? 'visits.html' : 'visits-' . $userId . '.html');
    }
}
