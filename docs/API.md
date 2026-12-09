# HIDES ERP API

Base: `/api`. Same-origin JSON requests, `Accept: application/json`. Session cookie authentication. First call `GET /session` and send the returned `csrf_token` as `X-CSRF-TOKEN` on every POST/PATCH. Login regenerates session and returns a fresh token; logout invalidates it. Browser cookies are sent automatically for same-origin requests. Never persist passwords/tokens in localStorage.

Validation failures return 422 with `errors`; unauthorized 401; missing permissions 403; conflict/onboarding required 409; unknown resource 404. Login is limited by IP and email/IP. List endpoints paginate 20 records and accept `page`, `q`, and eligible `active=0|1` filters. Company scope comes exclusively from the session user, never a submitted `company_id`.

| Method | Path | Permission / behavior |
|---|---|---|
| GET | `/session` | Public CSRF bootstrap; current user or null |
| POST | `/login` | Email/password; throttled; no registration |
| POST | `/logout` | Authenticated session termination |
| GET | `/bootstrap` | Authenticated company, role, permissions, permitted options |
| POST | `/onboarding` | company.manage; once; company + warehouse + chart; no opening balances |
| GET | `/dashboard` | dashboard.view; finance payload is null without finance.view |
| GET | `/records/{resource}` | Resource-specific view permission; paginated list |
| POST | `/records/{resource}` | masters.manage or finance.post; master resources only |
| PATCH | `/records/{resource}/{id}` | Edit/deactivate masters; no transaction edits/deletes |
| POST | `/capital` | company.manage; contribution, withdrawal, loan, loan_repayment |
| POST | `/expenses` | finance.post; paid AED operating expense |
| POST | `/journals` | finance.post; balanced explicit lines |
| POST | `/journals/{id}/reverse` | finance.reverse; reason/date; one reversal per original |
| GET | `/reports/trial-balance` | finance.view; optional from/to ISO dates |
| GET | `/reports/trial-balance.csv` | Same report as download; formula-safe textual CSV |
| POST | `/periods` | periods.manage; starts_on/ends_on; locks date range |
| POST | `/users` | users.manage; name/email/strong password/role_id |

Master resource allowlist: suppliers, customers, vehicles, species, locations, accounts. Read-only resources: journal_entries (includes lines and reversal status), audit_logs, users, financial_periods. Each uses its appropriate permission. No arbitrary table access is possible.

Posting input shared fields: `date` (YYYY-MM-DD), `description`, `idempotency_key` (UUID). Monetary fields are nonnegative fixed decimal strings, max 13 integral digits and two decimals. Capital/expense amounts must be positive. General capital/manual journal inputs are AED. Confirmed sales, receipts and customer refunds support configured currencies with snapshotted FX through the operating endpoints.

Capital example (replace account IDs with your bootstrap options; this is an API example, not seeded data):

```json
{"date":"2026-12-07","description":"Owner investment","kind":"contribution","amount":"1000.00","funding_account_id":1,"idempotency_key":"5cbb9c31-f676-4261-9e04-9a549ce2de50"}
```

Manual journal adds `lines:[{account_id, debit, credit}, ...]`. At least two lines must balance. Retry identical requests with the same UUID. A UUID reused for different data is rejected. Success returns `{id}`. No API exists to delete financial history or directly edit stock balances. OpenAPI lists the delivered operations; it is a foundation contract, not a contract for pending ERP modules.

## Phase 1 extension endpoints

| Method | Path | Permission / behavior |
|---|---|---|
| POST | `/login/mfa` | Pending password login; `code`; TOTP or unused recovery code; throttled |
| POST | `/forgot-password` | Public, throttled; `email`; generic response; configured SMTP required |
| POST | `/reset-password` | Public, throttled; `email`, `token`, `password`, `password_confirmation` |
| GET | `/security/mfa` | Authenticated self; enabled/required/recovery count |
| POST | `/security/mfa/enroll` | Self; current `password`; ten-minute enrollment secret |
| POST | `/security/mfa/confirm` | Self; six-digit `code`; enables MFA and returns recovery codes once |
| POST | `/security/mfa/recovery` | Self; current `password` and `code`; invalidates old recovery codes |
| POST | `/security/sessions/revoke` | Self; current `password`; revokes other sessions |
| PATCH | `/users/{id}` | users.manage; name/email/role_id/active; scoped, protected last Owner |
| POST | `/users/{id}/revoke` | users.manage; revoke another user's sessions |
| GET | `/roles` | roles.manage; default/company roles and selectable permissions |
| POST/PATCH | `/roles[/{id}]` | roles.manage; name/permissions; default roles protected |
| GET/PATCH | `/settings` | company.manage; read/update company settings |
| PATCH | `/settings/warehouses/{id}` | company.manage; warehouse name/address |
| POST | `/settings/logo` | company.manage; multipart `logo`; bounded raster image re-encoded to private PNG |
| GET | `/company/logo` | Authenticated company member; private PNG |
| PUT | `/settings/numbering/{type}` | company.manage; prefix/padding; existing counters preserved |
| POST | `/settings/currencies` | company.manage; uppercase code/name; AED already base |
| POST | `/settings/exchange-rates` | company.manage; currency_id/date/aed_per_unit; no historical overwrites |
| GET | `/master-data/{category}` | masters.view; q/page; 20 rows |
| POST/PATCH | `/master-data/{category}[/{id}]` | masters.create/edit or implied masters.manage; code/name/description/active |
| GET | `/search` | Authenticated; q (2–100 chars); permission-scoped resource matches |
| GET | `/notifications` | Own company/user inbox; unread count and paginated items |
| POST | `/notifications/{id}/read` | Own notification only; idempotent read state |

