-- EXAMPLE TESTS ONLY. Requires the example migrations and a disposable DB.
-- All inserted test data rolls back on successful execution.
-- Stops in psql on errors if called with -v ON_ERROR_STOP=1.
BEGIN;

INSERT INTO app.tenants (id, code, name)
VALUES
    ('00000000-0000-4000-8000-000000000001', 'tenant_a', 'Tenant A'),
    ('00000000-0000-4000-8000-000000000002', 'tenant_b', 'Tenant B');

INSERT INTO app.customers (id, tenant_id, email, full_name)
VALUES
    ('00000000-0000-4000-8000-000000000101', '00000000-0000-4000-8000-000000000001', 'a@example.test', 'Customer A'),
    ('00000000-0000-4000-8000-000000000102', '00000000-0000-4000-8000-000000000002', 'b@example.test', 'Customer B');

INSERT INTO app.orders (id, tenant_id, customer_id, total_amount)
VALUES ('00000000-0000-4000-8000-000000000201',
        '00000000-0000-4000-8000-000000000001',
        '00000000-0000-4000-8000-000000000101', 100.00);

DO $test$
BEGIN
    -- Tenant A cannot point to a customer owned by Tenant B.
    BEGIN
        INSERT INTO app.orders (tenant_id, customer_id, total_amount)
        VALUES ('00000000-0000-4000-8000-000000000001',
                '00000000-0000-4000-8000-000000000102', 10.00);
        RAISE EXCEPTION 'FAIL: cross-tenant FK was accepted';
    EXCEPTION WHEN foreign_key_violation THEN
        RAISE NOTICE 'PASS: cross-tenant FK rejected';
    END;

    -- Duplicate email for the same tenant is rejected (case-sensitive demo).
    BEGIN
        INSERT INTO app.customers (tenant_id, email, full_name)
        VALUES ('00000000-0000-4000-8000-000000000001',
                'a@example.test', 'Duplicate A');
        RAISE EXCEPTION 'FAIL: duplicate tenant email was accepted';
    EXCEPTION WHEN unique_violation THEN
        RAISE NOTICE 'PASS: same-tenant duplicate email rejected';
    END;

    -- An invalid financial amount is rejected.
    BEGIN
        INSERT INTO app.orders (tenant_id, customer_id, total_amount)
        VALUES ('00000000-0000-4000-8000-000000000001',
                '00000000-0000-4000-8000-000000000101', -0.01);
        RAISE EXCEPTION 'FAIL: negative amount was accepted';
    EXCEPTION WHEN check_violation THEN
        RAISE NOTICE 'PASS: negative amount rejected';
    END;

    IF (SELECT count(*) FROM app.orders
        WHERE id = '00000000-0000-4000-8000-000000000201') <> 1 THEN
        RAISE EXCEPTION 'FAIL: valid order not found';
    END IF;

    RAISE NOTICE 'PASS: positive record remains valid';
END;
$test$;

ROLLBACK;
