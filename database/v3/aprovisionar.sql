-- Crea los roles y una base V3; lo corre el superusuario y se puede repetir sin romper nada.
-- Uso: psql -X -v ON_ERROR_STOP=1 -v base=… -v migrador=… -v migrador_clave=… -v runtime=… -v runtime_clave=… -f aprovisionar.sql
-- El dueño (migrador) aplica las migraciones; la app (runtime) solo usa lo que le conceden.
SET client_min_messages = warning;
SELECT format('CREATE ROLE %I LOGIN', :'migrador')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'migrador') \gexec
SELECT format('ALTER ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD %L', :'migrador', :'migrador_clave') \gexec

SELECT format('CREATE ROLE %I LOGIN', :'runtime')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'runtime') \gexec
SELECT format('ALTER ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD %L', :'runtime', :'runtime_clave') \gexec

SELECT format('CREATE DATABASE %I OWNER %I ENCODING %L TEMPLATE template0', :'base', :'migrador', 'UTF8')
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'base') \gexec
SELECT format('ALTER DATABASE %I SET timezone TO %L', :'base', 'UTC') \gexec
SELECT format('REVOKE ALL ON DATABASE %I FROM PUBLIC', :'base') \gexec
SELECT format('GRANT CONNECT ON DATABASE %I TO %I', :'base', :'runtime') \gexec

\connect :base
SET client_min_messages = warning;
-- Los esquemas nacen del dueño antes de migrar: Laravel guarda su tabla `migrations` en `app`.
SELECT format('CREATE SCHEMA IF NOT EXISTS app AUTHORIZATION %I', :'migrador') \gexec
SELECT format('CREATE SCHEMA IF NOT EXISTS audit AUTHORIZATION %I', :'migrador') \gexec
