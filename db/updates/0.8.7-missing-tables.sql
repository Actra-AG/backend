-- Missing tables of Actra Backend 0.8.7, before 0.9.0.sql
-- For databases of the old framework or of backend versions before 0.6.0: they have no `auth_ipWhitelist` or no
-- `auth_user_notification*` tables, which the later update scripts (2.0.0.sql) expect. Creates them in their shape of
-- 0.8.7 if they do not exist; existing tables stay unchanged. Compare the other `auth_*` tables with db/schema.sql of
-- tag v0.8.7 first, then run 0.9.0.sql and the following scripts.

CREATE TABLE IF NOT EXISTS `auth_ipWhitelist`
(
    `ID`        mediumint(8) UNSIGNED NOT NULL AUTO_INCREMENT,
    `userID`    mediumint(8) UNSIGNED NOT NULL,
    `ipAddress` varchar(200)          NOT NULL,
    PRIMARY KEY (`ID`),
    KEY `userID` (`userID`),
    CONSTRAINT `auth_ipWhitelist_ibfk_1` FOREIGN KEY (`userID`) REFERENCES `auth_user` (`ID`)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `auth_user_notification`
(
    `ID`          mediumint(8) UNSIGNED NOT NULL AUTO_INCREMENT,
    `authGroupID` mediumint(8) UNSIGNED NOT NULL,
    `sentByID`    mediumint(8) UNSIGNED NOT NULL,
    `sentDate`    timestamp             NOT NULL DEFAULT current_timestamp(),
    `subject`     varchar(200)          NOT NULL,
    `message`     text                  NOT NULL,
    PRIMARY KEY (`ID`),
    KEY `authGroupID` (`authGroupID`),
    KEY `sentByID` (`sentByID`),
    CONSTRAINT `auth_user_notification_ibfk_1` FOREIGN KEY (`authGroupID`) REFERENCES `auth_group` (`ID`),
    CONSTRAINT `auth_user_notification_ibfk_2` FOREIGN KEY (`sentByID`) REFERENCES `auth_user` (`ID`)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `auth_user_notification_recipient`
(
    `ID`             mediumint(8) UNSIGNED NOT NULL AUTO_INCREMENT,
    `notificationID` mediumint(8) UNSIGNED NOT NULL,
    `authUserID`     mediumint(8) UNSIGNED NOT NULL,
    `sentDate`       timestamp             NOT NULL DEFAULT current_timestamp(),
    `email`          varchar(200)          NOT NULL,
    PRIMARY KEY (`ID`),
    KEY `notificationID` (`notificationID`),
    KEY `authUserID` (`authUserID`),
    CONSTRAINT `auth_user_notification_recipient_ibfk_1` FOREIGN KEY (`notificationID`)
        REFERENCES `auth_user_notification` (`ID`),
    CONSTRAINT `auth_user_notification_recipient_ibfk_2` FOREIGN KEY (`authUserID`) REFERENCES `auth_user` (`ID`)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci;
