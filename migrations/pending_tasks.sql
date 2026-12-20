-- Header bell (pending tasks): remembers when each user last opened the list,
-- so the badge only counts tasks that arrived after that. Run once.
CREATE TABLE IF NOT EXISTS pending_tasks_seen (
    associatenumber TEXT PRIMARY KEY,
    last_opened_at  TIMESTAMP NOT NULL DEFAULT NOW()
);
