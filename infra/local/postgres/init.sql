-- Runs once, when the database volume is first created.
-- Extensions the spec needs (spec/01 section 2): slot overlap and fuzzy search.
CREATE EXTENSION IF NOT EXISTS btree_gist;
CREATE EXTENSION IF NOT EXISTS pg_trgm;

-- Same extensions in template1, so every database made later (the test databases) gets them too.
\connect template1
CREATE EXTENSION IF NOT EXISTS btree_gist;
CREATE EXTENSION IF NOT EXISTS pg_trgm;

-- Database the tests use (phpunit.xml); made AFTER template1 has the extensions.
-- Pest in parallel makes biohealth_test_test_N copies of it.
CREATE DATABASE biohealth_test;
