## Four-entry QA audit — 9 December 2026

An authenticated manual browser walkthrough now completed in a separate temporary SQLite QA environment (not the application PostgreSQL database): supplier credit purchase of 100 skins/AED 1,000, delivery of 30/AED 600 paid, electricity AED 100 and salary AED 300 with AED 200 paid. All resulting balances matched expectations; over-delivery was rejected without saving. Seven journals balance at AED 3,100 per side; inventory/ledger difference is zero. Forty-four independent data/export checks passed. Regression suite: 100 passed, 5 PostgreSQL-specific skipped, 1,332 assertions; frontend build passed.

See `QA_AUDIT_2026-12-09.md` and `qa/2026-12-09-four-entries-evidence.json`. Two reporting improvements remain: daily skin inventory is labelled Salt and consumables in the ledger, and the trial balance screen lacks overall debit/credit totals. Browser download interaction was interrupted by loss of the browser connection; export response/file generation was verified separately. PostgreSQL-specific acceptance remains pending. No application source was changed in this audit.

## Connected daily accounting — 9 December 2026

Implemented the review follow-up while retaining the small sidebar and current visual design. New daily purchase metadata connects supplier invoices/credit purchases and partial settlements to existing payables. Deliveries select customers, export invoices, accept partial returns/cancellation, restore original inventory cost and reverse sale/payment effects. Standalone expense, purchase, earnings and payment corrections are append-only and enforce dependent-record, warehouse, period and permission checks. Salary balances, monthly duplicate detection and payroll earnings selection exclude corrected entries.

Stock rows now expose daily use, counts/losses and inter-warehouse transfers; legacy batch workflows remain available. Accounting includes purchases, daily customer balances, cashbook, statement matching/unmatching, closing-balance comparison and correction history. Date filters and PDF/XLSX exports are connected. Salary history and statements link to existing payroll/payslip/deduction tools. Inline supplier/customer creation preserves form drafts. See `DAILY_WORKSPACE.md` for workflows and boundaries.

Migration `2026_12_09_000007_connect_daily_accounts` is applied locally. Existing application records were preserved. Laravel Boost was installed as a development dependency per backend AGENTS setup instructions; guidelines installation updated CLAUDE.md and boost.json (no MCP access configuration installed).

Validation: full SQLite suite passed with 100 passed / 5 PostgreSQL-specific skipped (1,332 assertions); production build passed. The new DailyAccounts tests cover supplier settlements, partial/final-cent returns, reversal dependencies, payroll reentry, stock movements, reports/exports, scope/approval boundaries and statement checks. Disposable PostgreSQL/browser verification was attempted using the local test-admin connection, which was unavailable; no disposable or application database was changed by that failed verification attempt. Do not claim browser or PostgreSQL concurrency acceptance. Existing container/FX accounting remains separate from the daily customer-balance list; statutory payroll rules and automatic bank integrations remain outside this update.

## Visual refresh — 9 December 2026

Adapted the light/violet warehouse dashboard direction from the supplied Dribbble reference (shot 27519018). Shared navigation, tables, buttons, cards and responsive styles were updated; dark mode remains supported. Daily mode now exposes Accounting and Reports. Accounting opens existing chart of accounts, general ledger, trial balance, owner funds, supplier payments, warehouse reconciliation and financial periods with existing permission checks. Stock and delivery tabs filter actual records; Overview shows the five most recent deliveries from the existing API. No fabricated shipment statuses, AI activity or sample financial figures were added.

Validation: React TypeScript/production build passed; seven SimpleWorkspace backend tests passed (71 assertions). Local browser reached the login screen; authenticated visual acceptance remains pending. Dribbble's page metadata was accessible, but its image view required a security check; this is an adaptation of the documented design direction, not a verified pixel match.

## Simple daily workspace — 8 December 2026

The default sidebar is now Overview, Stock, Deliveries, Expenses, Salaries, Financial summary, and Settings. Daily actions use one form: add stock, record delivery, add expense, or pay salary. Warehouse selection keeps records separate. Stock supports pieces, kg, bags and litres; deliveries reduce available quantities and post the actual stock cost. Sales and partial receipts are optional. Salaries support monthly accrual, balance payments and advances without recording the same monthly salary twice.

