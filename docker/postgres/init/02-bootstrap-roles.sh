#!/bin/sh
# Cree (ou met a jour) les roles et comptes de connexion SecureBank. IDEMPOTENT.
#
#   securebank_migrator (NOLOGIN)  proprietaire du schema et des tables (DDL)
#   securebank_app      (NOLOGIN)  DML limite ; sans UPDATE/DELETE/TRUNCATE sur les tables append-only
#   securebank_migrator_login      compte de connexion des migrations (IN ROLE securebank_migrator)
#   securebank_app_login           compte de connexion du runtime (NOSUPERUSER, NOCREATEDB, NOCREATEROLE)
#
# Usages
#   - Premier demarrage d'un volume : execute automatiquement par l'image postgres.
#   - Cluster existant (le volume n'est pas rejoue) :  make db-bootstrap
#       = docker compose exec -T postgres sh /docker-entrypoint-initdb.d/02-bootstrap-roles.sh
#   - CI / hote :  PGHOST=... PGPORT=... PGUSER=<superuser> PGPASSWORD=... sh docker/postgres/init/02-bootstrap-roles.sh
#
# Variables : DB_APP_PASSWORD et DB_MIGRATOR_PASSWORD (obligatoires, lues par psql via \getenv : jamais
# dans la ligne de commande), DB_APP_USERNAME / DB_MIGRATOR_USERNAME (defauts ci-dessus),
# BOOTSTRAP_DATABASES (defaut : "$POSTGRES_DB securebank_test"). Relancer re-applique les mots de passe (rotation)
# et adopte les objets existants (propriete reassignee au role migrateur).
set -eu

: "${DB_APP_PASSWORD:?DB_APP_PASSWORD manquant}"
: "${DB_MIGRATOR_PASSWORD:?DB_MIGRATOR_PASSWORD manquant}"
export DB_APP_USERNAME="${DB_APP_USERNAME:-securebank_app_login}"
export DB_MIGRATOR_USERNAME="${DB_MIGRATOR_USERNAME:-securebank_migrator_login}"
SUPERUSER="${POSTGRES_USER:-${PGUSER:-securebank}}"
DATABASES="${BOOTSTRAP_DATABASES:-${POSTGRES_DB:-securebank} securebank_test}"

# 1. Niveau cluster : roles, comptes, appartenance.
psql -v ON_ERROR_STOP=1 --username "$SUPERUSER" --dbname postgres <<'SQL'
\getenv app_login DB_APP_USERNAME
\getenv app_pw DB_APP_PASSWORD
\getenv mig_login DB_MIGRATOR_USERNAME
\getenv mig_pw DB_MIGRATOR_PASSWORD

SELECT format('CREATE ROLE %I NOLOGIN', r) FROM (VALUES ('securebank_migrator'), ('securebank_app')) v(r)
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = r) \gexec
ALTER ROLE securebank_migrator NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;
ALTER ROLE securebank_app NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;

SELECT format('CREATE ROLE %I LOGIN', :'app_login') WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'app_login') \gexec
SELECT format('CREATE ROLE %I LOGIN', :'mig_login') WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'mig_login') \gexec
SELECT format('ALTER ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD %L', :'app_login', :'app_pw') \gexec
SELECT format('ALTER ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD %L', :'mig_login', :'mig_pw') \gexec
SELECT format('GRANT securebank_app TO %I', :'app_login') \gexec
SELECT format('GRANT securebank_migrator TO %I', :'mig_login') \gexec
-- Les objets crees par le compte migrateur appartiennent au role securebank_migrator (et non au compte de connexion).
SELECT format('ALTER ROLE %I SET role = securebank_migrator', :'mig_login') \gexec
SQL

# 2. Niveau base : proprietes, privileges par defaut, adoption des objets existants.
for db in $DATABASES; do
    echo "securebank bootstrap : base ${db}"
    psql -v ON_ERROR_STOP=1 --username "$SUPERUSER" --dbname "$db" -v "db=${db}" <<'SQL'
REVOKE ALL ON DATABASE :"db" FROM PUBLIC;
GRANT CONNECT ON DATABASE :"db" TO securebank_app, securebank_migrator;

ALTER SCHEMA public OWNER TO securebank_migrator;
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO securebank_app;

-- Adopte les objets crees auparavant par un autre proprietaire (ex. superuser sur un volume existant).
DO $$
DECLARE o record;
BEGIN
    FOR o IN
        SELECT c.oid, c.relname, c.relkind FROM pg_class c
        WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p', 'v', 'm', 'S')
          AND pg_get_userbyid(c.relowner) <> 'securebank_migrator'
          AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.objid = c.oid AND d.classid = 'pg_class'::regclass AND d.deptype IN ('a', 'i'))
    LOOP
        EXECUTE format('ALTER %s %I.%I OWNER TO securebank_migrator',
            CASE o.relkind WHEN 'S' THEN 'SEQUENCE' WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW' ELSE 'TABLE' END,
            'public', o.relname);
    END LOOP;
    FOR o IN
        SELECT p.oid::regprocedure AS sig FROM pg_proc p
        WHERE p.pronamespace = 'public'::regnamespace AND pg_get_userbyid(p.proowner) <> 'securebank_migrator'
    LOOP
        EXECUTE format('ALTER FUNCTION %s OWNER TO securebank_migrator', o.sig);
    END LOOP;
END $$;

ALTER DEFAULT PRIVILEGES FOR ROLE securebank_migrator IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO securebank_app;
ALTER DEFAULT PRIVILEGES FOR ROLE securebank_migrator IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO securebank_app;
SQL
done
echo "securebank bootstrap : termine"
