# HIDES ERP development plan

Last updated: 07/12/2026. Required stack: Laravel, PostgreSQL, React with TypeScript. Architecture: modular monolith with same-origin session API. Source: user's 40-section master development prompt, with the user's explicit stack override.

Status vocabulary: **Implemented** = source and application tests exist, **Partial** = only the listed subset exists, **Pending** = not released. PostgreSQL/database constraint verification and browser end-to-end testing remain release gates even for implemented application features. No module is production-certified.

## Phase 1 — Foundation (implemented features; verification gates pending)

- [x] Laravel backend, React TypeScript frontend, separate source trees and lockfiles.
- [x] Architecture documentation, foundation relational migrations, compact ERD.
- [x] Secure first-owner CLI command; no default passwords or public registration.
- [x] Session auth, CSRF, login limits, session regeneration/logout and encrypted session storage.
- [x] Four seeded roles, server-enforced permission checks and company scoping.
- [x] Single-company onboarding, warehouse, AED base currency and Asia/Dubai settings.
- [x] Responsive navy/teal layout, breadcrumbs, mobile navigation, dark mode, record search/status filters and pagination.
- [x] Supplier, customer, vehicle, species, warehouse-location directories: create, edit, deactivate, list/search.
- [x] User creation, editing, activation/deactivation, protected last Owner, role selection and explicit session revocation; passwords never returned.
- [x] Configurable chart of accounts and protection of used/system account classifications.
- [x] Owner contributions, drawings, loans, repayments, operating expenses and manual journals.
- [x] Accounting service with bcmath, company posting lock, source idempotency, balanced entries and transaction rollback.
- [x] PostgreSQL constraints/triggers for balance, cross-company accounts and immutable journals/lines.
- [x] Reversals and irreversible accounting period locks; no delete API for posted records.
- [x] Database-backed financial dashboard and paginated journal/audit views.
- [x] Trial balance with dates and CSV export.
- [ ] Run PostgreSQL suite and concurrency tests on a permitted PostgreSQL host.
- [x] TOTP MFA enrollment/challenge, encrypted secrets, single-use recovery codes, privileged enrollment gate, password-broker reset and session version revocation.
- [ ] Verify delivery against the configured SMTP service before launch; local tests fake notifications and send no email.
- [x] Company-scoped custom roles and permission editing; protected default roles; separate master create/edit and financial CSV export permissions.
- [x] Editable company/warehouse settings, private re-encoded logo uploads, numbering formats with continuous counters, additional currencies and immutable dated reference exchange rates.
- [x] Configurable grades, conditions, units, payment methods, expense categories, countries, ports and shipping terms.
- [ ] Foreign-currency accounting, tax-code behavior and operational products/grades integration remain in their dependent phases.
- [x] Permission-scoped global search with keyboard shortcut, personal notification inbox/read state, focus-trapped dialogs with restoration and skip link.
- [ ] Comprehensive browser/accessibility review on desktop and mobile.
- [x] Added Chromium end-to-end test for MFA login → onboarding → capital posting → reversal → trial balance → global search → mobile navigation.
- [ ] Execute the browser suite on a host that permits HTTP listeners. Local execution was attempted and blocked before tests started.

## Modules from the master prompt

