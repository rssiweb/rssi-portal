-- Logins kept in the database (util/session_store.php) instead of files inside the container,
-- so a deploy or a restart no longer signs everyone out. Rows expire after 60 minutes without a request.
CREATE TABLE IF NOT EXISTS app_sessions (
    id TEXT PRIMARY KEY,
    name TEXT NOT NULL DEFAULT '',
    data TEXT NOT NULL DEFAULT '',          -- the PHP session, base64
    last_activity TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS app_sessions_last_activity ON app_sessions (last_activity);
