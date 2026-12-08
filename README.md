# HIDES ERP

Animal hides and skins ERP for a Ras Al Khaimah startup. Laravel + PostgreSQL backend, React + TypeScript frontend. English, AED, Asia/Dubai, DD/MM/YYYY.

**Current increment: multi-warehouse operations release 0.4, with release verification pending.** This repository is not the full production ERP described in the master prompt. See [DEVELOPMENT_PLAN.md](DEVELOPMENT_PLAN.md) for precise scope and outstanding requirements.

## Implemented

- Secure one-time CLI owner creation; no public signup, seeded credentials, or fictional business records.
- Session authentication with CSRF tokens, encrypted database sessions, password hashing, login rate limits, and logout.
- Backend permissions for Owner, Accountant, Warehouse Supervisor, Driver and company-defined custom roles; separate master create/edit and CSV export permissions.
- TOTP two-factor enrollment/login, encrypted secrets, single-use recovery codes, configurable privileged enrollment (optional locally), password reset and immediate session revocation.
- User editing/deactivation, last-Owner protection, and custom role editor.
- Company/warehouse settings, private logo upload, configurable numbering, reference master data, additional currencies and dated immutable exchange rates.
- Global search with permission filtering, personal notification inbox, and accessible keyboard focus containment in dialogs.
- First-time company/warehouse setup; configurable species, locations, customers, suppliers/slaughterhouse directory, and fleet directory.
- Responsive React workspace with dark mode, search, status filters, pagination, validated create/edit forms, and empty states.
- Editable chart of accounts; system/used account classifications protected.
- AED owner contributions, withdrawals, owner loans/repayments, paid operating expenses, and manual journals.
- Transactional, decimal double-entry accounting, unique numbering, idempotency keys, reversals, period locks, trial balance, CSV export, audit history, and database-backed dashboard.
- PostgreSQL-only deferred balance constraints, cross-company journal validation, and immutable accounting/audit/stock records.

The agreed operating flow is now implemented in source: separate warehouses and user access, slaughterhouse collection trips, receiving discrepancies, raw lots, salt/chemical inventory, daily issues, processing/WIP, finished batches and lineage, warehouse transfers, flexible employee wages/advances, confirmed customer sales, single-warehouse containers, customer settlement and warehouse/container profitability. Shared bills allocate exactly once across their targets. See [the operations guide](docs/OPERATIONS_GUIDE.md) for the actual screens and cost policy.

Release 0.4 adds partial receiving, approved skin/consumable counts and write-offs, supplier returns/credits and invoice settlement/refunds, inspected customer returns/credits/refunds, reservation cancellation, shipment evidence/checklists, PDF/XLSX documents, batch QR labels, payroll runs/payslips, device drafts and scheduled alerts. See [release details and remaining gates](docs/RELEASE_0_4.md).

Production verification remains open. Statutory payroll/WPS needs the payroll country and bank specification; SMTP delivery needs a configured service. Automated authority clearance, tax certification, positive inventory variance valuation and full supplier contracts remain outside this increment.

## Apply this upgrade

```sh
cd backend
php artisan migrate --seed
```

Run this in your Mac terminal and refresh the frontend. It preserves existing data. The agent attempted the migration against the project PostgreSQL socket, but the restricted environment denied the connection (`Operation not permitted`), so the live database upgrade is **not applied**. The app shows a database-upgrade instruction until migration is complete. No fictional business records are inserted.

## Requirements

PHP 8.5 with pdo_pgsql, bcmath, mbstring, intl, gd, zip and standard Laravel extensions; Composer 2; PostgreSQL 17; Node 22.12+; npm. Lockfiles pin the installed dependencies. Docker Compose is an alternative.

## One-command local database setup

From your Mac terminal:

```sh
cd /Users/ziasmac/Applications/warehouse-management
bash scripts/setup-local.sh
```

This creates a private project PostgreSQL cluster under `.runtime` on port 55432, configures the local Laravel environment with a generated database password, installs dependencies, runs pending migrations and the roles/permissions seeder, prompts for your real owner email/password if no users exist, and builds React. It preserves existing application keys, user accounts and business records and does not touch Homebrew's shared PostgreSQL cluster. Run it directly in your terminal; the restricted agent environment cannot start PostgreSQL or connect to it.

After successful setup, the script prints the commands to start Laravel and React. Complete MFA enrollment and company onboarding in the browser. PostgreSQL keeps running in the background; to stop this project cluster, use `pg_ctl -D .runtime/postgres stop` from the repository root. Do not delete `.runtime` after entering real records.

## Local installation

Create two separate PostgreSQL databases: `hides_erp` for development and `hides_erp_test` for tests, with a dedicated database user. Never run the tests against business data.

```sh
cd backend
composer install
cp .env.example .env
```

