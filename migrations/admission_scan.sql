-- Admission form: phone uploads (scan a QR code on the computer, take photos on the phone)
-- and the limit on Aadhaar card reading. Run once.

CREATE TABLE IF NOT EXISTS phone_upload_sessions (
    token       TEXT PRIMARY KEY,                    -- random 32-character code in the QR link
    purpose     TEXT NOT NULL DEFAULT 'admission',
    ip          TEXT,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    expires_at  TIMESTAMPTZ NOT NULL
);

CREATE TABLE IF NOT EXISTS phone_upload_files (
    id          SERIAL PRIMARY KEY,
    token       TEXT NOT NULL REFERENCES phone_upload_sessions(token) ON DELETE CASCADE,
    slot        TEXT NOT NULL,                       -- student-photo, aadhar-front, aadhar-back, caste-document
    filename    TEXT,
    mime        TEXT NOT NULL,
    data        BYTEA NOT NULL,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    picked_up_at TIMESTAMPTZ
);
CREATE INDEX IF NOT EXISTS phone_upload_files_token_idx ON phone_upload_files(token);

-- one row per Aadhaar reading request (no card data is kept), used for the per-IP and daily limits
CREATE TABLE IF NOT EXISTS aadhaar_ocr_log (
    id          SERIAL PRIMARY KEY,
    ip          TEXT,
    ok          BOOLEAN,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS aadhaar_ocr_log_created_idx ON aadhaar_ocr_log(created_at);
