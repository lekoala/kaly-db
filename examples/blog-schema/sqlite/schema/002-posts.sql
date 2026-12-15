CREATE TABLE posts (
  id INTEGER PRIMARY KEY NOT NULL,
  author_id INTEGER NOT NULL REFERENCES authors(id) ON DELETE CASCADE,
  slug TEXT NOT NULL UNIQUE,
  title TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'published', 'archived')),
  metadata TEXT NOT NULL DEFAULT '{}',
  rating TEXT NOT NULL DEFAULT '0.00',
  published_at TEXT NULL,
  last_edited_at TEXT NOT NULL
);

CREATE INDEX idx_posts_author_status ON posts (author_id, status);
CREATE INDEX idx_posts_published_at ON posts (published_at) WHERE status = 'published';
