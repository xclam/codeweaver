# DECISIONS.md — CodeWeaver decisions register

Reference: CodeWeaver Studio — Cahier des charges technique consolidé V1.7 (the "CCT").
Per CCT §15.1, every decision taken after a clarification or an arbitration is recorded here.

| # | Date | Decision | Rationale / arbitration |
|---|------|----------|--------------------------|
| 1 | 2026 | Test standard: PHPUnit | Existing repository uses PHPUnit; CCT §0.2 allows either, one standard only. |
| 2 | 2026 | Lot order follows CCT §15.3 (A → F) | User arbitration: the "Design V1.7 shell" priority suggested in-session is postponed; UI redesign happens in Phase 2 (CCT §14), after the POC lots. |
| 3 | 2026 | PR #4 (auth suite) merged as-is; §3.2 compliance fixes deferred to a dedicated pass | User arbitration. Known gaps to fix later: OTP codes stored with server-key HMAC (currently plain SHA-256), rate limiting per IP and per e-mail, `must_change_password` flag on temp passwords, login audit journaling. |
| 4 | 2026 | Tenant-aware queries without an established CompanyContext throw `CompanyContextRequired` | CCT §2.2: "Sans CompanyContext, les accès métier échouent par défaut." Explicit escape hatches: `CompanyContext::runAsSystem()` and `Model::withoutCompanyScoping()` for audited system operations. |
| 5 | 2026 | Company switching goes through a POST endpoint that verifies membership server-side | CCT §2.2: a browser-supplied company id never establishes context by itself. |
| 6 | 2026 | `weave:init` creates the default company and attaches admin-role users to it | CCT §3.1: init creates the initial admin account and the default company. Idempotent. |
| 7 | 2026 | POC test database: SQLite for the fast suite; MySQL 8 CI job provided in `.github/workflows/tests.yml` | CCT §0.2/§15.5: SQLite accelerates tests but MySQL remains the migration/isolation reference — the CI runs both. Local sandbox cannot host MySQL; CI execution is verified on GitHub. |

## Open questions / pending decisions

- None currently blocking Lot B.
- Pending for later lots: `company_id` scoping of existing `builder_*` metadata beyond menus (views, exports — CCT §2.1), per-company role/permission variation semantics (pivot `company_user` has `is_default` but per-company roles land with Lot C/1B).
