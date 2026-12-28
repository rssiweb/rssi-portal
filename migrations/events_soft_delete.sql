-- Soft delete for posts (post_worklist.php). A removed post gets review_status = 'Deleted', so every page that
-- shows only 'Approved' posts hides it at once. The columns below keep who removed it, when and why; Restore puts it back.
ALTER TABLE events ADD COLUMN IF NOT EXISTS deleted_at    TIMESTAMP;
ALTER TABLE events ADD COLUMN IF NOT EXISTS deleted_by    TEXT;
ALTER TABLE events ADD COLUMN IF NOT EXISTS delete_reason TEXT;
