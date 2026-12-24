-- Login protection for rssi-member (util/auth_guard.php).
-- Safe to run more than once. Until it is run, the limits are kept per browser session instead.

-- Failed password / Authenticator / email-code tries, and email codes sent, per email (kept 15 minutes for the limits)
CREATE TABLE IF NOT EXISTS auth_attempts (
    id    BIGSERIAL PRIMARY KEY,
    email TEXT NOT NULL,
    kind  TEXT NOT NULL,                 -- password | totp | email_otp | otp_send
    ip    TEXT,
    at    TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS auth_attempts_lookup ON auth_attempts (email, kind, at);

-- Authenticator codes already used (one 30-second step per person can be used once)
CREATE TABLE IF NOT EXISTS twofa_used_codes (
    email    TEXT    NOT NULL,
    timestep BIGINT  NOT NULL,
    used_at  TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    PRIMARY KEY (email, timestep)
);

-- Optional housekeeping, e.g. from a nightly job:
-- DELETE FROM auth_attempts WHERE at < NOW() - INTERVAL '7 days';
-- DELETE FROM twofa_used_codes WHERE used_at < NOW() - INTERVAL '1 day';
