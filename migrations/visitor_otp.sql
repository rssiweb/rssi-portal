-- Visit verification at the centre desk (visitor.php > Verify visit, visit_otp.php).
-- The desk emails a one-time code to the visitor; the visitor reads it out; a correct code marks the visit "Visited".
-- Run once.
ALTER TABLE visitor_visitdata
    ADD COLUMN IF NOT EXISTS visit_otp_hash     TEXT,
    ADD COLUMN IF NOT EXISTS visit_otp_sent_on  TIMESTAMP,
    ADD COLUMN IF NOT EXISTS visit_otp_sent_by  TEXT,
    ADD COLUMN IF NOT EXISTS visit_otp_attempts INTEGER NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS visit_verified_by  TEXT,
    ADD COLUMN IF NOT EXISTS visit_verified_on  TIMESTAMP;
