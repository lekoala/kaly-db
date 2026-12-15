-- Intentionally includes generic timestamps, defaults and an update trigger as
-- schema-object coverage for migration/catalog tooling evidence. This fixture is
-- not application modeling guidance; see docs/persistence.md.
CREATE EXTENSION IF NOT EXISTS btree_gist;

CREATE TYPE post_status AS ENUM ('draft', 'published', 'archived');

CREATE TABLE authors (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  email text NOT NULL UNIQUE,
  name text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE posts (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  author_id bigint NOT NULL REFERENCES authors(id) ON DELETE CASCADE,
  status post_status NOT NULL DEFAULT 'draft',
  slug text NOT NULL,
  title text NOT NULL,
  body text NOT NULL,
  metadata jsonb NOT NULL DEFAULT '{}'::jsonb,
  rating numeric(10,2) NOT NULL DEFAULT 0,
  published_at timestamptz NULL,
  updated_at timestamptz NOT NULL DEFAULT now(),
  visible_during tstzrange NULL,
  search tsvector GENERATED ALWAYS AS (to_tsvector('english', title || ' ' || body)) STORED,
  CONSTRAINT posts_author_slug_unique UNIQUE NULLS NOT DISTINCT (author_id, slug)
);

ALTER TABLE posts ADD CONSTRAINT posts_no_overlap EXCLUDE USING gist (author_id WITH =, visible_during WITH &&);

CREATE INDEX idx_posts_author_published_at ON posts (author_id, published_at DESC NULLS LAST) INCLUDE (title);
CREATE INDEX idx_posts_metadata_gin ON posts USING gin (metadata);
CREATE INDEX idx_posts_lower_title ON posts (lower(title));
CREATE INDEX idx_posts_status_partial ON posts (status) WHERE status = 'published';

ALTER TABLE posts ENABLE ROW LEVEL SECURITY;
CREATE POLICY published_posts_visible ON posts AS PERMISSIVE FOR SELECT TO PUBLIC USING (status = 'published');

CREATE VIEW published_posts AS
  SELECT p.id, p.title, a.email AS author_email
  FROM posts p
  JOIN authors a ON a.id = p.author_id
  WHERE p.status = 'published';

CREATE FUNCTION touch_updated_at() RETURNS trigger AS $$
BEGIN
  NEW.updated_at = now();
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER posts_touch_updated_at
BEFORE UPDATE ON posts
FOR EACH ROW EXECUTE FUNCTION touch_updated_at();
