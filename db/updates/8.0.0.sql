-- Upgrade Actra Backend to 8.0.0 (run once)
-- Several API keys per user, each with a name and its own rights (a subset of the rights of its user).

-- The key gets its own ID; the user may have several keys (the index on user_id keeps the foreign key)
ALTER TABLE `auth_api_keys`
    ADD KEY `user_id` (`user_id`),
    DROP PRIMARY KEY,
    ADD COLUMN `id` mediumint(8) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST,
    ADD COLUMN `name` varchar(100) NOT NULL DEFAULT 'API key' AFTER `user_id`;
ALTER TABLE `auth_api_keys`
    ALTER COLUMN `name` DROP DEFAULT;

CREATE TABLE `auth_api_key_rights`
(
    `api_key_id` mediumint(8) UNSIGNED NOT NULL,
    `right_name` varchar(200)          NOT NULL,
    PRIMARY KEY (`api_key_id`, `right_name`),
    KEY `right_name` (`right_name`),
    CONSTRAINT `auth_api_key_rights_ibfk_1` FOREIGN KEY (`api_key_id`) REFERENCES `auth_api_keys` (`id`) ON DELETE CASCADE ON UPDATE NO ACTION,
    CONSTRAINT `auth_api_key_rights_ibfk_2` FOREIGN KEY (`right_name`) REFERENCES `auth_rights` (`name`) ON DELETE CASCADE ON UPDATE NO ACTION
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci;

-- The existing keys keep the current rights of their user (later group changes no longer widen them)
INSERT INTO `auth_api_key_rights` (`api_key_id`, `right_name`)
SELECT DISTINCT `auth_api_keys`.`id`, `auth_group_right`.`right_name`
FROM `auth_api_keys`
    INNER JOIN `auth_group_user` ON `auth_group_user`.`user_id` = `auth_api_keys`.`user_id`
    INNER JOIN `auth_group_right` ON `auth_group_right`.`group_id` = `auth_group_user`.`group_id`;
