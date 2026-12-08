# Developer Handoff & Continuation Guide

**Last updated:** 2026-12-08  
**Branch:** `develop` (head at `3d29b61`, 5 commits ahead of `main` / `e97be14`)  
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

## 4. What Still Needs To Be Done

Work remaining is grouped by urgency from launch-blocking (`P0`) to domain expansion (`P2`):

### P0 — Pre-Production & Launch Readiness
1. **Cross-Browser Camera QR Fallback (iOS Safari / Firefox)**:
   - `CameraQrScanner` (`frontend/src/App.tsx`) currently relies on the native `BarcodeDetector` browser API, which works in Chromium/Android Chrome but is **not supported in iOS Safari or Firefox** without a fallback.
   - **Next action:** Add a lightweight pure-JS fallback decoder (e.g., `jsqr` decoding frames from a hidden `<canvas>` when `!("BarcodeDetector" in window)`) and test camera permission & scanning on a physical iPhone/Android phone over HTTPS.
2. **Expand Playwright E2E Coverage for New Workflows**:
   - `frontend/e2e/foundation.spec.ts` covers the core accounting/operations lifecycle, but does not yet exercise the newly added Tiers 1–3 & strict-isolation UI paths.
   - **Next action:** Add Chromium tests for:
     - Single-warehouse isolation (non-Owner user cannot switch warehouses or view other warehouses' data/employees/combined report)
     - Bulk attendance & bulk piece-work submission (`POST /api/ops/attendance/bulk`, `POST /api/ops/work/bulk`)
     - Inline master quick-add during operational forms
     - Camera/manual QR batch scan lookup (`HIDES:BATCH:<id>`) & multi-select container packing
3. **Update Stale Project Documentation & OpenAPI Spec**:
   - `README.md`, `DEVELOPMENT_PLAN.md`, `docs/API.md`, `docs/OPERATIONS_API.md`, `docs/OPERATIONS_GUIDE.md`, `docs/USER_GUIDE.md`, and `docs/openapi.json` predate the Tier 1–3 routes/roles (`Warehouse Manager`, `Warehouse Operator`, `/ops/attendance/bulk`, `/ops/work/bulk`, `/batch-labels`, per-warehouse enforcement) and still describe PostgreSQL/Playwright/restore checks as unexecuted sandbox blockers.
   - **Next action:** Regenerate/update `docs/openapi.json`, API/user docs, and `README.md` status notes to match the live codebase.
4. **Deployment, CI & Production Infrastructure Verification**:
   - **SMTP & Password Reset:** Configure real `MAIL_*` + `FRONTEND_URL` credentials in deployment `.env` and test an end-to-end password-reset email (`docs/RELEASE_0_4.md`).
   - **Docker Compose & Remote CI:** Verify `compose.yaml` (`docker compose up --build -d`) in a staging environment and run GitHub Actions CI remotely when merging `develop` -> `main`.
   - **Backups & Alerts Scheduler:** Configure cron/supervisor for Laravel scheduler (`alerts` daily at `08:00`, `hides:backup` at `02:00 Asia/Dubai` with `OPERATIONS_BACKUP_ENABLED=true`), attach offsite encrypted storage, and store `APP_KEY` in a separate secrets manager.

### P1 — Floor Operations & Field Ergonomics
5. **Hardware Barcode Scanner & Label Printing Verification**:
   - Test USB/Bluetooth keyboard-wedge handheld scanners in the **Scan batch QR label** modal and validate thermal printer sizing/margins for `GET /api/batch-labels` and `GET /api/batch-labels/{id}`.
6. **Dedicated Phone-First Driver Workflow**:
   - `Driver` currently holds only `dashboard.view` (`DatabaseSeeder.php`). Confirm with warehouse stakeholders whether drivers need a restricted mobile pickup/delivery confirmation view (without access to purchase rates or financial reports).
7. **True Offline Queue (If Needed in Low-Signal Slaughterhouses)**:
   - Device drafts currently require online connectivity to review and submit (`docs/RELEASE_0_4.md`). If collection teams work without cellular coverage, add IndexedDB draft persistence + service-worker/PWA background sync with idempotency keys.
8. **Data Import Tools**:
   - Add CSV/XLSX import workflows for initial go-live opening balances, suppliers, vehicles, and employee rosters.

### P2 — Deferred Domain & Enterprise Features (from `docs/RELEASE_0_4.md`)
9. **UAE WPS / Statutory Payroll Files**: Requires company country/bank WPS file specification (current payroll records earnings, explicit approved deductions, and payslip registers).
10. **Purchasing & Variance Depth**: Formal supplier purchase contracts, PO-to-GRN-to-invoice 3-way variance workflows, and positive inventory variance valuation flows.
11. **Attachment Security & International Documents**: Malware scanning for uploaded private shipment/HR files (`ShipmentDocumentController.php` etc.), sensitive HR attachment support, and Unicode font embedding in PDF exports (currently Latin font with transliteration; XLSX already preserves Unicode).
12. **Automated Authority Clearance & Tax Certification**: Statutory authority APIs/tax e-invoicing integration if required post-launch.
