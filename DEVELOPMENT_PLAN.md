# HIDES ERP completion plan

Updated 08 December 2026. Stack: Laravel/PHP 8.5, PostgreSQL, React/TypeScript. Working release 0.5 on `develop`.

## Delivered operating scope

- [x] Company onboarding, settings, reference masters, six system roles and custom permissions.
- [x] Strict single-warehouse access for non-Super-Admins; combined views restricted to `company.manage`.
- [x] Supplier pickups, drivers/vehicles, flexible buying bases, partial receiving and traceable raw stock.
- [x] Consumables, processing/WIP, batch outputs, actual costs, labour, losses and approvals.
- [x] Stock reservations, multi-batch container packing, transfers, counts, reweighs, losses and source-based returns.
- [x] Confirmed sales, single-warehouse containers, dispatch/delivery recognition, receipts, refunds and realized FX.
- [x] Supplier matching, credits, settlements/refunds and exact shared-bill allocations.
- [x] Attendance, bulk shift/piece-work sheets, wage rates, advances, payroll runs/deductions and payslips.
- [x] Balanced append-only journals, locks, reversals, trial balance and inventory reconciliation.
- [x] Shipment evidence/checklists, private downloads and commercial PDF/XLSX documents.
- [x] User administration, session revocation, optional-local/enforced-production MFA and password reset source.
- [x] Responsive fast workflows, smart defaults, inline master quick-add, batch selection and manual batch lookup.
- [x] Simple Find batch field; camera setup removed at the user’s request.
- [x] Print assets compatible with production CSP; configurable sheet/64 × 80 mm thermal layout.
- [x] CSV/XLSX import templates, preview/validation, atomic confirmation and duplicate prevention for suppliers, vehicles, employees and non-controlled opening accounts.
- [x] Warehouse-scoped HR login choices and prevention of cross-warehouse employee/login links.
- [x] Device drafts, scoped alerts, backup/restore tools and deployment configuration checks.
- [x] Docker build exclusions for private files/runtime secrets, upload-size alignment, PostgreSQL client tools, scheduler and queue worker services.
- [x] CI definitions for PostgreSQL, build/audit/QR checks, expanded Chromium journeys and disposable Compose smoke verification.

## Evidence: distinguish historical baseline from this continuation

| Gate | Recorded baseline (`3d29b61`) | Current continuation |
|---|---|---|
| PostgreSQL suite | 77 passed, 1,058 assertions | Full run blocked: test databases/admin role unavailable; new cluster init denied shared memory |
| Backend isolated SQLite | Earlier source verified | 79 passed, 1,101 assertions; 5 PostgreSQL-only skips |
| PHP style | Passed | Passed |
| React TypeScript/build | Passed | Passed, Vite 7.3.8 |
| QR image decoding | Labels existed | 4 tests passed using actual server labels and an independent decoder |
| Browser lifecycle | 1 passed | 5 DB-backed journeys defined; camera setup deliberately deferred |
| Dependency audits | Not recorded | npm and Composer report zero advisories after Vite/Laravel/Symfony fixes |
| Local migration | Earlier migrations applied | Additive data_imports migration applied; local database/schema/key check passes |
| Backup/restore | 75 tables, balanced, archive verified | New release restore rehearsal not executed here |
| Docker/remote CI | Pending | Definitions updated; Docker unavailable and no remote run claimed |

No application database was used for test fixtures. Only the additive migration and system-role seeding were applied locally. No production rollout, real email or Git push is claimed.

## Remaining launch acceptance actions

- [ ] Run current PostgreSQL tests and all five full Chromium journeys against disposable `_test` / `_e2e` databases with configured test-admin access.
- [ ] Verify actual thermal printer/handheld-scanner hardware. Camera scanning is deferred and is not a launch requirement.
- [ ] Run Docker Compose smoke and remote GitHub Actions for the new source.
- [ ] Supply production provider/domain, SMTP settings and an authorized reset recipient; verify a real reset and session revocation.
- [ ] Provision scheduler/worker processes, encrypted offsite retention and separate encryption-key custody; rehearse a current-release restore.
- [ ] Complete production HTTPS/security/accessibility/load review and approve actual business costing policy.
- [ ] Commit/push changes when this workspace permits `.git` writes.

## Conditional/deferred domain scope from the handoff

These are not marked complete or silently implemented with invented business/legal rules:

- Driver-specific pickup/delivery confirmations: requires stakeholder decision and restricted authorization policy.
- True offline queue and background synchronization: only if low-signal collection needs require it; current drafts require reviewed online posting.
- WPS/statutory payroll: requires country and bank specifications, followed by current professional verification.
- Formal supplier contracts, purchase orders, 3-way variance approval and positive stock-variance valuation.
- Sensitive HR attachments, real malware scanning, offsite object storage and embedded Unicode PDF fonts.
- Statutory tax/e-invoicing and authority clearance APIs: require applicable jurisdiction/provider contracts.

The original 24-module enterprise roadmap also includes broader financial statements, bank reconciliation, fleet maintenance, fixed assets and legal/tax features. Those remain domain expansion, not production-certified features of this operating release. See HANDOFF.md for the source scope and DEPLOYMENT.md for actionable launch requirements.
