# Release 0.4 — operating controls

Historical release notes. Current scope/evidence is in README.md, HANDOFF.md, DEVELOPMENT_PLAN.md and DEPLOYMENT.md; do not treat the original sandbox status below as the current upgrade status.

Source implements partial GRNs; approved skin and consumable counts, losses and supplier returns; supplier invoice matching, payments, credits and refunds; inspected customer returns and currency-aware refunds; container reservation cancellation; private shipment files and verified-document dispatch gates; payroll aggregation, deductions and payslip registers; PDF/XLSX exports; QR labels; device drafts; operational alerts; and backup/verification commands.

Each container still belongs to one warehouse. Source postings remain append-only, and costs are not duplicated by invoice matching, payroll preparation or settlement.

## Activate locally

From the project root:

```sh
cd backend
php artisan migrate --seed
```

Refresh the frontend. The migration preserves existing records. Do not run `migrate:fresh` against the application database. New schema also marks previously received pickups finalized. Legacy dispatched shipments without per-reservation cost snapshots cannot use automatic customer-return costing.

## Verify against PostgreSQL and Chromium

From the project root, with the isolated project PostgreSQL cluster running and PHP, PostgreSQL clients and Node available:

```sh
php scripts/verify-local.php --browser
```

This creates a randomly named `hides_verify_*` database via the project's local admin socket, runs backend checks, builds React, prepares the isolated browser owner, and runs Playwright. Only that random verification database is removed afterwards. It does not reset the application database. Install Playwright Chromium first if needed (`cd frontend && npx playwright install chromium`), and release ports 8000/5173 before the isolated browser run.

These network-dependent checks cannot run in the current agent sandbox: PostgreSQL connections and HTTP listeners are denied. SQLite test and build evidence is recorded in DEVELOPMENT_PLAN.md; it does not replace PostgreSQL/browser verification.

## Backups and restore rehearsal

```sh
cd backend
php artisan hides:backup
```

The command requires `pg_dump` on PATH and PostgreSQL connectivity. It creates a private custom-format database dump, private-document ZIP and SHA256 manifest. Retain the application encryption key separately so encrypted data can be recovered. The command deletes incomplete output if it fails. Check disk capacity and arrange off-device retention before enabling unattended backups.

Enable `OPERATIONS_BACKUP_ENABLED=true` only after validating the command and storage. With Laravel's scheduler running (`php artisan schedule:work` locally or the standard minute cron in deployment), alerts run daily at 08:00 and enabled backups at 02:00 Asia/Dubai.

From the project root, verify a completed backup against a newly created disposable restore database:

```sh
php scripts/restore-rehearsal.php /absolute/path/to/completed/backup
```

This verifies checksums, ZIP structure, database restoration, basic schema presence and journal balance, then removes only its random `hides_restore_*` database. It does not restore files over live storage or replace a full recovery rehearsal with the application encryption key.

## Explicit remaining dependencies and limits

- Live migration and PostgreSQL/browser/accessibility/physical QR-scanner verification still need a permitted host.
- Payroll country and bank/WPS specification are required for statutory calculations and bank-ready payment files. Delivered payroll uses recorded earnings and explicit approved deductions, not invented legal rules.
- SMTP delivery requires configured credentials and an authorized test recipient; no email has been sent.
- Positive inventory variances require a separately valued receipt. Supplier returns require original raw receiving lots. Customer returns require delivered, inspected shipments before closure and stored dispatched costs.
- Supplier purchase contracts, invoice variances and purchase-order matching, automatic government clearance, statutory tax certification, sensitive HR attachments, malware scanning, offsite storage and full offline operation remain later work.
- Device drafts are reviewed and submitted online. They are not an automatic synchronization queue.
- PDF documents use a built-in Latin font with transliteration. XLSX preserves Unicode text and writes text cells to prevent formulas.
- Existing journal entries are never rewritten by a correction. Source-driven entries cannot be reversed through the generic journal endpoint.
- Backups, restore rehearsal and remote CI have not been executed successfully by the agent. Git commit/push status is reported separately.
