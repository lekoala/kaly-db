INSERT INTO authors (id, email, name, created_at) VALUES
  (1, 'alice@example.test', 'Alice', '2026-01-01 03:04:05+00:00'),
  (2, 'bruno@example.test', 'Bruno', '2026-01-01 03:04:05+00:00');

SELECT setval('authors_id_seq', 2, true);

INSERT INTO posts (id, author_id, slug, title, status, metadata, rating, published_at, updated_at) VALUES
  (1, 1, 'hello-kaly', 'Hello Kaly', 'published', '{"featured":true}'::jsonb, 9.50, '2026-01-02 03:04:05+00:00', '2026-01-02 03:04:05+00:00'),
  (2, 1, 'draft-notes', 'Draft notes', 'draft', '{}'::jsonb, 0.00, NULL, '2026-01-03 03:04:05+00:00');

SELECT setval('posts_id_seq', 2, true);