Existing records remain available; detailed workflows are under Settings → Other existing records. There is no camera or QR setup in the daily workspace. Existing backend permissions and accounting ledgers remain in use. Apply migration `2026_12_08_000006_create_simple_deliveries` during upgrades (already applied locally). SQLite verification: 85 passed, 5 PostgreSQL-specific tests skipped (1,169 assertions); frontend production build passed. Browser test definitions were updated, but browser execution remains unverified in this environment.

# Developer Handoff & Continuation Guide

**Latest user decision:** Keep the workflow simple. Camera setup/scanning is removed and deferred. Find batch supports a typed code or handheld scanner; no camera permissions or camera tests are required for this release.

## Current continuation — working release 0.5 (08 December 2026)

The baseline and five commits documented below are historical. Current changes are on `develop` after `d474dce`; they are not represented by the baseline's passing test counts.

Delivered in this continuation:

- Simple Find batch lookup; camera UI, camera component and camera browser checks removed by user preference.
- Four additional database-backed Playwright workflows for strict scope, bulk attendance/piece work, quick-add, manual lookup and multi-batch packing. Five full journeys now exist in total.
- Four decoder checks using actual PHP-generated QR labels, rotated labels and unreadable frames.
- Go-live CSV/XLSX import templates, preview/confirmation, Unicode roster parsing, atomic validation, duplicate prevention, bounded archives/XML defenses and control-account protections. Employees do not receive automatic logins.
- Warehouse-scoped HR login choices and rejection of employee/login warehouse mismatches.
- Additive `data_imports` migration applied to the configured local PostgreSQL installation; basic database/schema/key deployment check passes. No business fixtures inserted into the application database.
- Corrected current verification helper: respects PHP_BINARY and PG* settings, separates random `_test` and `_e2e` databases, uses isolated ports and rejects application databases in the test bootstrap.
- Docker privacy exclusions, aligned 5 MB uploads, PostgreSQL client tools, scheduler/worker services, deployment readiness command and Compose smoke CI definition.
- CSP-compatible label assets and sheet/64 × 80 mm thermal layouts. Physical printer/scanner/iPhone/Android acceptance remains external.
- Updated README, plan, API/user/operations guides, route-inventory OpenAPI and deployment instructions.

Verified here: **79 SQLite-backed tests passed, 1,101 assertions, five PostgreSQL-only skips**; React typecheck/build and **four QR decoder tests passed**. Vite patched to 7.3.8 with zero npm advisories at the check. Laravel is updated to 13.45.0 with compatible Symfony/dependency fixes; Composer reported no security advisories after the update.

Current environment limits: the configured application role can migrate its own database but cannot create disposable databases. The project admin Unix socket is denied, and initializing a separate test cluster fails on shared-memory access. Chromium installed under `/tmp/hides-playwright`, but macOS denies its Mach-port bootstrap before any camera browser test can execute. Docker is not installed. Do not claim that test discovery or historical results prove the new browser/PostgreSQL/Compose paths.

Next external acceptance: configure a test-admin PG connection and run `scripts/verify-local.php --browser`; run camera component checks on a host allowing Chromium launch; run remote CI/Compose smoke; supply production hosting/domain, SMTP recipient/service, offsite encrypted retention and payroll country/bank rules. Driver/offline/enterprise domain decisions below remain deferred rather than silently completed.

---

**Last updated:** 2026-12-08
**Historical baseline branch:** `develop` at `3d29b61`; continuation starts after handoff commit `d474dce` (current edits are uncommitted).
**Required stack (`AGENTS.md`):**
- **Backend:** Laravel (PHP 8.5)
- **Database:** PostgreSQL (16 / 17)
- **Frontend:** React 19 with TypeScript & Vite 7

---

## 1. Current Project Snapshot & Verified Baseline

All local verification gates pass on `develop` at commit `3d29b61`:

| Check | Command / Target | Result |
| --- | --- | --- |
| Backend unit & feature tests (PostgreSQL) | `DB_CONNECTION=pgsql ... vendor/bin/phpunit` against `hides_erp_test` | **77 tests, 77 passed, 1058 assertions** (`11137ms`) |
| Backend style check | `vendor/bin/pint --test` | **Passed** |
| Frontend typecheck & production build | `cd frontend && npm run build` (`tsc -b && vite build`) | **Passed** (`816ms`) |
| End-to-end browser verification | `npm run test:e2e` (Playwright Chromium against disposable `hides_erp_e2e`) | **1 passed** (`8.7s`) |
| Backup & restore rehearsal | `php artisan hides:backup` + `scripts/restore-rehearsal.php` | **Passed** (75 tables; all journals balanced; private archive checksum/structure verified) |

