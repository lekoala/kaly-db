INSERT INTO authors (id, email, name) VALUES
  (1, 'alice@example.test', 'Alice'),
  (2, 'bruno@example.test', 'Bruno');

INSERT INTO posts (id, author_id, slug, title, status, metadata, rating, published_at, last_edited_at) VALUES
  (1, 1, 'hello-kaly', 'Hello Kaly', 'published', '{"featured":true}', '9.50', '2026-01-02 03:04:05+00:00', '2026-01-02 03:04:05+00:00'),
  (2, 1, 'draft-notes', 'Draft notes', 'draft', '{}', '0.00', NULL, '2026-01-03 03:04:05+00:00');
