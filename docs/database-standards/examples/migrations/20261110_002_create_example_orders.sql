-- EXAMPLE ONLY: Requires 20261110_001_create_example_core.sql.
-- Compound FK prevents order rows from referencing customers of another tenant.
BEGIN;

CREATE TABLE app.orders (
    id uuid NOT NULL DEFAULT gen_random_uuid(),
    tenant_id uuid NOT NULL,
    customer_id uuid NOT NULL,
    status text NOT NULL DEFAULT 'pending',
    total_amount numeric(18, 2) NOT NULL DEFAULT 0,
    currency_code varchar(3) NOT NULL DEFAULT 'COP',
    created_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT pk_orders PRIMARY KEY (id),
    CONSTRAINT fk_orders_tenant_id FOREIGN KEY (tenant_id)
        REFERENCES app.tenants (id) ON DELETE RESTRICT,
    CONSTRAINT fk_orders_tenant_id_customer_id FOREIGN KEY (tenant_id, customer_id)
        REFERENCES app.customers (tenant_id, id) ON DELETE RESTRICT,
    CONSTRAINT ck_orders_status CHECK (status IN ('pending', 'paid', 'cancelled')),
    CONSTRAINT ck_orders_total_nonnegative CHECK (total_amount >= 0),
    CONSTRAINT ck_orders_currency_code CHECK (currency_code ~ '^[A-Z]{3}$')
);

-- This index supports a sample tenant/customer/date query; production index
-- selection requires representative query plans and write-cost evaluation.
CREATE INDEX idx_orders_tenant_customer_created_at_id
    ON app.orders (tenant_id, customer_id, created_at DESC, id DESC);

COMMIT;
