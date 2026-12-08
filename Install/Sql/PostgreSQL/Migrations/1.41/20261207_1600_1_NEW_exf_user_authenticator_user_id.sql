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
 * @author Sergej Riel
 */
-- UP
ALTER TABLE exf_user_authenticator
    ADD COLUMN IF NOT EXISTS authenticator_user_id varchar(255) NULL;

ALTER TABLE exf_user_authenticator
    DROP CONSTRAINT IF EXISTS exf_user_authenticator_username_unique;

CREATE UNIQUE INDEX IF NOT EXISTS uq_exf_user_authenticator_user_id
    ON exf_user_authenticator (authenticator_user_id, authenticator_id)
    WHERE authenticator_user_id IS NOT NULL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_exf_user_authenticator_username
    ON exf_user_authenticator (authenticator_username, authenticator_id)
    WHERE authenticator_user_id IS NULL;

-- DOWN
-- Keep the authenticator_user_id column to avoid losing data.
-- Restoring the old key fails if a username now exists twice for one
-- authenticator. Such rows must be cleaned up manually first.
DROP INDEX IF EXISTS uq_exf_user_authenticator_username;
DROP INDEX IF EXISTS uq_exf_user_authenticator_user_id;

ALTER TABLE exf_user_authenticator
    ADD CONSTRAINT exf_user_authenticator_username_unique UNIQUE (authenticator_username, authenticator_id);
