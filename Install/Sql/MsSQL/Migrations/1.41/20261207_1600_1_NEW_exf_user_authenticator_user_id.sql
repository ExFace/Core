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
 * Filtered indexes require ANSI_NULLS and QUOTED_IDENTIFIER to be ON for
 * writing sessions. This is the default for the SQL Server drivers.
 *
 * @author Sergej Riel
 */
-- UP
IF COL_LENGTH('dbo.exf_user_authenticator', 'authenticator_user_id') IS NULL
    ALTER TABLE dbo.exf_user_authenticator
        ADD authenticator_user_id nvarchar(255) NULL;
GO

IF OBJECT_ID('dbo.UC_user_authenticator_username', 'UQ') IS NOT NULL
    ALTER TABLE dbo.exf_user_authenticator
        DROP CONSTRAINT UC_user_authenticator_username;
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'UQ_exf_user_authenticator_user_id' AND object_id = OBJECT_ID('dbo.exf_user_authenticator'))
    CREATE UNIQUE NONCLUSTERED INDEX UQ_exf_user_authenticator_user_id
        ON dbo.exf_user_authenticator (authenticator_user_id, authenticator_id)
        WHERE authenticator_user_id IS NOT NULL;
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'UQ_exf_user_authenticator_username' AND object_id = OBJECT_ID('dbo.exf_user_authenticator'))
    CREATE UNIQUE NONCLUSTERED INDEX UQ_exf_user_authenticator_username
        ON dbo.exf_user_authenticator (authenticator_username, authenticator_id)
        WHERE authenticator_user_id IS NULL;
GO

-- DOWN
-- Keep the authenticator_user_id column to avoid losing data.
-- Keep the new unique indexes too: they also protect older code versions,
-- which never write an ID. Restoring the old key may fail if a username
-- now exists twice for one authenticator.