A password login now returns `requires_mfa:true` and `user:null` when a challenge is needed. Submit `/login/mfa` within five minutes; business endpoints remain unauthenticated until successful verification. A privileged account without MFA receives a minimal `/bootstrap` context with `mfa_setup_required:true`; business endpoints return 423 until enrollment completes. Expired/revoked sessions return 401. Tokens, secrets and recovery hashes are never included in regular user serialization. Recovery/enrollment plaintext is returned only at its explicit one-time operation.

Master categories: grade, condition, unit, payment_method, expense_category, country, port, shipping_term. Search is case-insensitive across supported databases. `masters.manage` implies separate create/edit grants. Trial balance CSV additionally requires `finance.export`. Settings rates are reference data; journal posting still accepts AED only.


## Current warehouse and operating extensions

Only Super Admin (`company.manage`) can access all warehouses and combined reports. The seeded roles are Owner, Accountant, Warehouse Manager, Warehouse Supervisor, Warehouse Operator and Driver. Non-Super-Admins have at most one assigned warehouse; the legacy all_warehouses flag does not bypass enforcement. Employee profiles and login accounts are independent, with scoped linking.

Bulk attendance/work, batch label sheets, imports and operational state rules are documented in [OPERATIONS_API.md](OPERATIONS_API.md). `docs/openapi.json` includes every current API route from Laravel's route inventory, with detailed schemas for the bulk/import additions. Source-only contracts for deferred enterprise modules are not advertised as delivered endpoints.

The recorded handoff baseline and current verification evidence are separate in DEVELOPMENT_PLAN.md. A historical passing PostgreSQL run is not a claim that new imports/camera workflows have completed all release gates.


## Connected daily accounting (9 December 2026)

All routes below are authenticated and company/warehouse scoped. Mutations require a UUID `idempotency_key`; financial mutations honor locked periods. User workflows and correction restrictions are documented in DAILY_WORKSPACE.md.

| Method | Path under `/api` | Purpose |
|---|---|---|
| GET | `/simple/purchases` | Daily purchases, supplier invoice links and outstanding amounts |
| POST | `/simple/purchases/{id}/payment` | Partial supplier settlement |
| POST | `/simple/deliveries/{id}/return` | Partial return or remaining-delivery cancellation (`cancel: true`) |
| POST | `/simple/corrections/{type}/{id}` | Audited correction of purchase, expense, work, employee-payment, receipt or supplier-payment |
| POST | `/simple/stock-actions` | Daily material usage, loss, count or transfer |
| GET | `/simple/history` | Scoped correction/stock history |
| GET | `/simple/employees/{id}/history` | Employee earnings/payment history |
| GET | `/simple/payments/{type}/{id}` | Payment history for a daily purchase/delivery |
| GET | `/simple/customer-balances` | Current customer balances from daily deliveries |
| GET | `/simple/cashbook` | Cash/bank closing/opening balances and entries |
| POST | `/simple/cashbook/{id}/match` | Record statement reference and verify matching amount |
| POST | `/simple/cashbook/{id}/unmatch` | Audited removal of a statement match |
| POST | `/simple/statement-check` | Owner-only company cash/bank closing-balance comparison |
| GET | `/simple/export/{resource}/{format}` | Scoped PDF/XLSX exports (invoice/salary accept `id`) |

`from`/`to` filter dated lists/financial totals; stock and payroll balances remain current. Stock receipt accepts optional supplier/invoice/due fields; nonzero unpaid purchases require supplier and invoice reference. Delivery accepts `customer_id`. Existing clients may still represent unregistered customers; the daily UI requires a customer for a nonzero sale.