| # | Module | Status | Remaining work |
|---|---|---|---|
| 01 | Management dashboard | Partial | Operational KPIs and charts when underlying workflows exist; approvals and alerts |
| 02 | Company setup / master data | Partial | Settings, logo, reference classifications, numbering, currency/rate configuration implemented; operational products, tax codes, bank account configuration and full onboarding options remain |
| 03 | Owner capital | Partial | Contributions, drawings and loans implemented; startup assets, deposits, prepaid rent and equity statements pending |
| 04 | Slaughterhouses / suppliers | Partial | Directory implemented; contracts, supplier rates, locations under one supplier, ledger and quality performance pending |
| 05 | Collections | Partial | Multi-pickup driver trips and complete receiving implemented; scheduling/cancellation, photos, advanced scheduling and full offline use remain |
| 06 | Fleet | Partial | Vehicle directory implemented; driver assignments, odometer, fuel, maintenance, depreciation and cost allocation pending |
| 07 | Receiving | Partial | Complete-trip approved GRNs, discrepancies and raw lots implemented; advanced ownership/contracts remain |
| 08 | Quality inspection | Pending | Grade splits, defects, photos, approvals and quarantine |
| 09 | Preservation | Partial | Actual issues, WIP, labour/cost allocation, approved outputs, losses and lineage implemented; operational corrections and advanced procedures remain |
| 10 | Salt / consumables | Partial | Purchases, lots, balances, daily issues and reorder thresholds implemented; approved adjustments/counts and automatic alerts remain |
| 11 | Inventory | Partial | Immutable movements, actual stock, batch-specific costing, reservations, transfers and reconciliation implemented; positive variance valuation, complex disposal and camera integration remain |
| 12 | Locations / QR | Partial | Location directory implemented; configurable hierarchy, QR scanning and label printing pending |
| 13 | Purchases | Partial | Receipt invoice matching, supplier skin returns, credits, payments/refunds implemented; orders, contracts, invoice variances and advances remain |
| 14 | Customers | Partial | Directory implemented; credit controls, pricing, currency, destination ports and ledger pending |
| 15 | Sales | Partial | Confirmed sales, shipment allocation, transfer-of-control recognition and customer receipts implemented; quotes, proformas, invoices and returns remain |
| 16 | Exports / shipments | Partial | Single-warehouse containers, batch reservations, authorized dispatch/delivery, costs and contribution profit implemented; official documents, loading reports and full compliance workflow remain |
| 17 | Export documentation | Partial | Internal PDF/XLSX records, private evidence and required verified-document gate implemented; authority integrations and tax certification remain |
| 18 | Double-entry accounting | Partial | Core ledger, reversals, locking and trial balance implemented; document posting integrations, financial statements, year closing and reconciliation pending |
| 19 | Cash / bank / currency | Partial | AED cash/bank accounts and ledger postings implemented; transfers, bank import/reconciliation, allocations and FX pending |
| 20 | Expenses / petty cash | Partial | Direct paid AED expense posting implemented; approval workflow, receipts, advances, reimbursements and allocation pending |
| 21 | UAE tax | Pending | Configurable tax treatment/evidence, VAT reporting, corporate tax support, e-invoicing provider integration and professional verification |
| 22 | Employees / payroll | Partial | Employees, job rates, wages/payments, advances, attendance and leave implemented; statutory payroll/WPS, HR documents and legal entitlements remain; payroll runs and payslips implemented |
| 23 | Users / permissions | Partial | Default/custom roles, creation/edit/deactivation, session revocation and implemented-action permissions delivered; permissions for later operational actions arrive with those modules |
| 24 | Reports / notifications | Partial | Trial balance CSV, audit, global search and personal notifications implemented; operational/financial reports, PDF/XLSX, expiry/overdue automation and background generation pending |

## Revised operating-flow implementation — releases 0.3–0.4

User decisions: multiple separate warehouses; variable purchase arrangements; variable wages by job; containers are already sold and each belongs to exactly one warehouse; employee profiles/salaries are separate from login management.

- [x] Additive operations schema, warehouse access assignments and permission checks on reads/writes.
- [x] Warehouse creation/editing, locations and inter-warehouse stock transfers with balanced warehouse clearing entries.
- [x] Employee/driver records, optional login linking and snapshotted default/job-specific rates.
- [x] Multi-slaughterhouse collection trips, per-piece/kg/fixed/contract/free purchasing and complete-trip receiving with discrepancy reasons and approval.
- [x] Raw receiving lots, immutable stock movements, reservations, nonnegative stock and partial batch shipments.
- [x] Material definitions/lots, actual purchases, daily processing/packing/warehouse usage and nonnegative quantities.
- [x] Processing input/WIP/output, multiple finished-grade batches, normal/abnormal losses, approval and original supplier/driver lineage.
- [x] Trip/processing/container/warehouse costs and shared bill allocations that exactly equal the original bill total.
- [x] Wage accruals by monthly/day/hour/piece/kg/job, salary payments, advances/recovery and prevention of duplicate monthly salary jobs.
- [x] Attendance and leave records with audited corrections/decisions; no unimplemented statutory entitlement claims.
- [x] Confirmed customer sales with currency/rate snapshots, reservations and single-warehouse containers.
- [x] Dispatch/delivery recognition, in-transit inventory, customer advances/settlement, realized FX differences and final container closure.
- [x] Container contribution, warehouse P&L, company/unallocated activity separation and stock-to-ledger reconciliation.
- [x] Server-side cost redaction and protection of confidential employee/payroll records.
- [x] Functional React forms, detail views, warehouse filters, search and pagination for delivered operations.
- [x] Isolated lifecycle tests including partial shipment, warehouse restrictions, costing, salaries, allocations and reconciliation.
- [x] Extended browser test journey for collection → receiving → processing → confirmed sale → dispatch → warehouse profit; discovery passes.
- [ ] Apply the live PostgreSQL migration: attempted, blocked by sandbox connection denial. No live database changes were applied.
- [ ] Run PostgreSQL constraint/concurrency tests and the browser suite on a permitted host.
- [x] Partial GRNs, cumulative pickup closure, proportional fixed purchase/transport allocation and exact final residuals.
- [x] Approved skin and consumable counts/losses, stale-count protection, reweighs, supplier returns and container reservation cancellation.
- [x] Supplier invoice matching against skin receipts/unpaid consumable purchases, payments, return credits and supplier credit refunds without duplicate expenses.
- [x] Inspected delivered-customer returns, original dispatched-cost restoration, sales credits, customer refunds and realized FX rounding.
- [x] Payroll runs combining multiple employee earnings, explicit deductions, approval, cancellation of unposted drafts, PDF/XLSX payslip registers.
- [x] Private shipment PDF/image uploads, checksums, expiry/verification review, configurable required-document dispatch gates.
- [x] Commercial packing/proforma/invoice/credit-note PDFs, stock/profit PDF/XLSX, batch QR labels and scanner text entry.
- [x] Explicit user/company-scoped device drafts for collection/processing; production app-shell caching; no automatic offline posting.
- [x] Daily scoped operational alerts; backup command, opt-in backup schedule, isolated verification and restore-rehearsal scripts.
- [ ] Statutory payroll/WPS pending country and bank specification; SMTP delivery pending configured service/recipient.
- [ ] Full offline operation, positive stock-variance valuation, supplier contracts/invoice variances, malware scanning and offsite storage.
- [ ] Run physical QR scanner and PostgreSQL/browser/backup restore checks on a permitted host.
- [ ] Git commit/push: staging attempted; workspace denies .git/index.lock writes. Files are saved but remain untracked.

