-- Session invalidation on role/privilege change. The SPA session is a stateless
-- encrypted cookie carrying the user id; adding a version lets us invalidate all of a
-- user's existing cookies by bumping this counter (forces re-login).
ALTER TABLE users ADD COLUMN token_version integer NOT NULL DEFAULT 0;
