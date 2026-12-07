# Administration and deployment

## Provisioning

Follow the root README. The first owner is provisioned using `hides:owner`; no unauthenticated setup endpoint can create an owner. Provision the owner before exposing the service. All subsequent user creation requires an authenticated Owner with a company.

Use a unique application key and database password per environment. Never commit `.env`. Keep `APP_DEBUG=false`, set correct `APP_URL`, enforce HTTPS and `SESSION_SECURE_COOKIE=true` in production. Same-origin routing is required; cross-origin credentialed CORS is not configured. Session storage is encrypted using the application key; backups must securely retain that key separately.

Compose binds the web port to loopback and leaves PostgreSQL internal. Production TLS termination, trusted reverse-proxy/host configuration, secret management, database encryption, network ACLs, monitoring, UAE-region hosting and offsite backups need deployment-specific configuration. Nginx's supplied security header/CSP scaffold needs a browser audit on the actual HTTPS origin. Docker files have not been executed in this environment.

## Upgrade procedure

1. Back up the PostgreSQL database, private object/file storage and application secrets securely.
2. Validate migrations and tests against an isolated restored copy.
3. Build the locked frontend/backend artifacts.
4. Schedule maintenance; deploy and run `php artisan migrate --force`.
5. Run `php artisan config:cache`, `php artisan route:cache` and verify session login, trial balance, audit and key workflows.
6. Reopen access and monitor. Do not drop database volumes or run refresh/fresh migrations against business data.

There is no automated production deployment, remote publication or data migration in this repository yet.

## Backup and recovery runbook (manual, restore not yet verified)

Use provider-managed encryption and least-privilege backup credentials. On a host with PostgreSQL tools and approved secret access:

```sh
pg_dump --format=custom --no-owner --file=hides-erp-backup.dump hides_erp
createdb hides_erp_restore_check
pg_restore --no-owner --dbname=hides_erp_restore_check hides-erp-backup.dump
```

Supply connection configuration through the secure environment or `.pgpass`, not a committed command/password. Restore into a **new isolated database**, never over production to test recovery. Preserve the versioned code/lockfiles, migration state, application key and private documents alongside the backup inventory.

Verify restored company/users, record counts, balanced journals, stock/GL reconciliation once operational modules exist, document retrieval, sign-in and representative reports. Record the restore duration and independently verify retention/offsite copies. Define RPO/RTO and schedule backups before real use. Automated backups, the Backup Management UI and a completed restoration drill are still pending.

## Security and business release gates

This is a development foundation. MFA, password reset, user lifecycle, session revocation and bounded private logo upload are implemented. Configured SMTP delivery, full browser/accessibility review, security audit, current dependency audit, HTTPS hardening, general document-upload security, backup restoration and execution of PostgreSQL concurrency tests remain required. No production-ready claim is made.

Business policy decisions remain configurable or pending: inventory ownership timing, batch/FIFO costing, normal/abnormal loss policy, transfer-of-control revenue timing, VAT export evidence, payroll/WPS rules and destination-specific export documentation. Obtain current UAE accounting/tax/employment/export validation before implementing and launching those regulated modules. No legal/tax guidance or current rate assertions are embedded in this increment.

## Phase 1 security operations

Run migrations and the seeder on upgrade to install new permissions. Default roles stay protected; configure additional roles through the Owner UI. At least one active Owner is preserved. Users whose access changes must sign in again. Session versions also reject sessions whose database rows were retained by another session storage deployment. Do not disable privileged MFA in production (`REQUIRE_PRIVILEGED_MFA=true`).

Set `FRONTEND_URL` to the correct SPA origin and configure SMTP. Password resets intentionally reject log/array/failover transports outside test execution so reset tokens do not silently become log entries. The setup guide has the required mail variables; no SMTP messages have been sent or verified from this environment. Rate limits apply to password and MFA endpoints. MFA remains enabled after a password reset; losing both the authenticator and all recovery codes requires a documented administrator identity-recovery procedure outside the current self-service UI.

Logo storage is private under the Laravel local disk and is included in the storage volume. Back up that volume and application encryption key. Application key loss makes encrypted MFA secrets and stored sessions unrecoverable. The supplied browser fixture is test-only and guarded by `APP_ENV=testing`, PostgreSQL, and a `_e2e` database name. Never relax those fixture safeguards.
