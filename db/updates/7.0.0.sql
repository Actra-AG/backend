-- Upgrade Actra Backend to 7.0.0 (run once; the hashing of the session IDs skips rows hashed already)
-- The lock-out after wrong passwords ends after 15 minutes (yuf 12): the time of the last wrong attempt.

ALTER TABLE `auth_users`
    ADD COLUMN `last_wrong_login_attempt` datetime DEFAULT NULL AFTER `wrong_login_attempts`;
-- Users with wrong attempts count from now: a locked-out user stays locked for 15 minutes
UPDATE `auth_users`
SET `last_wrong_login_attempt` = NOW()
WHERE `wrong_login_attempts` > 0;

-- Session IDs are stored as a short SHA-256 hash (ClientData::hashSessionId()): hashes the IDs of the existing rows.
UPDATE `auth_logins`
SET `php_session_id` = LEFT(SHA2(`php_session_id`, 256), 16)
WHERE CHAR_LENGTH(`php_session_id`) > 16;

UPDATE `auth_sessions`
SET `php_session_id` = LEFT(SHA2(`php_session_id`, 256), 16)
WHERE CHAR_LENGTH(`php_session_id`) > 16;

-- Client data that is no JSON (e.g. '', written by old versions) stays unchanged: CASE makes sure that JSON_EXTRACT()
-- only sees valid JSON (the conditions of an AND may be evaluated in any order).
UPDATE `auth_tokens`
SET `created_client` = JSON_SET(`created_client`, '$.sessionId',
    LEFT(SHA2(JSON_UNQUOTE(JSON_EXTRACT(`created_client`, '$.sessionId')), 256), 16))
WHERE CASE
          WHEN JSON_VALID(`created_client`)
              THEN CHAR_LENGTH(JSON_UNQUOTE(JSON_EXTRACT(`created_client`, '$.sessionId'))) > 16
          ELSE FALSE
      END;

UPDATE `auth_tokens`
SET `claimed_client` = JSON_SET(`claimed_client`, '$.sessionId',
    LEFT(SHA2(JSON_UNQUOTE(JSON_EXTRACT(`claimed_client`, '$.sessionId')), 256), 16))
WHERE CASE
          WHEN `claimed_client` IS NOT NULL AND JSON_VALID(`claimed_client`)
              THEN CHAR_LENGTH(JSON_UNQUOTE(JSON_EXTRACT(`claimed_client`, '$.sessionId'))) > 16
          ELSE FALSE
      END;

-- Audit log of security-relevant actions (impersonation, API keys, changes of access, deleted users).
CREATE TABLE `auth_audit_log`
(
    `id`                   int(10) UNSIGNED      NOT NULL AUTO_INCREMENT,
    `created_at`           datetime              NOT NULL,
    `action`               varchar(50)           NOT NULL,
    `actor_user_id`        mediumint(8) UNSIGNED          DEFAULT NULL,
    `actor_name`           varchar(500)          NOT NULL DEFAULT '',
    `impersonator_user_id` mediumint(8) UNSIGNED          DEFAULT NULL,
    `impersonator_name`    varchar(500)          NOT NULL DEFAULT '',
    `target_user_id`       mediumint(8) UNSIGNED          DEFAULT NULL,
    `target_name`          varchar(500)          NOT NULL DEFAULT '',
    `ip_address`           varchar(45)           NOT NULL,
    `ip_bucket`            varchar(50)           NOT NULL DEFAULT '',
    `details`              text                  NOT NULL,
    PRIMARY KEY (`id`),
    KEY `created_at` (`created_at`),
    KEY `target_user_id` (`target_user_id`),
    KEY `action_ip_bucket` (`action`, `ip_bucket`, `created_at`)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci;

-- API keys from before v1.11.0 (salted hash, slow to check) are no longer accepted: their users create a new key.
DELETE FROM `auth_api_keys` WHERE `salt` <> '';
ALTER TABLE `auth_api_keys` DROP COLUMN `salt`;

-- Optional expiry and the last use of an API key
ALTER TABLE `auth_api_keys`
    ADD COLUMN `expires_at` datetime DEFAULT NULL AFTER `created_at`,
    ADD COLUMN `last_used_at` datetime DEFAULT NULL AFTER `expires_at`;

-- Indexes for ActraBackend::purgeLogs()
ALTER TABLE `auth_sessions` ADD KEY `last_action_at` (`last_action_at`);
ALTER TABLE `auth_tokens` ADD KEY `created_at` (`created_at`);

-- Notifications are queued and sent by ActraBackend::sendQueuedNotifications() (cron): sent_at NULL = not sent yet
ALTER TABLE `auth_user_notification_recipients`
    MODIFY `sent_at` datetime DEFAULT NULL,
    ADD COLUMN `failed_attempts` tinyint(3) UNSIGNED NOT NULL DEFAULT 0 AFTER `sent_at`,
    ADD COLUMN `next_attempt_at` datetime DEFAULT NULL AFTER `failed_attempts`,
    ADD KEY `sent_at` (`sent_at`);

-- A deleted user stays in the notification history without the link to the user (NULL), like in the login log
ALTER TABLE `auth_user_notifications` MODIFY `sent_by_user_id` mediumint(8) UNSIGNED DEFAULT NULL;
ALTER TABLE `auth_user_notification_recipients` MODIFY `user_id` mediumint(8) UNSIGNED DEFAULT NULL;

-- Sessions get the time of their start as last action, so ActraBackend::purgeLogs() can delete them later
UPDATE `auth_sessions` SET `last_action_at` = NOW() WHERE `last_action_at` IS NULL;
