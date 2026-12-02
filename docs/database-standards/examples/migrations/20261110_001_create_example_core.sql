-- EXAMPLE ONLY: PostgreSQL 15+. Execute only in an isolated, disposable test DB.
-- No roles, RLS or production authorization are configured.
BEGIN;

CREATE SCHEMA IF NOT EXISTS app;

CREATE TABLE app.tenants (
    id uuid NOT NULL DEFAULT gen_random_uuid(),
    code text NOT NULL,
    name text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT pk_tenants PRIMARY KEY (id),
    CONSTRAINT uq_tenants_code UNIQUE (code),
    CONSTRAINT ck_tenants_code CHECK (code ~ '^[a-z][a-z0-9_]*$'),
    CONSTRAINT ck_tenants_name_not_blank CHECK (length(btrim(name)) > 0)
);

CREATE TABLE app.customers (
    id uuid NOT NULL DEFAULT gen_random_uuid(),
    tenant_id uuid NOT NULL,
    email text NOT NULL,
    full_name text NOT NULL,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT pk_customers PRIMARY KEY (id),
    CONSTRAINT fk_customers_tenant_id FOREIGN KEY (tenant_id)
        REFERENCES app.tenants (id) ON DELETE RESTRICT,
    CONSTRAINT uq_customers_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT uq_customers_tenant_id_email UNIQUE (tenant_id, email),
    CONSTRAINT ck_customers_email_not_blank CHECK (length(btrim(email)) > 0),
    CONSTRAINT ck_customers_full_name_not_blank CHECK (length(btrim(full_name)) > 0)
);

-- If email case-insensitive uniqueness is required, replace the email
-- uniqueness strategy with an explicitly designed normalization/index rule.

COMMIT;
