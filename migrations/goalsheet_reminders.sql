-- Goal sheet reminders (ipf-management.php > Remind, goalsheet_remind.php): every email / WhatsApp reminder sent.
-- Run once. Safe to run again.
CREATE TABLE IF NOT EXISTS goalsheet_reminders (
    id          SERIAL PRIMARY KEY,
    goalsheetid TEXT NOT NULL,
    stage       TEXT NOT NULL,          -- self | manager1 | manager | reviewer | ipf
    recipient   TEXT NOT NULL,          -- associate number reminded
    channel     TEXT NOT NULL CHECK (channel IN ('email', 'whatsapp')),
    note        TEXT,                   -- personal note added by the sender
    sent_by     TEXT NOT NULL,
    sent_on     TIMESTAMP NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS goalsheet_reminders_sheet ON goalsheet_reminders (goalsheetid, sent_on DESC);

-- Who can send reminders: Admin (open it to more roles from the Access Panel if needed)
INSERT INTO pages (page_name) VALUES ('goalsheet_remind.php') ON CONFLICT (page_name) DO NOTHING;
INSERT INTO page_roles (page_id, role_id, has_access)
SELECT p.id, r.id, true FROM pages p, roles r WHERE p.page_name = 'goalsheet_remind.php' AND r.role_name = 'Admin'
ON CONFLICT (page_id, role_id) DO UPDATE SET has_access = true;
