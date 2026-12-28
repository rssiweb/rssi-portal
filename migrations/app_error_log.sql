-- Error log for all portals (member, student, TAP, iExplore, public). Filled by app/util/error_logger.php
-- (loaded from bootstrap.php); shown in rssi-member/error_log.php (Admin).
-- One row per error per page per day (seen_count counts repeats); app_error_hits keeps who hit it and when (up to 50).
CREATE TABLE IF NOT EXISTS app_error_log (
    id           BIGSERIAL PRIMARY KEY,
    day          DATE NOT NULL,
    fingerprint  CHAR(32) NOT NULL,            -- same error + page on the same day = same row
    portal       TEXT NOT NULL,                -- member, student, tap, iexplore, public
    page         TEXT NOT NULL,                -- e.g. rssi-member/get_payment_history.php
    kind         TEXT NOT NULL,                -- fatal, exception, database, warning
    message      TEXT NOT NULL,
    file         TEXT,
    line         INT,
    trace        TEXT,
    url          TEXT,                         -- last URL (secrets in the query string are masked)
    method       TEXT,
    post_fields  TEXT,                         -- names of the POST fields only, never their values
    user_id      TEXT,                         -- last user who hit it
    user_name    TEXT,
    user_role    TEXT,
    seen_count   INT NOT NULL DEFAULT 1,
    first_seen   TIMESTAMP NOT NULL DEFAULT NOW(),
    last_seen    TIMESTAMP NOT NULL DEFAULT NOW(),
    status       TEXT NOT NULL DEFAULT 'open', -- open, fixed, ignored
    status_by    TEXT,
    status_at    TIMESTAMP,
    status_note  TEXT,
    reopened     BOOLEAN NOT NULL DEFAULT FALSE -- seen again after it was marked fixed
);
CREATE UNIQUE INDEX IF NOT EXISTS app_error_log_once ON app_error_log (fingerprint, day);
CREATE INDEX IF NOT EXISTS app_error_log_day ON app_error_log (day);
CREATE TABLE IF NOT EXISTS app_error_hits (
    id        BIGSERIAL PRIMARY KEY,
    error_id  BIGINT NOT NULL REFERENCES app_error_log(id) ON DELETE CASCADE,
    at        TIMESTAMP NOT NULL DEFAULT NOW(),
    user_id   TEXT,
    user_name TEXT,
    url       TEXT,
    method    TEXT,
    ip        TEXT
);
CREATE INDEX IF NOT EXISTS app_error_hits_error ON app_error_hits (error_id);
