CREATE VIEW published_posts AS
  SELECT p.id, p.slug, p.title, a.email AS author_email, p.published_at
  FROM posts p
  JOIN authors a ON a.id = p.author_id
  WHERE p.status = 'published';
