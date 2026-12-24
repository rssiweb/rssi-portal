-- Home page feed: comments, reactions and pinned posts.
-- Safe to run more than once.

-- Comments under posts (shown straight away; the writer or an admin can delete)
CREATE TABLE IF NOT EXISTS post_comments (
    id          BIGSERIAL PRIMARY KEY,
    event_id    INTEGER   NOT NULL,          -- events.event_id
    user_id     TEXT      NOT NULL,
    body        TEXT      NOT NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT NOW(),
    deleted_at  TIMESTAMP,
    deleted_by  TEXT
);
CREATE INDEX IF NOT EXISTS post_comments_event_idx ON post_comments (event_id, created_at);

-- Reactions: the existing likes table gets a reaction type (like, clap, love, celebrate).
-- Existing rows stay as 'like'. One reaction per person per post is kept by the code.
ALTER TABLE likes ADD COLUMN IF NOT EXISTS reaction   TEXT      NOT NULL DEFAULT 'like';
ALTER TABLE likes ADD COLUMN IF NOT EXISTS created_at TIMESTAMP DEFAULT NOW();
CREATE INDEX IF NOT EXISTS likes_event_idx ON likes (event_id);

-- Pinned announcements (admins)
ALTER TABLE events ADD COLUMN IF NOT EXISTS pinned_at TIMESTAMP;
ALTER TABLE events ADD COLUMN IF NOT EXISTS pinned_by TEXT;

-- Several photos and one video per post: [{"type":"image","url":"<Drive link>"}, ..., {"type":"video","src":"<player link>"}]
-- event_image_url keeps the first photo, so older pages still show it.
ALTER TABLE events ADD COLUMN IF NOT EXISTS media JSONB;

-- Replies to comments (one level, like Facebook): a reply points to the comment it answers
ALTER TABLE post_comments ADD COLUMN IF NOT EXISTS parent_id BIGINT;
CREATE INDEX IF NOT EXISTS post_comments_parent_idx ON post_comments (parent_id);

-- Likes on comments and replies (one per person per comment)
CREATE TABLE IF NOT EXISTS post_comment_likes (
    comment_id  BIGINT    NOT NULL,          -- post_comments.id
    user_id     TEXT      NOT NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT NOW(),
    PRIMARY KEY (comment_id, user_id)
);
-- Comments get the same reactions as posts (like, clap, love, celebrate)
ALTER TABLE post_comment_likes ADD COLUMN IF NOT EXISTS reaction TEXT NOT NULL DEFAULT 'like';

-- General updates are not linked to an event, so the event link must be allowed to be empty
ALTER TABLE events ALTER COLUMN event_name_id DROP NOT NULL;