> **Important:** The repository owner's machine keeps global `php` on PHP 8.3 for other Valet sites and links PHP 8.5 specifically (`/opt/homebrew/opt/php@8.5/bin/php`). Do not alter the global `php` symlink unless asked.

---

## 2. What Has Been Done Since Initial `v0.4` (`e97be14`)

Five commits on `develop` complete local PostgreSQL/Valet bring-up, strict per-warehouse access control, Tiers 1–3 fast-workflow improvements, camera QR scanning, and full PostgreSQL/Chromium verification:

### Commit `e6cb886` — Local Setup, PG Trigger Fix & Seeder
- **PostgreSQL trigger migration fix** (`backend/database/migrations/2026_12_07_000004_extend_operating_controls.php`): fixed trigger migration compatibility on PostgreSQL alongside controller/service formatting cleanup (`CustomerReturnController.php`, `ShipmentDocumentController.php`, `BatchQr.php`, `Decimal.php`, `Totp.php`).
- **`LocalOwnerSeeder`** (`backend/database/seeders/LocalOwnerSeeder.php`): local-only seeder (`app()->environment('local')`) calling `DatabaseSeeder` and seeding the initial Owner account (`DEV_OWNER_EMAIL`, `DEV_OWNER_NAME`, `DEV_OWNER_PASSWORD`, or defaults) only when no users exist, protected by `LOCK TABLE users IN EXCLUSIVE MODE` on PostgreSQL.
- **Vite proxy configurability** (`frontend/vite.config.ts`): supports `VITE_API_PROXY_TARGET` so Vite can proxy `/api` cleanly to either `http://127.0.0.1:8000` (Playwright / `artisan serve`) or Valet (`http://warehouse-management.test`).

### Commit `af44f3d` — Strict Per-Warehouse Roles, Isolation & Tier 1 Fast-Workflow UX
- **Strict Role & Warehouse Isolation**:
  - Updated `DatabaseSeeder.php` with six system roles:
    - `Owner` (all permissions including `company.manage` — the **only** Super Admin scope that can view across all warehouses and combined reports)
    - `Accountant`
    - `Warehouse Manager` (strictly single-warehouse scoped)
    - `Warehouse Supervisor` (strictly single-warehouse scoped)
    - `Warehouse Operator` (strictly single-warehouse scoped)
    - `Driver` (`dashboard.view`)
  - Updated `AccessController.php`, `ErpController.php`, `OperationsController.php`, `WorkspaceController.php`, `User.php`, and `Operations.php` so non-Super-Admins and employees/drivers are bound strictly to their assigned warehouse, with combined multi-warehouse reports restricted to Super Admin (`company.manage`).
- **Tier 1 Fast-Workflow UX (Laptop, Tablet & Phone)**:
  - Responsive layout, mobile navigation, topbar workspace scope controls, and streamlined operational views across `App.tsx`, `Foundation.tsx`, `Operations.tsx`, `Controls.tsx`, `ui.tsx`, `types.ts`, and `styles.css`.
  - Added 47 lines of feature test coverage in `backend/tests/Feature/OperationsTest.php`.

### Commit `144decd` — Tier 2 Floor-Speed Workflows
- **Bulk Attendance & Piece-Work Entry**:
  - Added `POST /api/ops/attendance/bulk` and `POST /api/ops/work/bulk` in `OperationsController.php` / `routes/web.php` and bulk sheet UI in `frontend/src/Operations.tsx` so supervisors/managers can submit an entire shift or team in one action instead of record-by-record.
- **QR Batch Labels & Batch Multi-Select**:
  - Added batch label endpoints (`GET /api/batch-labels` and `GET /api/batch-labels/{id}`) in `ExportController.php` and multi-select finished-batch packing + QR modal shell in `frontend/src/App.tsx` and `Operations.tsx`.
- **Inline Shipment Documents**:
  - Surfaced shipment document upload/verification directly inside the shipment workflow (`Operations.tsx`), reducing page switches.
- Added 78 lines of backend tests in `backend/tests/Feature/OperationsTest.php`.

