-- Runs once, when the volume of the database is made: the account the app works with. Name and password come from the environment of the
-- container (compose.yaml), none stands here. A database that comes back from a copy brings its accounts along.
--
-- It reads and writes rows and owns nothing. So it cannot change a table, switch a trigger off (the locks of the audit log, the ledger and the
-- signed prescriptions), empty a table with TRUNCATE, or make an account.
\getenv runtime RUNTIME_USER
\getenv password RUNTIME_PASSWORD
CREATE ROLE :"runtime" LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD :'password';

REVOKE ALL ON DATABASE :"DBNAME" FROM PUBLIC;
-- TEMPORARY: the free times of a doctor are worked out in a table that is gone after the request (Doctors\Support\SlotRule).
GRANT CONNECT, TEMPORARY ON DATABASE :"DBNAME" TO :"runtime";
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO :"runtime";
-- What the migrations of this account (the owner) make from now on.
ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO :"runtime";
ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO :"runtime";
-- The nightly copy counts rows at a moment when nobody writes, and has to see the sessions of everybody for it (Foundation\Backups\QuietMoment).
-- It opens no table, but it is wider than it should be: it also shows the words of the queries that other sessions run just now. Package 25h
-- puts a function that only counts in its place.
GRANT pg_read_all_stats TO :"runtime";
