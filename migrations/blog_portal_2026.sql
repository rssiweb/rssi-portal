-- New blog portal: secure logins and page styles.
-- Run once, BEFORE deploying the new blog-api files. Safe to run again.
CREATE TABLE IF NOT EXISTS blog_sessions (
    token_hash  CHAR(64)  PRIMARY KEY,          -- SHA-256 of the login token; the token itself is never stored
    user_id     TEXT      NOT NULL,             -- blog_users.id
    created_at  TIMESTAMP NOT NULL DEFAULT NOW(),
    expires_at  TIMESTAMP NOT NULL
);
CREATE INDEX IF NOT EXISTS blog_sessions_user_idx ON blog_sessions (user_id);

-- Page style chosen by the writer: classic, cover or story
ALTER TABLE blog_posts ADD COLUMN IF NOT EXISTS design TEXT NOT NULL DEFAULT 'classic';