### Commit `2b46cba` — Tier 3 Performance, Smart Pre-Fills & Inline Master Quick-Add
- **N+1 Query Elimination**: optimized eager loading / batched queries in `OperationsController.php`, `ControlController.php`, and `Accounting.php`, verified by tests in `OperationsTest.php`.
- **Smart Form Pre-Fills & Inline Quick-Add**: pre-filled common operational defaults (dates, warehouse context, recent selections) and added inline quick-create helpers in `frontend/src/Operations.tsx` so operators don't abandon in-progress receipts, trips, or sales to open master-data screens.

### Commit `3d29b61` — Camera QR Scanner, PG16 Restore Rehearsal Support & E2E Verification
- **Camera QR Scanner** (`frontend/src/App.tsx`, `frontend/src/styles.css`):
  - Added `CameraQrScanner` inside the **Scan batch QR label** modal using `navigator.mediaDevices.getUserMedia` + `BarcodeDetector` polling every `250ms` for `HIDES:BATCH:<id>` labels, with clean camera toggle (`Camera`/`CameraOff`) and manual code fallback.
  - Changed the topbar warehouse switcher `aria-label` from `"Active warehouse"` to `"Workspace scope"`.
- **Accessible Labels & Command Palette Fixes**:
  - Moved the required field `*` indicator into CSS (`.field > span.req::after { content: " *"; }`) in `frontend/src/ui.tsx` and `styles.css` so labels remain exact.
  - Fixed `WorkspaceTools` quick-jump navigation in `frontend/src/Foundation.tsx` to navigate using `String(r.title ?? "")`.
- **PostgreSQL < 17 Restore Rehearsal Compatibility** (`scripts/restore-rehearsal.php`):
  - Added `PGHOST`, `PGPORT`, `PGUSER`, `PGPASSWORD` env support and strips `SET transaction_timeout = 0;` emitted by `pg_dump` v19 when restoring into PostgreSQL 16 (`$serverVersion < 170000`).
- **Playwright Chromium E2E** (`frontend/playwright.config.ts`, `frontend/e2e/foundation.spec.ts`):
  - Added `PHP_BINARY` and `VITE_API_PROXY_TARGET: "http://127.0.0.1:8000"` configuration and scoped modal `<select>` locators to `page.getByRole("dialog")` so sidebar buttons never cause strict-mode locator collisions.

---

## 3. Running Locally & Running Verification

### Local Environment Notes
- PostgreSQL runs on `127.0.0.1:5432` (databases: `hides_erp` for dev, `hides_erp_test` for PHPUnit). Never touch other databases on the host or run tests / `migrate:fresh` against `hides_erp`.
- PHP 8.5 binary on this workstation: `/opt/homebrew/opt/php@8.5/bin/php`.
- Vite dev server runs on `http://127.0.0.1:5173/` and Valet serves backend API at `http://warehouse-management.test` (when running Valet without `artisan serve`).

### Common Commands

```sh
# 1. Start frontend dev server
cd frontend
npm run dev

# 2. Backend style & PostgreSQL test suite (uses hides_erp_test, NEVER hides_erp)
cd backend
/opt/homebrew/opt/php@8.5/bin/php vendor/bin/pint --test
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=hides_erp_test DB_USERNAME=hides DB_PASSWORD=<password> \
  /opt/homebrew/opt/php@8.5/bin/php vendor/bin/phpunit

# 3. Production frontend typecheck & build
cd frontend
npm run build
```

### Playwright Chromium E2E (`_e2e` disposable DB)
`backend/tests/Support/browser-owner.php` is gated to databases ending in `_e2e`. Reset/drop the `_e2e` database before and after running:

```sh
# Seed disposable *_e2e DB (after CREATE DATABASE hides_erp_e2e OWNER hides;)
cd backend
APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=hides_erp_e2e DB_USERNAME=hides DB_PASSWORD=<password> REQUIRE_PRIVILEGED_MFA=true \
  /opt/homebrew/opt/php@8.5/bin/php artisan migrate --seed --force
APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=hides_erp_e2e DB_USERNAME=hides DB_PASSWORD=<password> REQUIRE_PRIVILEGED_MFA=true \
  /opt/homebrew/opt/php@8.5/bin/php tests/Support/browser-owner.php

# Run Chromium E2E (ensure ports 8000 & 5173 are free first)
cd ../frontend
PHP_BINARY=/opt/homebrew/opt/php@8.5/bin/php APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=hides_erp_e2e DB_USERNAME=hides DB_PASSWORD=<password> REQUIRE_PRIVILEGED_MFA=true \
  npm run test:e2e
```

### Backup & Restore Rehearsal

