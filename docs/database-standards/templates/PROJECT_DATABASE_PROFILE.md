# Project Database Profile

> Crear **una copia por proyecto** y completar antes de diseñar la BD. No modificar esta plantilla compartida para un caso específico.

- **Project:** [name]
- **Owner / reviewer:** [roles or team]
- **Project stage:** [MVP / growth / enterprise]
- **PostgreSQL version:** [exact, e.g. 16.x]
- **Deployment / hosting:** [self-hosted / managed / cloud]
- **Framework / ORM:** [Laravel / Prisma / Django / etc.]
- **Migration tool and version:** [tool]
- **PostgREST:** [yes/no; version if yes]
- **Extensions approved:** [list with versions, if any]
- **Schema strategy:** [public / app + api / other]
- **ID strategy:** [uuid / bigint / mixed with ADR]
- **Multi-tenancy:** [none / shared tenant_id / schema per tenant / DB per tenant]
- **Authentication model:** [API-owned tokens / JWT roles / other]
- **Authorization model:** [backend / DB privileges + RLS / hybrid]
- **Environments:** [local / CI / staging / production]
- **Production data sensitivity:** [public / internal / personal / regulated]
- **Compliance / retention:** [business/legal requirements; do not guess]
- **Expected workload:** [estimated rows, reads/s, writes/s; mark estimates]
- **Critical transactions and queries:** [references]
- **Backup method:** [provider/pg_dump/PITR/etc.]
- **RPO target:** [target or NEEDS_EVIDENCE]
- **RTO target:** [target or NEEDS_EVIDENCE]
- **Availability constraints:** [windows, downtime tolerance]
- **SQL formatting and linting:** [tools; no tooling assumed by standard]
- **Owners of decisions / ADR path:** [path]

## Project-specific conventions (only approved exceptions)

| Standard rule | Exception | Reason | ADR | Review date |
|---|---|---|---|---|
| [rule] | [exception] | [why] | [link] | [date] |

## Questions to resolve before implementation

- [ ] Business invariants and deletion semantics approved.
- [ ] Access roles, tenant isolation and PII classification known.
- [ ] Migration and rollback/recovery tool chosen.
- [ ] Critical query patterns available or explicitly estimated.
