-- Portal assistant: conversation log (run once)
CREATE TABLE IF NOT EXISTS chatbot_log (
    id            BIGSERIAL PRIMARY KEY,
    associatenumber TEXT NOT NULL,
    role          TEXT,
    page          TEXT,                    -- page the user was on when asking
    question      TEXT NOT NULL,
    answer        TEXT,
    tools_used    TEXT,                    -- lookups the assistant ran, comma separated
    status        TEXT NOT NULL DEFAULT 'ok', -- ok | error | rate_limited
    duration_ms   INTEGER,
    ip_address    TEXT,
    created_at    TIMESTAMP NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS chatbot_log_user_time ON chatbot_log (associatenumber, created_at DESC);
CREATE INDEX IF NOT EXISTS chatbot_log_time ON chatbot_log (created_at DESC);

-- Requests prepared in the chat and waiting for the user's "Confirm & submit" (apply leave, exception, ticket, gems)
CREATE TABLE IF NOT EXISTS chatbot_action (
    token           TEXT PRIMARY KEY,
    associatenumber TEXT NOT NULL,
    action          TEXT NOT NULL,              -- leave | exception | ticket | gems
    payload         TEXT NOT NULL,              -- details collected in the chat (JSON)
    summary         TEXT,                       -- what the user was shown (JSON)
    status          TEXT NOT NULL DEFAULT 'pending', -- pending | done | cancelled | expired | failed | replaced
    result          TEXT,
    created_at      TIMESTAMP NOT NULL DEFAULT NOW(),
    done_at         TIMESTAMP
);
CREATE INDEX IF NOT EXISTS chatbot_action_user ON chatbot_action (associatenumber, created_at DESC);

-- Assistant Settings page (who can use the assistant)
CREATE TABLE IF NOT EXISTS chatbot_settings (
    key        TEXT PRIMARY KEY,      -- mode | roles | inactive
    value      TEXT,
    updated_by TEXT,
    updated_on TIMESTAMP DEFAULT NOW()
);

-- Restrict the settings page to Admin in the sidebar/page access (same as Access Panel does).
INSERT INTO pages (page_name) VALUES ('chatbot_settings.php') ON CONFLICT (page_name) DO NOTHING;
INSERT INTO page_roles (page_id, role_id, has_access)
SELECT p.id, r.id, true FROM pages p, roles r WHERE p.page_name = 'chatbot_settings.php' AND r.role_name = 'Admin'
ON CONFLICT (page_id, role_id) DO UPDATE SET has_access = true;