See docs/OPERATING_FLOW.md for the agreed business policy and docs/OPERATIONS_GUIDE.md for actual usage and limits.

## Phases 3–6

- [ ] Purchasing and customer commercial flows, invoice matching, returns and settlement allocations.
- [ ] Financial statements, bank/petty cash, fixed assets, depreciation, cash flow and ageing.
- [ ] Export orders, packing lists, containers, shipment contribution costing and compliance evidence verification.
- [ ] Historical currencies/FX rates; realized/unrealized gains and losses.
- [ ] Employee management, payroll, alerts, attachments and PWA/offline drafts.
- [ ] Complete normalized schema for remaining modules as each contract is implemented; do not present empty generic tables as completed workflows.
- [ ] Server-generated PDF documents, XLSX exports and QR labels.
- [ ] S3-compatible private documents, malware/size/type validation, retention and signed downloads.
- [ ] Full user lifecycle tests from company registration through export settlement and inventory/GL reconciliation.
- [ ] Security review, dependency audit, load/concurrency testing, backup automation and restore drill.
- [ ] Accountant approval of costing/revenue policies; current UAE tax/employment/export verification before production launch.
- [ ] HTTPS/UAE-region infrastructure provisioning and approved production deployment.

## Verification evidence

- React TypeScript production build passed locally.
- Backend suite: 69 tests passed, 922 assertions; 5 PostgreSQL integrity/concurrency/control-trigger tests skipped locally. The operations suite includes 28 passing tests and one PostgreSQL-only skipped test. Export tests validate literal spreadsheet cells and PDF cross-reference offsets.
- CI defines PostgreSQL 17 backend checks plus a separate PostgreSQL/Chromium browser job; remote execution is pending.
- No production business records created. No complete-ERP or production-readiness claim.
- Docker execution and PostgreSQL startup unavailable in current sandbox. Local HTTP binding is blocked (EPERM); E2E test discovery succeeds, but actual browser execution cannot start its backend web server.

## Developer environment note

The upstream Laravel skeleton requests Laravel Boost developer tooling. Its installation was attempted but the package is not cached and network downloads are blocked. Application dependencies installed successfully from cache; Boost setup remains pending and does not alter the business runtime.

## Phase 1 acceptance status

All changes remain in the authorized local repository; no production deployment or remote CI run was performed. Phase 1 implementation now includes the remaining security/admin/settings interfaces. Acceptance is still open until PostgreSQL integrity/concurrency checks, the browser journey/accessibility review, and configured SMTP delivery are verified. Operational source has since been extended for the revised flow above; live migration and production verification remain open. Do not treat this as a completed production ERP.

## Current upgrade status

A migration against the running project PostgreSQL Unix socket was attempted and rejected by the OS sandbox. Release 0.4 source/schema additions are saved in the repository, but the actual local upgrade must be applied from the user's terminal using `cd backend && php artisan migrate --seed`. No production business data or test fixtures have been inserted by the agent. Local two-factor enrollment remains optional as requested.
