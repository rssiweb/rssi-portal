-- Interview requirements (rssi-member/interview_requirements.php): which documents and interview scores are mandatory.
-- One row of rules (JSON) read by util/requirements_util.php; until it is saved the built-in defaults apply (today's rules).
-- Used by TAP document upload, member document archive, document verification, technical and HR interview.
CREATE TABLE IF NOT EXISTS requirement_settings (
    id SMALLINT PRIMARY KEY DEFAULT 1 CHECK (id = 1),
    rules JSONB NOT NULL,
    updated_by TEXT,
    updated_on TIMESTAMP DEFAULT NOW()
);

-- Every save, with what changed
CREATE TABLE IF NOT EXISTS requirement_settings_log (
    id BIGSERIAL PRIMARY KEY,
    changed_by TEXT,
    changed_on TIMESTAMP DEFAULT NOW(),
    changes TEXT,
    rules JSONB
);
