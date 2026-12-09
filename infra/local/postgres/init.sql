-- Runs once, when the database volume is first created.
-- Extensions the spec needs (spec/01 section 2): slot overlap and fuzzy search.
CREATE EXTENSION IF NOT EXISTS btree_gist;
CREATE EXTENSION IF NOT EXISTS pg_trgm;

-- Same extensions in template1, so the test databases Pest creates get them too.
\connect template1
CREATE EXTENSION IF NOT EXISTS btree_gist;
CREATE EXTENSION IF NOT EXISTS pg_trgm;
