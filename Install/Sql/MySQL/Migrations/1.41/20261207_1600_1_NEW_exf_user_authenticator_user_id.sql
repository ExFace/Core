/*
 * Adds a stable external user id to user authenticators (Devman-3507).
 *
 * Adds the nullable column authenticator_user_id if it does not exist. It stores
 * an id from the identity provider that does not change, e.g. the Microsoft
 * Entra oid.
 *
 * The unique keys are NOT changed here. The old key on (authenticator_username,
 * authenticator_id) stays active until a separate migration replaces it.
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

-- DOWN
-- Do not delete columns to avoid losing data!
