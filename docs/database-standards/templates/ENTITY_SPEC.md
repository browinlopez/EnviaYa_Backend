# Entity Specification — [entity_name]

- **Purpose / domain:** [business meaning]
- **Table / schema:** `app.[plural_table]`
- **Owner:** [team]
- **Lifecycle / states:** [transitions, retention]
- **Primary key:** [type, reason]
- **Tenant scope:** [global / tenant_id / per-database]
- **Expected volume:** [estimate vs observed; source]

## Columns

| Column | Type | Nullable | Default | Business rule / PII |
|---|---|---|---|---|
| `id` | `uuid` | no | `gen_random_uuid()` | Primary identity |
| [name] | [type] | [yes/no] | [default] | [rule] |

## Relationships / constraints

| Relation | FK | Cardinality | Delete behavior | Why |
|---|---|---|---|---|
| [parent] | [column] | [1:N] | [RESTRICT] | [requirement] |

- **Natural/candidate unique keys:** [list]
- **Checks and invariants:** [list]
- **Derived columns / source of truth:** [explain]
- **Audit/history needs:** [explain]

## Access and queries

| Role | Read | Create | Update | Delete | Scope |
|---|---|---|---|---|---|
| [role] | [yes/no] | [yes/no] | [yes/no] | [yes/no] | [tenant / own] |

- **Critical queries / filters / order:** [SQL or use cases]
- **Candidate indexes:** [query → index → cost]
- **PII / retention / deletion policy:** [details]

## Verification

- [ ] Valid/invalid insert
- [ ] Duplicate constraints
- [ ] FK exists and rejects orphans
- [ ] Deletion/update behavior
- [ ] Concurrency where relevant
- [ ] Cross-tenant negative tests where relevant
- [ ] Query explain with representative data if critical

- **Migration ID:** [file]
- **ADR:** [link]
- **Open questions:** [NEEDS_EVIDENCE items]
