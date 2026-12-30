-- Deleting notices (Admin, Announcement portal).
-- A deleted notice is removed from the notice table – so it disappears from the portal, the website and the student portal –
-- and a copy is kept here, so its share link / QR code says "withdrawn" instead of "not a valid notice".
CREATE TABLE IF NOT EXISTS notice_deleted (
    noticeid     int PRIMARY KEY,
    refnumber    text,
    subject      text,
    category     text,
    issued_on    timestamp,
    verify_token text,
    data         jsonb NOT NULL,          -- the whole notice row as it was
    reason       text NOT NULL,
    deleted_by   text NOT NULL,
    deleted_at   timestamp NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS notice_deleted_token_idx ON notice_deleted (verify_token) WHERE verify_token IS NOT NULL;