Set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` and `APP_URL` in `backend/.env`, then:

```sh
php artisan key:generate
php artisan migrate --seed
php artisan hides:owner owner@your-company.com --name="Business Owner"
php artisan serve --host=127.0.0.1 --port=8000
```

The owner command prompts privately for a password. It requires at least 12 characters with uppercase, lowercase, and numbers, and refuses to run when any user already exists. Do not use an email you do not control.

In another terminal:

```sh
cd frontend
npm ci
npm run dev
```

Open **http://127.0.0.1:5173**. Vite proxies `/api` to Laravel on port 8000. Use this exact host consistently for session cookies. Sign in with the owner account, complete onboarding, then enter actual capital and business partners. There are no production demo credentials. Browser fixtures live under tests, are gated to a disposable PostgreSQL database ending `_e2e`, and are never inserted by normal migrations or seeders.

The seeder installs only roles and permissions. The onboarding flow creates the chart of accounts and your warehouse, without transactions or inventory. All dashboard values derive from the database.

## Tests and build

```sh
cd backend
php artisan test
vendor/bin/pint --test
```

The default test suite uses isolated in-memory SQLite to exercise application behavior; four PostgreSQL-only integrity/concurrency tests are skipped. To test the actual target database and constraints:

```sh
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=hides_erp_test DB_USERNAME=hides DB_PASSWORD=your-test-password vendor/bin/phpunit
```

Tests refresh their database. **Use only the disposable test database.** CI runs the suite with PostgreSQL 17. It has not been executed remotely from this workspace.

```sh
cd frontend
npm run build
```

Local verification on 07/12/2026: React TypeScript production build passed; 69 backend tests passed with 922 assertions; 5 PostgreSQL-specific tests skipped. PostgreSQL startup was blocked by the execution sandbox's shared-memory restrictions. Docker is not installed in this environment, so Compose build/start and backup restoration are not verified. The sandbox also blocks binding local HTTP ports, so interactive browser verification could not run.

## Phase 1 security setup

Local development makes two-factor setup optional (`REQUIRE_PRIVILEGED_MFA=false`); it remains available under Security. Production Compose enforces privileged enrollment (`REQUIRE_PRIVILEGED_MFA=true`). Use a compatible authenticator and manually add the displayed secret. Ten recovery codes are shown once; retain them securely. MFA is preserved by password reset. Admin access changes and password resets revoke existing sessions. There is no public MFA bypass or disable endpoint.

Configure `FRONTEND_URL` to the actual frontend origin so reset links open the SPA. Configure an actual SMTP transport using `MAIL_HOST`, `MAIL_PORT`, `MAIL_SCHEME`, `MAIL_USERNAME`, `MAIL_PASSWORD`, and `MAIL_FROM_ADDRESS`. Password reset is unavailable until delivery is configured; no reset token is returned through the API or logged by the supplied recovery endpoint. Tests intercept notifications and send no external email. Verify actual delivery before launch.

After upgrading an existing foundation checkout, run `php artisan migrate --seed` so the new settings/security tables and permissions are installed. Existing sessions without a session version must sign in again. The first owner is not recreated.

## Browser tests

`frontend/e2e/foundation.spec.ts` exercises the real Laravel API through Chromium. The dedicated CI job provisions a **separate disposable PostgreSQL database ending `_e2e`**, migrates/seeds only roles and permissions, and runs the gated `backend/tests/Support/browser-owner.php` fixture before `npm run test:e2e`. This fixture intentionally fails against ordinary development/production database names.

To reproduce on a permitted host, point backend test environment variables at a fresh `_e2e` database, set `APP_ENV=testing`, run migrations/seeding and that fixture, then run `npx playwright install chromium` and `npm run test:e2e` in `frontend`. The runner starts backend port 8000 and frontend port 5173 itself. Do not point the fixture or browser test at real business data. Local test discovery passes; execution was attempted but sandbox HTTP-listener restrictions stopped the backend before browser tests began. PostgreSQL and browser CI are configured but have not been run remotely.

## Docker development evaluation

```sh
cp .env.example .env
```

Set a random `POSTGRES_PASSWORD`, and set `APP_KEY` to a fresh `base64:` Laravel application key (generate with `php artisan key:generate --show` inside `backend`). Then:

```sh
docker compose up --build -d
docker compose exec backend php artisan migrate --seed --force
docker compose exec backend php artisan hides:owner owner@your-company.com
```

Open **http://localhost:8080**. Database storage persists in a named volume; PostgreSQL is not exposed on a host port. Do not remove volumes to upgrade. The frontend Nginx serves React and forwards `/api` to PHP-FPM on the private Compose network. Compose is an unverified deployment scaffold, not a production approval.

## Documentation

- [Developer handoff and next steps](docs/HANDOFF.md)
- [Architecture and ERD](docs/ARCHITECTURE.md)
- [API reference](docs/API.md) and [OpenAPI](docs/openapi.json)
- [User guide](docs/USER_GUIDE.md)
- [Administration, deployment and recovery](docs/ADMINISTRATION.md)
- [Development checklist](DEVELOPMENT_PLAN.md)
- [Agreed operating flow](docs/OPERATING_FLOW.md)
- [Operations user guide](docs/OPERATIONS_GUIDE.md)

Business source code and records stay in this repository/database under the company's control. No external business-data service or analytics integration is enabled.
