-- Crea los roles y una base V3; lo corre el superusuario y se puede repetir sin romper nada.
-- Uso: psql -X -v ON_ERROR_STOP=1 -v base=… -v migrador=… -v migrador_clave=… -v runtime=… -v runtime_clave=… -f aprovisionar.sql
-- Opcional: -v respaldo=… -v respaldo_clave=… crea el rol de solo lectura del respaldo nocturno.
-- Opcional: -v restauracion=… -v restauracion_clave=… crea el rol de la prueba mensual de restauración.
-- El dueño (migrador) aplica las migraciones; la app (runtime) solo usa lo que le conceden.
SET client_min_messages = warning;
SELECT format('CREATE ROLE %I LOGIN', :'migrador')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'migrador') \gexec
SELECT format('ALTER ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD %L', :'migrador', :'migrador_clave') \gexec

SELECT format('CREATE ROLE %I LOGIN', :'runtime')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'runtime') \gexec
SELECT format('ALTER ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD %L', :'runtime', :'runtime_clave') \gexec

-- La app lee la auditoría solo por la vista del panel: el permiso va a este rol sin login, no al runtime.
SELECT 'CREATE ROLE vecipaya_lector_auditoria NOLOGIN'
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vecipaya_lector_auditoria') \gexec
SELECT format('GRANT vecipaya_lector_auditoria TO %I', :'runtime')
WHERE NOT pg_has_role(:'runtime', 'vecipaya_lector_auditoria', 'MEMBER') \gexec

SELECT format('CREATE DATABASE %I OWNER %I ENCODING %L TEMPLATE template0', :'base', :'migrador', 'UTF8')
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'base') \gexec
SELECT format('ALTER DATABASE %I SET timezone TO %L', :'base', 'UTC') \gexec
SELECT format('REVOKE ALL ON DATABASE %I FROM PUBLIC', :'base') \gexec
SELECT format('GRANT CONNECT ON DATABASE %I TO %I', :'base', :'runtime') \gexec

\if :{?respaldo}
SELECT format('CREATE ROLE %I LOGIN', :'respaldo')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'respaldo') \gexec
SELECT format('ALTER ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD %L', :'respaldo', :'respaldo_clave') \gexec
SELECT format('GRANT CONNECT ON DATABASE %I TO %I', :'base', :'respaldo') \gexec
\endif

\if :{?restauracion}
-- Crea y borra solo sus bases desechables; restaura sin dueños ni permisos y no entra a la base viva.
SELECT format('CREATE ROLE %I LOGIN', :'restauracion')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'restauracion') \gexec
SELECT format('ALTER ROLE %I LOGIN NOSUPERUSER CREATEDB NOCREATEROLE PASSWORD %L', :'restauracion', :'restauracion_clave') \gexec
\endif

\connect :base
SET client_min_messages = warning;
-- Los esquemas nacen del dueño antes de migrar: Laravel guarda su tabla `migrations` en `app`.
SELECT format('CREATE SCHEMA IF NOT EXISTS app AUTHORIZATION %I', :'migrador') \gexec
SELECT format('CREATE SCHEMA IF NOT EXISTS audit AUTHORIZATION %I', :'migrador') \gexec

\if :{?respaldo}
-- pg_dump lee todo: lo que ya existe y, por los privilegios por defecto, lo que creen las migraciones.
SELECT format('GRANT USAGE ON SCHEMA app, audit TO %I', :'respaldo') \gexec
SELECT format('GRANT SELECT ON ALL TABLES IN SCHEMA app, audit TO %I', :'respaldo') \gexec
SELECT format('GRANT SELECT ON ALL SEQUENCES IN SCHEMA app, audit TO %I', :'respaldo') \gexec
SELECT format('ALTER DEFAULT PRIVILEGES FOR ROLE %I IN SCHEMA app, audit GRANT SELECT ON TABLES TO %I',
    :'migrador', :'respaldo') \gexec
SELECT format('ALTER DEFAULT PRIVILEGES FOR ROLE %I IN SCHEMA app, audit GRANT SELECT ON SEQUENCES TO %I',
    :'migrador', :'respaldo') \gexec
\endif
