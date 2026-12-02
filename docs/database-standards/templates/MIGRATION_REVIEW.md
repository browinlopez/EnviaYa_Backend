# Migration Review — [migration_id]

- **Project / version:** [name] / PostgreSQL [version]
- **Ticket / author / reviewer:** [links/names]
- **Deploy environment:** [staging / production]
- **Migration runner:** [Laravel / Flyway / other]
- **Change classification:** [additive / data backfill / destructive]
- **Status:** proposed / approved / applied / reverted / recovered

## Scope and DDL

[Exact diff/links; objects affected, data and consumers.]

## Compatibility and data

- **Existing code compatibility:** [old/new version overlap]
- **Data migration/backfill:** [batch, idempotency, validation]
- **Constraints/tenant isolation:** [checks, FK, uniqueness]
- **API impacts:** [PostgREST/ORM/client versions]

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock/rewrite | [source] | [plan] |
| Long-running operation | [estimate] | [batch/timeout] |
| Index growth | [estimate] | [measure] |
| Replication/WAL | [estimate] | [monitor] |

## Verification

- [ ] Applied from empty database in CI
- [ ] Applied on pre-migration representative dataset
- [ ] Positive/negative integrity tests pass
- [ ] Roles/RLS and cross-tenant tests pass if applicable
- [ ] Key queries checked if affected
- [ ] Backup/restoration path known
- [ ] Roll-forward/rollback plan documented

## Deployment & recovery

1. Preflight: [backup check, deploy order, environment]
2. Apply: [runner, transaction boundaries, index concurrent handling]
3. Postflight: [counts, smoke tests, monitoring]
4. Failure response: [stop conditions, restore/revert]

**Human approval:** [owner / time]
