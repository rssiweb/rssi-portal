-- Goal sheet reminder due dates (goalsheet_reminder_settings.php, used by goalsheet_remind.php).
-- Business days (Monday-Friday) before the goal sheet end date each step is due, and the minimum
-- business days a person gets when the goal sheet reaches them late.
-- Run once. Safe to run again (keeps values Admin has already saved).
CREATE TABLE IF NOT EXISTS goalsheet_reminder_settings (
    setting    TEXT PRIMARY KEY CHECK (setting IN ('self', 'manager1', 'manager', 'reviewer', 'min_days')),
    value      INTEGER NOT NULL CHECK (value BETWEEN 0 AND 60),
    updated_by TEXT NOT NULL,
    updated_on TIMESTAMP NOT NULL DEFAULT NOW()
);

INSERT INTO goalsheet_reminder_settings (setting, value, updated_by) VALUES
    ('self', 10, 'system'),
    ('manager1', 7, 'system'),
    ('manager', 5, 'system'),
    ('reviewer', 3, 'system'),
    ('min_days', 2, 'system')
ON CONFLICT (setting) DO NOTHING;

-- Who can change them: Admin (open it to more roles from the Access Panel if needed)
INSERT INTO pages (page_name) VALUES ('goalsheet_reminder_settings.php') ON CONFLICT (page_name) DO NOTHING;
INSERT INTO page_roles (page_id, role_id, has_access)
SELECT p.id, r.id, true FROM pages p, roles r WHERE p.page_name = 'goalsheet_reminder_settings.php' AND r.role_name = 'Admin'
ON CONFLICT (page_id, role_id) DO UPDATE SET has_access = true;
