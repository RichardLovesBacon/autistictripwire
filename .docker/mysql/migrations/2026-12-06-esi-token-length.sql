-- SSO v2 access tokens are JWTs of 1000+ characters. The old varchar(100) column
-- silently cut them off (the server runs in non-strict sql_mode), so ESI answered 401.
-- New installs get the wider columns from tripwire.sql; run this on an existing database.
ALTER TABLE `esi`
  MODIFY `accessToken` text NOT NULL,
  MODIFY `refreshToken` varchar(255) NOT NULL;

-- Drop the truncated tokens; add the character again with the ESI button in Tripwire.
DELETE FROM `esi`;
