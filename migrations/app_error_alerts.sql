-- Email alerts for the error log (util/error_logger.php el_notify; settings on rssi-member/error_log_settings.php).
-- Run after migrations/app_error_log.sql. Safe to run again.
CREATE TABLE IF NOT EXISTS app_error_settings (
    id         int PRIMARY KEY DEFAULT 1 CHECK (id = 1),
    settings   jsonb NOT NULL DEFAULT '{}',            -- enabled, recipients (associate numbers), extra_emails, kinds, portals, repeat, max_per_hour
    updated_by text,
    updated_at timestamp,
    history    jsonb NOT NULL DEFAULT '[]'             -- [{"at", "by", "changes"}], latest 100
);
CREATE TABLE IF NOT EXISTS app_error_mails (
    id         bigserial PRIMARY KEY,
    sent_at    timestamp NOT NULL DEFAULT NOW(),
    error_ids  bigint[] NOT NULL DEFAULT '{}',         -- app_error_log rows in this email
    recipients int NOT NULL DEFAULT 0,
    skipped    boolean NOT NULL DEFAULT false,         -- not sent: the hourly limit was reached
    test       boolean NOT NULL DEFAULT false
);
CREATE INDEX IF NOT EXISTS app_error_mails_sent ON app_error_mails (sent_at);
