# AI Database Review Report — [date]

- **Project:** [name]
- **Input documents / SQL:** [paths and versions]
- **PostgreSQL version:** [exact / NEEDS_EVIDENCE]
- **Review scope:** [schema/migrations/RLS/queries]
- **Execution:** STATIC REVIEW ONLY unless real test evidence is attached and attributed

## A. Executive summary

[Up to eight lines; split confirmed facts from uncertainty.]

## B. Findings

| # | Severity | Object | Evidence / classification | Impact | Recommended change | Validation |
|---|---|---|---|---|---|---|
| 1 | HIGH | `app.orders` | VERIFIED: [file/SQL] | [impact] | [change] | [test] |
| 2 | MEDIUM | [object] | NEEDS_EVIDENCE: [missing] | [risk] | [investigate] | [measurement] |

## C. Proposed SQL (not executed)

```sql
-- Review-only proposal. Requires human review and migration tool adaptation.
-- [SQL diff here]
```

## D. Tests / benchmark evidence required

- [ ] [unit/integration/transaction/privilege test]
- [ ] [EXPLAIN before/after with representative data]

## E. Migration risk / deployment / recovery

[Locks, SQL transaction limitations, expansion phases, backups, abort triggers.]

## F. Assumptions / unresolved questions

- **ASSUMPTION:** [statement requiring confirmation]
- **NEEDS_EVIDENCE:** [fact or measurement unavailable]

## G. Acceptance checklist

| Check | PASS / FAIL / NEEDS_EVIDENCE | Evidence |
|---|---|---|
| Naming and consistency | NEEDS_EVIDENCE | [link] |
| PK/FK/UNIQUE/CHECK | NEEDS_EVIDENCE | [link] |
| Access and tenant isolation | NEEDS_EVIDENCE | [link] |
| Query/index justification | NEEDS_EVIDENCE | [link] |
| Deployment and recovery | NEEDS_EVIDENCE | [link] |

**Human reviewer decision:** [pending / approved / rejected]