```sh
cd backend
/opt/homebrew/opt/php@8.5/bin/php artisan hides:backup
# Pass the generated backup directory path to the rehearsal script:
PGHOST=127.0.0.1 PGPORT=5432 PGUSER=postgres PGPASSWORD= \
  /opt/homebrew/opt/php@8.5/bin/php ../scripts/restore-rehearsal.php /absolute/path/to/backup-dir
```

---

## 4. Current remaining work after continuation

### P0 — external launch acceptance

1. **Run current database/browser regression on a permitted host.** The baseline below predates imports, decoder changes and dependency patches. Supply PG* test-admin access to `scripts/verify-local.php --browser`; it creates only random `_test` / `_e2e` databases. The suite contains five full journeys. Camera checks were removed following the user’s decision to defer camera support.
2. **Run remote CI and Compose smoke.** Source defines PostgreSQL tests, frontend build/QR/audits, five Playwright browser journeys, and Docker Compose smoke. Camera browser tests are removed per the current decision to keep Find batch manual/handheld-scanner based. No remote run or production deployment is claimed.
3. **Configure production service details.** Hosting provider/domain, HTTPS termination, real SMTP service/approved recipient, encrypted offsite backup retention and separately retained APP_KEY remain required. Compose includes scheduler/worker and PostgreSQL client tools. Use `hides:deployment-check --production`, then verify actual reset delivery, current-release restore and service operation.
4. **Physical device/accessibility acceptance.** Four independent `jsQR` decoding tests pass in `frontend/tests/qr.test.mjs`, and live UI supports typed / USB-Bluetooth scanner batch lookup in `Skin stock & batches`. Check real USB/Bluetooth scanning and thermal printer paper/margins on hardware; the label UI supports sheets and 64 × 80 mm thermal layouts under production CSP. Camera scanning remains deferred unless re-enabled later.

## 5. Workspace Mode & Hardening Update (9 December 2026)

- **Simple / Full ERP Mode Toggle (`App.tsx`, `SimpleWorkspace.tsx`, `styles.css`)**: Simple daily workspace remains the default sidebar mode (`Overview`, `Stock`, `Deliveries`, `Expenses`, `Salaries`, `Financial summary`, `Settings`), while a sidebar `Simple` / `Full ERP` segmented toggle (plus an `Open Full ERP workspace` button in Simple `Settings`) restores direct UI access to all specialized ERP workflows (`Collection trips`, `Salting & processing`, `Supplier invoice matching`, `Data imports`, `Audit log`, `Global search`, `Notifications`, etc.) without relying on raw URLs.
- **Security, Performance & Import Fixes**: Enforced `finance.post` on nonzero stock costs funded via payables in `SimpleController::receive()`; eliminated N+1 loops in `SimpleController` (`stock`, `deliveries`, `salaries`); added null-safe date sorting; scoped duplicate-name validation for employee imports to the target `warehouse_id`; guarded `crypto.randomUUID` and division-by-zero batch weights on non-HTTPS LAN devices; and formatted `browser-workflows.php` for Pint CI.

### P1 — decisions rather than assumed requirements

5. **Driver workflow:** confirm whether drivers need pickup/delivery confirmations. Current Driver remains minimal; no new access or revenue-recognition permission was silently granted.
6. **Offline queue:** confirm actual low-signal requirements. Reviewed device drafts are implemented, but true IndexedDB/background synchronization is deferred and is not advertised as delivered.
7. **Data imports:** delivered for suppliers, vehicles, employee rosters and balanced non-controlled opening ledger accounts. Inventory/customer/supplier/payroll opening balances must still use source workflows. Import limits/validation and templates are documented in the operating guide.

### P2 — deferred domain / enterprise features

8. **Statutory payroll/WPS:** country and bank specification, then professional/current-rule verification.
9. **Purchasing depth:** formal contracts, purchase orders, three-way variance approval and positive stock-variance valuation.
10. **Attachments / international PDFs:** actual malware scanning, sensitive HR documents, offsite object storage and embedded Unicode PDF fonts. XLSX text already preserves Unicode.
11. **Tax / authority integrations:** jurisdiction/provider agreements and official tax/e-invoicing/clearance requirements before implementation.

These remain open; the working source is an operating release, not a certified implementation of every enterprise feature in the original prompt. See DEPLOYMENT.md and DEVELOPMENT_PLAN.md for exact current evidence and requirements.
