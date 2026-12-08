## Simple daily workspace — 8 December 2026

The default sidebar is now Overview, Stock, Deliveries, Expenses, Salaries, Financial summary, and Settings. Daily actions use one form: add stock, record delivery, add expense, or pay salary. Warehouse selection keeps records separate. Stock supports pieces, kg, bags and litres; deliveries reduce available quantities and post the actual stock cost. Sales and partial receipts are optional. Salaries support monthly accrual, balance payments and advances without recording the same monthly salary twice.

Existing records remain available; detailed workflows are under Settings → Other existing records. There is no camera or QR setup in the daily workspace. Existing backend permissions and accounting ledgers remain in use. Apply migration `2026_12_08_000006_create_simple_deliveries` during upgrades (already applied locally). SQLite verification: 85 passed, 5 PostgreSQL-specific tests skipped (1,169 assertions); frontend production build passed. Browser test definitions were updated, but browser execution remains unverified in this environment.

# HIDES ERP

Multi-warehouse hides and skins operations using **Laravel/PHP 8.5, PostgreSQL, and React 19/TypeScript**. AED accounting, Asia/Dubai dates, and single-warehouse containers are preserved.

Current working release: **0.5**. The core collection → receiving → salting/processing → finished batch → confirmed sale/container → settlement/profit workflow is implemented. Production launch still requires the environment-specific checks listed below; this is not a claim that every deferred enterprise module is complete.

## Delivered workflow

- Separate warehouses with strict user scope. Only Super Admin (`company.manage`, seeded Owner) can access combined warehouse data/reports. Accountant, Warehouse Manager, Warehouse Supervisor, Warehouse Operator and Driver are assigned at most one warehouse. Employee records and login accounts remain separate.
- Registered slaughterhouse pickups, driver/vehicle records, piece/kg/fixed/contract/free purchase bases, partial/final receiving, discrepancies and supplier traceability.
- Salt, chemicals and daily supplies; processing inputs/WIP, costs, approvals, finished batches, normal/abnormal losses, reservations and transfers.
- Flexible wages and job rates; attendance and bulk shift/piece-work sheets; salaries, deductions, advances, payroll registers and payslips.
- Confirmed sales, multi-batch packing into one warehouse's container, dispatch/delivery recognition, documents, receipts, returns, refunds, realized FX and container/warehouse profit.
- Balanced append-only accounting, period locks, reversals, shared expense allocations, reconciliation, audit and scoped operational alerts.
- Fast forms, smart pre-fills, inline master creation, mobile navigation, a simple Find batch field for typed codes or handheld scanners. Camera scanning is deferred by user preference.
- CSP-compatible printable sheet/64 × 80 mm thermal QR labels; PDF/XLSX commercial documents and registers.
- Super Admin CSV/XLSX imports for suppliers, vehicles, employees and balanced non-controlled opening ledger accounts. Preview, validate and explicitly confirm; no silent updates or duplicate confirmation postings.
- Secure sessions, configurable privileged MFA, roles, private documents, password reset, device drafts, backup/restore tools and deployment checks.

Device drafts are not a complete offline synchronization system. Driver mobile confirmations, statutory WPS, formal purchasing variances, HR document security, Unicode PDF fonts and authority/tax integrations remain conditional/deferred scope in [the handoff](docs/HANDOFF.md).

## Local setup and upgrade

Do not change the workstation's global PHP symlink: other Valet sites use PHP 8.3. Invoke PHP 8.5 explicitly. Prerequisites include Composer, PostgreSQL, Node 22.12+, and PHP extensions `pdo_pgsql`, `bcmath`, `mbstring`, `intl`, `gd`, `zip`, `dom` and `simplexml`.

```sh
cd backend
/opt/homebrew/opt/php@8.5/bin/php artisan migrate --seed
```

This applies additive migrations and system roles without resetting business records. On a new installation only, create the first Owner with `php artisan hides:owner your-real-email` and complete onboarding. Keep real environment files out of Git. The local-only owner seeder is not a production provisioning method.

For the API, use PHP 8.5 Valet at `http://warehouse-management.test` or start `artisan serve --host=127.0.0.1 --port=8000`. Then:

```sh
cd frontend
npm ci
VITE_API_PROXY_TARGET=http://warehouse-management.test npm run dev
```

Use `VITE_API_PROXY_TARGET=http://127.0.0.1:8000` with artisan serve. React opens at `http://127.0.0.1:5173`. Local privileged MFA is optional when `REQUIRE_PRIVILEGED_MFA=false`; production Compose enables it.

## Verification

**Recorded baseline:** `docs/HANDOFF.md` records PostgreSQL **77/77 tests, 1,058 assertions**, one Chromium lifecycle and a 75-table backup/restore rehearsal at commit `3d29b61`. That historical evidence is not proof that new release 0.5 changes have passed those same gates.

**This continuation:** 79 backend tests pass on isolated SQLite, 1,101 assertions; five PostgreSQL-only tests are skipped. React typecheck/build and four independent QR decoder tests pass. Vite was updated to 7.3.8 and Laravel to 13.45.0 with compatible Symfony fixes; npm and Composer audits reported zero advisories after remediation. The additive import migration has been applied to the configured local PostgreSQL database and the local database/schema/key deployment check passes. No business fixtures were inserted into that database.

Five PostgreSQL-backed browser journeys are defined. Camera UI and its browser checks were removed at the user’s request. Current PostgreSQL full-suite verification is blocked by missing disposable test databases/admin access; new cluster initialization is denied shared-memory access. Docker is unavailable here. Remote CI, physical device/printer tests, live SMTP and production infrastructure are not certified by local test discovery.

```sh
cd backend
/opt/homebrew/opt/php@8.5/bin/php vendor/bin/pint --test
/opt/homebrew/opt/php@8.5/bin/php vendor/bin/phpunit
cd ../frontend
npm run build
PHP_BINARY=/opt/homebrew/opt/php@8.5/bin/php npm run test:qr
```

For full PostgreSQL and browser verification, use an admin role allowed to create disposable databases:

```sh
PGHOST=127.0.0.1 PGPORT=5432 PGUSER=your-test-admin \
  /opt/homebrew/opt/php@8.5/bin/php scripts/verify-local.php --browser
```

Provide any password through environment secrets, not committed command files. The helper uses random `_test` and `_e2e` databases, the current PHP binary, and separate ports 5188/8188; it cleans up only databases it created. Tests reject application database names. Do not run tests or `migrate:fresh` against `hides_erp`.

## Launch and documentation

See [deployment instructions](docs/DEPLOYMENT.md), [operating guide](docs/OPERATIONS_GUIDE.md), [user guide](docs/USER_GUIDE.md), [API contracts](docs/OPERATIONS_API.md), [OpenAPI](docs/openapi.json), and [current plan](DEVELOPMENT_PLAN.md).

The production hosting/domain, SMTP service and authorized reset recipient, encrypted offsite backup destination, and payroll country/bank specification are still required. No real email, production deployment or authority/WPS certification is implied.
