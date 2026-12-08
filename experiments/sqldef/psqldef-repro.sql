CREATE EXTENSION IF NOT EXISTS btree_gist;

CREATE TABLE reservations (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  room bigint NOT NULL,
  visible_during tstzrange NOT NULL,
  status text NOT NULL,
  CONSTRAINT reservations_no_overlap EXCLUDE USING gist (room WITH =, visible_during WITH &&) WHERE (status = 'published')
);

CREATE TABLE documents (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  title text NOT NULL,
  search tsvector GENERATED ALWAYS AS (to_tsvector('english', title)) STORED
);
