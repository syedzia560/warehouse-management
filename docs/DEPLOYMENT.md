# Staging and production deployment

The application stack is Laravel/PHP 8.5, PostgreSQL, and React/TypeScript. Keep global PHP unchanged on the workstation; invoke `/opt/homebrew/opt/php@8.5/bin/php` explicitly when using Valet or verification scripts.

## Build and provision

1. Copy the root `.env.example` to `.env`. Set a long random database password and a persistent Laravel encryption key, the HTTPS frontend origin in `APP_URL`, `SESSION_SECURE_COOKIE=true`, and your SMTP settings. Keep this file out of Git and restrict it to the deployment operator. Do not rotate an existing application key during an upgrade.
2. Configure the HTTPS reverse proxy/domain to forward to the loopback listener on port 8080. The Compose listener is intentionally not exposed on every interface. Set the real frontend origin for password-reset URLs.
3. Build, migrate, and start the services:

```sh
docker compose build
docker compose up -d db
docker compose run --rm backend php artisan migrate --seed --force
docker compose up -d backend frontend scheduler worker
docker compose exec backend php artisan hides:deployment-check --production
```

The migration is additive and preserves existing business records. Seeders supply system roles; the local development owner seeder is not used in production. Create the first real Owner only on a new installation:

```sh
docker compose exec backend php artisan hides:owner owner@your-company.example
```

Use your actual authorized owner address. This command prompts for a password; no default production password is created.

## Services, uploads, and email

- `backend`: PHP-FPM application. Private uploads and backups live in the persistent `private_storage` volume. Builds exclude private files, environment files, cached runtime state, and local dependencies.
- `frontend`: compiled React and Nginx, including same-origin API routing; camera access is disabled. PHP and Nginx accept the documented 5 MB upload plus multipart overhead.
- `scheduler`: `schedule:work`; operational alerts at 08:00 and enabled backups at 02:00 Asia/Dubai.
- `worker`: database-backed queue worker with retries and graceful shutdown.

Set `OPERATIONS_BACKUP_ENABLED=true` only after verifying backup creation, retention capacity, and restore rehearsal. The backend image contains PostgreSQL client tools. Offsite encrypted storage and a separately retained `APP_KEY` must be provisioned for the chosen hosting provider; a local Docker volume is not offsite protection.

`hides:deployment-check --production` checks configuration without printing secrets or sending messages. It cannot prove SMTP delivery, offsite retention, actual TLS termination, legal compliance or scanner/printer behavior. For real password-reset acceptance, use an authorized account's Forgot password flow, verify delivery, open the link on the frontend domain, reset the password, and confirm that old sessions are revoked. No real email has been sent by this implementation turn.

## Validation and rollback

The GitHub Actions workflow includes PostgreSQL tests, five Chromium journeys, frontend build and QR decoding/audit checks, plus a Compose smoke job that migrates an isolated database, starts all services, and checks session/schema/label endpoints. The smoke job's `down -v` cleanup is only for its disposable CI environment; do not use it on a live installation.

Before upgrading, create and rehearse a backup:

```sh
docker compose exec backend php artisan hides:backup
```

Use `scripts/restore-rehearsal.php` against a disposable PostgreSQL target configured with `PGHOST/PGPORT/PGUSER/PGPASSWORD`. Retain both the archive and its manifest. For an incident, restore into a new environment and validate the data and key before switching traffic; migrations refuse to remove committed operating/import history.

Camera scanning is deferred by user preference. Thermal printers require a real 64 × 80 mm paper/margin test. These are external acceptance checks, not results inferred from mocked camera tests.

## Inputs still required for launch

The hosting provider, production domain, approved email service/recipient, offsite encrypted backup destination, and bank/country payroll specification have not been supplied. No production deployment, remote CI trigger, authority certification, WPS file or offsite backup is claimed complete.
