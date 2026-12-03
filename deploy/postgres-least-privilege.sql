-- SEDERG_PAY — PostgreSQL least-privilege template
--
-- Goal: separate schema migrations from the runtime role and remove
-- SUPERUSER/CREATEDB/CREATEROLE from the role used by the application.
--
-- Do NOT run this directly against production without:
--   1. a tested backup/restore,
--   2. a staging rehearsal with migrations + smoke tests,
--   3. a rollback plan (keep the old role and its password until stable).
--
-- Usage (run as a PostgreSQL superuser, e.g. the current sederg_app):
--   psql "postgresql://sederg_app@host/sederg_pay" \
--     -v db_name=sederg_pay \
--     -v runtime_role=sederg_runtime \
--     -v migrator_role=sederg_migrator \
--     -v runtime_password='REPLACE_WITH_STRONG_SECRET' \
--     -v migrator_password='REPLACE_WITH_STRONG_SECRET' \
--     -f deploy/postgres-least-privilege.sql
--
-- Then set SEDERG_DB_USER/SEDERG_DB_PASSWORD to the runtime role only after
-- staging verification. Migrations must use the migrator role.

\set ON_ERROR_STOP on

-- Create roles without administrative attributes. Idempotent: rerunning only
-- updates the password and re-asserts the safe attributes.
SELECT format(
  'CREATE ROLE %I LOGIN PASSWORD %L NOSUPERUSER NOCREATEDB NOCREATEROLE',
  :'runtime_role', :'runtime_password'
)
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'runtime_role')
\gexec

SELECT format(
  'ALTER ROLE %I LOGIN PASSWORD %L NOSUPERUSER NOCREATEDB NOCREATEROLE',
  :'runtime_role', :'runtime_password'
)
WHERE EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'runtime_role')
\gexec

SELECT format(
  'CREATE ROLE %I LOGIN PASSWORD %L NOSUPERUSER NOCREATEDB NOCREATEROLE',
  :'migrator_role', :'migrator_password'
)
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'migrator_role')
\gexec

SELECT format(
  'ALTER ROLE %I LOGIN PASSWORD %L NOSUPERUSER NOCREATEDB NOCREATEROLE',
  :'migrator_role', :'migrator_password'
)
WHERE EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'migrator_role')
\gexec

-- Runtime: connect, read/write data, use sequences and call functions.
-- It deliberately receives no CREATE on the schema, so it cannot run DDL.
GRANT CONNECT ON DATABASE :"db_name" TO :"runtime_role";
GRANT USAGE ON SCHEMA public TO :"runtime_role";
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO :"runtime_role";
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO :"runtime_role";
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO :"runtime_role";
REVOKE CREATE ON SCHEMA public FROM :"runtime_role";

-- Migrator: owns DDL and can create objects in the schema.
GRANT CONNECT ON DATABASE :"db_name" TO :"migrator_role";
GRANT USAGE, CREATE ON SCHEMA public TO :"migrator_role";
-- Required for FK migrations against tables not owned by migrator (legacy owner).
GRANT REFERENCES ON ALL TABLES IN SCHEMA public TO :"migrator_role";

-- Future objects created by the migrator inherit runtime DML grants.
ALTER DEFAULT PRIVILEGES FOR ROLE :"migrator_role" IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO :"runtime_role";
ALTER DEFAULT PRIVILEGES FOR ROLE :"migrator_role" IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO :"runtime_role";
ALTER DEFAULT PRIVILEGES FOR ROLE :"migrator_role" IN SCHEMA public
    GRANT EXECUTE ON FUNCTIONS TO :"runtime_role";

-- Yii2 migration history table must be writable by the migrator role.
-- Safe to run repeatedly.
SELECT format('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.migration TO %I', :'migrator_role')
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'migration')
\gexec
SELECT format('ALTER TABLE public.migration OWNER TO %I', :'migrator_role')
WHERE EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'migration')
\gexec

-- NOTE: existing tables remain owned by the current role. Future migrations
-- that ALTER those tables must run as the owner (or ownership must be
-- transferred in a planned maintenance window). Ownership transfer is
-- intentionally NOT automated here because it takes locks and needs rehearsal.
--
-- Example, only after a tested backup and a maintenance window:
--   ALTER TABLE public.<table> OWNER TO sederg_migrator;
--   ALTER SEQUENCE public.<sequence> OWNER TO sederg_migrator;

-- Verification: runtime must show rolsuper/rolcreatedb/rolcreaterole = false.
SELECT rolname, rolsuper, rolcreatedb, rolcreaterole, rolcanlogin
FROM pg_roles
WHERE rolname IN (:'runtime_role', :'migrator_role')
ORDER BY rolname;

-- Optional sanity checks after switching the app to the runtime role:
--   SELECT current_user, current_database();
--   SELECT has_schema_privilege(current_user, 'public', 'CREATE'); -- expect false
--   SELECT has_table_privilege(current_user, 'users', 'SELECT');   -- expect true
