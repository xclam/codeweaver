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
| 8 | 2026 | Lot D: field removal is **blocked** in the POC with an explicit `UnsafeSchemaChangeException` | User arbitration (A1). CCT §7.3 requires a verified backup before any physical column drop; the backup infrastructure (§12) does not exist yet. Blocking satisfies the "destructive case blocked" acceptance proof; backups land in a later lot. |
| 9 | 2026 | Lot D: type changes are gated by a whitelist of safe widenings (`string→text/longtext`, `text→longtext`, `smallInteger→integer→bigInteger→unsignedBigInteger`); NOT-NULL tightening, VARCHAR shrink and enum value changes are blocked | User arbitration (A2), CCT §7.3 "blocage si perte potentielle non arbitrée". |
| 10 | 2026 | Lot D: `builder_compilations` (schema/layout/compiler hashes) is postponed to Lot E (Idempotence) | User arbitration (A3): keeps Lot D scoped to differential migrations + journal. |
| 11 | 2026 | The "compiled schema" reference state is stored as `storage/codeweaver/schemas/versions/{uuid}.schema.compiled.json`, written by `markCompiled()` | CCT §7.1 compares desired / compiled / real states. Draft saves must not move the reference; only successful compilations do. Legacy entities compiled before field UUIDs fall back to a by-column-name diff against the live database (renames undetectable, conservative). |
| 12 | 2026 | Generated migration filenames use millisecond precision (`Y_m_d_Hisv`) | Discovered during Lot D: Laravel's Migrator caches resolved migration objects **by file path** (`Migrator::$requiredPathCache`). Two files with the same name in one process (e.g. fast test runs, or two compilations within the same second) silently execute stale code. Millisecond names also strengthen the immutability guard. |
| 13 | 2026 | Entity creation/editing through the Studio UI is out of the POC scope; the user covers it in their own test plan | User arbitration: the POC focuses on the risky structural parts (§15.3 lots A/B/D/E/F). The entity editor exists and keeps working, but its full QA is the user's test plan. |

## Open questions / pending decisions

- None currently blocking Lot D.
- Pending for later lots: `company_id` scoping of existing `builder_*` metadata beyond menus (views, exports — CCT §2.1), per-company role/permission variation semantics (pivot `company_user` has `is_default` but per-company roles land with Lot C/1B).
- Pending for later lots: verified backup strategy (CCT §12) that will unblock physical field removal; `builder_compilations` hashes land with Lot E; legacy pre-UUID schemas cannot detect renames (conservative block) until recompiled once.
