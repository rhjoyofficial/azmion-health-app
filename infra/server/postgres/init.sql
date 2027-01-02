-- Runs once, when the volume of the database is made. Like infra/local/postgres/init.sql, without the database of the tests.
CREATE EXTENSION IF NOT EXISTS btree_gist;
CREATE EXTENSION IF NOT EXISTS pg_trgm;
