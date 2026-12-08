-- Example query for a representative, nonproduction environment.
-- For small or empty demo tables the plan is not meaningful.
-- psql parameters can replace IDs in real testing.
EXPLAIN (ANALYZE, BUFFERS)
SELECT o.id, o.status, o.created_at
FROM app.orders AS o
WHERE o.tenant_id = '00000000-0000-4000-8000-000000000001'
  AND o.customer_id = '00000000-0000-4000-8000-000000000101'
ORDER BY o.created_at DESC, o.id DESC
LIMIT 25;
