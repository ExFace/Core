/*
 * Adds a stable external user id to user authenticators (Devman-3507).
 *
 * 1. Adds the nullable column authenticator_user_id. It stores an id from the
 *    identity provider that does not change, e.g. the Microsoft Entra oid.
 * 2. Replaces the old unique key on (authenticator_username, authenticator_id):
 *    - rows WITH an id are unique by (authenticator_user_id, authenticator_id)
 *    - rows WITHOUT an id stay unique by (authenticator_username, authenticator_id)
 *    Thus, a username may exist twice for one authenticator if both rows have
 *    different ids (e.g. after a UPN was given to another person).
 *
 * MySQL and MariaDB have no partial indexes. Therefore, the stored generated
 * column authenticator_username_no_id holds the username only for rows without
 * an id (NULL otherwise). A unique key on it works like the partial index used
 * for PostgreSQL and MS SQL. NULL values never count as duplicates.
 *
 * The generated column is maintained by the database. It must NOT be added to
 * the metamodel - writing to it would fail.
 *
 * Every step checks INFORMATION_SCHEMA first, so the script can be run again.
 * The old key is dropped last, so the usernames are protected at any time.
 *
 * @author Sergej Riel
 */
-- UP
SET @col_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'exf_user_authenticator'
      AND COLUMN_NAME = 'authenticator_user_id'
);
SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE exf_user_authenticator ADD COLUMN authenticator_user_id VARCHAR(255) NULL DEFAULT NULL',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'exf_user_authenticator'
      AND COLUMN_NAME = 'authenticator_username_no_id'
);
SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE exf_user_authenticator ADD COLUMN authenticator_username_no_id VARCHAR(100) GENERATED ALWAYS AS (IF(authenticator_user_id IS NULL, authenticator_username, NULL)) STORED',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'exf_user_authenticator'
      AND INDEX_NAME = 'uq_exf_user_authenticator_user_id'
);
SET @sql := IF(
    @idx_exists = 0,
    'ALTER TABLE exf_user_authenticator ADD UNIQUE INDEX uq_exf_user_authenticator_user_id (authenticator_user_id, authenticator_id)',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'exf_user_authenticator'
      AND INDEX_NAME = 'uq_exf_user_authenticator_username'
);
SET @sql := IF(
    @idx_exists = 0,
    'ALTER TABLE exf_user_authenticator ADD UNIQUE INDEX uq_exf_user_authenticator_username (authenticator_username_no_id, authenticator_id)',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'exf_user_authenticator'
      AND INDEX_NAME = 'Username unique per authenticator'
);
SET @sql := IF(
    @idx_exists > 0,
    'ALTER TABLE exf_user_authenticator DROP INDEX `Username unique per authenticator`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- DOWN
-- Keep the authenticator_user_id column to avoid losing data.
-- Keep the generated column and the new unique indexes too: they also protect
-- older code versions, which never write an ID. Restoring the old key may fail
-- if a username now exists twice for one authenticator.
