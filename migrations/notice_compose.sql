-- Notices written in the portal (rssi-member/notice_compose.php), shown and checked at /notice.php?t=<token>.
-- The ordinary "New notice" (upload a PDF / give a link) is unchanged and leaves these columns empty.

ALTER TABLE notice ADD COLUMN IF NOT EXISTS composed      boolean NOT NULL DEFAULT false;
ALTER TABLE notice ADD COLUMN IF NOT EXISTS content_html  text;      -- the notice body as written (cleaned HTML)
ALTER TABLE notice ADD COLUMN IF NOT EXISTS copy_to       text;      -- "Copy to" lines, one per line
ALTER TABLE notice ADD COLUMN IF NOT EXISTS sign_snapshot jsonb;     -- signer name, designation, place and signature image as at publishing
ALTER TABLE notice ADD COLUMN IF NOT EXISTS verify_token  text;      -- random code in the share link and QR code
CREATE UNIQUE INDEX IF NOT EXISTS notice_verify_token_idx ON notice (verify_token) WHERE verify_token IS NOT NULL;

-- Each person's signature for notices (uploaded once, reused). The row '__seal__' holds the organisation seal (Admin).
CREATE TABLE IF NOT EXISTS notice_signatures (
    associatenumber text PRIMARY KEY,
    image           text NOT NULL,          -- PNG as a data: URL, background made transparent in the browser
    display_name    text,
    designation     text,
    place_line      text,                   -- e.g. "Gomti Nagar, Lucknow"
    updated_at      timestamptz NOT NULL DEFAULT now()
);

-- Sizes and a personal seal (e.g. "Centre In-Charge" or Director stamp) printed below the signature.
ALTER TABLE notice_signatures ADD COLUMN IF NOT EXISTS sig_height  numeric(4,1);   -- mm on the printed notice; empty = standard size (for '__seal__': the organisation seal's size)
ALTER TABLE notice_signatures ADD COLUMN IF NOT EXISTS seal_image  text;                               -- personal seal, data: URL
ALTER TABLE notice_signatures ADD COLUMN IF NOT EXISTS seal_height numeric(4,1);   -- mm; empty = standard size
ALTER TABLE notice_signatures ADD COLUMN IF NOT EXISTS show_text   boolean NOT NULL DEFAULT true;      -- print designation / name / place as text too
