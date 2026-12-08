# Architecture

HIDES ERP uses a modular Laravel monolith behind a same-origin React TypeScript SPA. Vite proxies `/api` for development; Nginx serves built assets and forwards API calls to PHP-FPM for deployment. PostgreSQL is the business system of record. No business data is stored in browser localStorage; only the theme preference is stored there.

## Boundaries

| Area | Implementation |
|---|---|
| Identity | Laravel session guard, secure CLI bootstrap, CSRF, hashed passwords, rate limits |
| Access | `users.role_id` → roles → role_permissions → permissions; permission checks on every protected operation |
| Company | Single deployment/company, user company scope on all business queries |
| Master data | Validated explicit resource allowlist; historical records deactivated rather than deleted |
| Accounting | `Accounting::post`, PostgreSQL company-row lock, decimal math, immutable journals and reversal links |
| Numbering | Company/prefix counter created with UPSERT and locked in the posting transaction |
| Reporting | Server-side journal aggregation, date-filtered trial balance and CSV |
| Audit | Append-only event history, actor/company context, no password snapshots |

## Foundation entity diagram

```mermaid
erDiagram
    COMPANIES ||--o{ USERS : includes
    ROLES ||--o{ USERS : assigned
    ROLES ||--o{ ROLE_PERMISSIONS : grants
    PERMISSIONS ||--o{ ROLE_PERMISSIONS : permits
    COMPANIES ||--o{ WAREHOUSES : operates
    WAREHOUSES ||--o{ LOCATIONS : contains
    COMPANIES ||--o{ ACCOUNTS : configures
    COMPANIES ||--o{ JOURNAL_ENTRIES : posts
    JOURNAL_ENTRIES ||--|{ JOURNAL_ENTRY_LINES : balances
    ACCOUNTS ||--o{ JOURNAL_ENTRY_LINES : records
    JOURNAL_ENTRIES ||--o| OWNER_CAPITAL_TRANSACTIONS : capitalizes
    JOURNAL_ENTRIES ||--o| EXPENSES : recognizes
    COMPANIES ||--o{ FINANCIAL_PERIODS : locks
```

## Inventory and operating workflow schema

```mermaid
erDiagram
    SUPPLIERS ||--o{ INVENTORY_BATCHES : sources
    SPECIES ||--o{ INVENTORY_BATCHES : classifies
    LOCATIONS ||--o{ INVENTORY_BATCHES : stores
    INVENTORY_BATCHES ||--o{ STOCK_MOVEMENTS : tracks
```

The migrations are the authoritative **implemented schema**. They include companies, roles, permissions, role_permissions, users, sessions, password_reset_tokens, document_sequences, warehouses, locations, species, suppliers, customers, vehicles, accounts, financial_periods, journal_entries, journal_entry_lines, owner_capital_transactions, expenses, audit_logs, inventory_batches and stock_movements, plus Laravel cache/queue tables. Phase 1 extension tables include document_number_formats, currencies, exchange_rates, master_data and workspace_notifications; users include encrypted MFA state and session versions, and roles can be company-scoped custom roles. Additional operational domain tables from the master specification remain pending their dependency phases. Password recovery now uses Laravel's broker, single-use expiring tokens and an explicit frontend reset route; actual SMTP transport delivery still requires deployment configuration.

## Accounting invariants

Every posting uses an explicit company-row lock, a company-scoped UUID idempotency key, a request hash and a unique journal reference. Matching resubmissions return the existing journal. Reusing a key with changed data fails. Posting and period closure obtain the same company lock, so a period cannot close halfway through a financial transaction.

Every line must contain either a positive debit or a positive credit. Entries require at least two lines and exact equality at two decimal places. Fixed decimal types store AED values and eight-decimal exchange-rate fields. bcmath performs business arithmetic; JavaScript only formats reported numbers. Phase 1 explicitly supports AED with exchange rate 1; it does not silently convert foreign transactions.

PostgreSQL deferred constraints validate journal balance at transaction end and prevent foreign-company account lines. Triggers prohibit updating/deleting posted journal headers/lines, audit logs and stock movements. A line-insert guard uses the header's recorded PostgreSQL transaction ID (stable across nested savepoints) to reject appending lines after posting. Corrections create a new reversal journal linked to the original; both appear in reporting. System/used account type/code changes are rejected.

SQLite feature tests cover service behavior but do not establish PostgreSQL trigger/concurrency correctness. The PostgreSQL CI tests and additional race tests are required before a release gate passes.

## Documented decisions

- One company per deployment, one default or company-scoped custom role per user; multi-warehouse schema begins with a single configured warehouse.
- No automatic owner investment on onboarding: owner records the actual amount after setup.
- Suppliers and slaughterhouses share a directory for now; contract/site-specific tables will be introduced before collections.
- No generic arbitrary JSON store for the promised ERP modules. Each upcoming workflow gets relational tables, validated transitions, permissions and meaningful tests.
- No invented stock movements, fake chart data, export certificates or transaction seeds.
- Posted journals are immediately final. Operational approvals will be implemented before integrating operational postings.
- `ErpController` handles the initial thin endpoints; split into domain controllers/services as operational phases expand.

## Extended identity and workspace controls

`ValidateWorkspaceSession` reloads the user and compares the encrypted session's version with the current user version. Deactivation, role changes, password resets and explicit revocation invalidate old sessions. Database session rows are also removed. The middleware rejects privileged users without confirmed MFA from business routes; only the minimal bootstrap, self-security and logout remain accessible for enrollment.

A successful password check for an MFA-enabled user creates a five-minute pending challenge, without authenticating the user. TOTP consumes a counter once under a user-row lock, with a narrow previous/current/next 30-second window. Recovery codes are random, hashed, encrypted as a collection and removed atomically when used. Enrollment secrets expire after ten minutes; confirmed secrets are encrypted with the application key and hidden in serialized users. RFC 6238 SHA-1 reference vectors are covered by tests. Password resets preserve MFA and serialize broker validation/update/token deletion under the user lock.

Company settings keep AED/timezone fixed. Additional currencies and reference rates are setup data only; they do not enable unimplemented foreign-currency accounting. Exchange rates are append-only by date. Logo uploads accept bounded raster images, re-encode to PNG, strip metadata and serve through an authenticated private route. Global search queries only permitted resources, and notification ownership is checked by both company and user.

Custom role changes revoke sessions of affected users. Default roles cannot be modified. `masters.manage` implies `masters.create` and `masters.edit`; custom roles can instead select either action independently. Financial viewing alone does not grant CSV export. Operational approve/reject/cancel/print permissions will be added with the relevant workflows rather than granting access to nonexistent modules.

Primary implementation references: [RFC 6238](https://www.rfc-editor.org/rfc/rfc6238) and [Laravel password broker documentation](https://laravel.com/docs/13.x/passwords). No external authentication service receives application credentials.

## Multi-warehouse operations extension

The agreed operating-flow implementation is recorded in OPERATING_FLOW.md and OPERATIONS_GUIDE.md. The additive operations migration adds employee/pay records, collection trips/receiving, consumables, processing inputs/outputs, lineage, confirmed sales, containers, reservations, expense allocations, customer receipts, transfers and warehouse dimensions on journals. Existing unassigned journals stay unassigned.

`Operations::execute` locks the company, checks a source UUID/action/hash, enforces locked financial periods and commits all stock/financial mutations atomically. The result is cached only inside the successful transaction. Receipt status and source uniqueness prevent duplicate receiving even with a new request key. Batch/material ledger balances are never overwritten. PostgreSQL guards add nonnegative stock/material checks and a same-warehouse container check; the handoff records a passing PostgreSQL baseline; newly added paths still require the current PostgreSQL regression gate.

Batch-specific piece costing, material-lot quantity costing and exact residual allocation use bcmath. A processing job moves raw/material value into WIP; payroll accrual and approved direct costs add to WIP once. Salary payments settle liabilities rather than re-expensing wages. Finished output absorbs normal loss; abnormal loss is expensed separately. A shared expense bill validates its exact total across allocations and cannot reuse its source reference.

Reservations do not change physical stock. Dispatch consumes reserved batches from exactly one warehouse and posts COGS or in-transit stock. Explicit dispatch/delivery transfer-of-control policy determines revenue recognition. Customer advances are separate liabilities; settlement and historical-rate differences are posted once. Container contribution and warehouse net profit are separate metrics. Transfers use four journal lines through inter-warehouse clearing so each warehouse remains balanced without creating company profit.

The generic finance reversal endpoint refuses operation-source journals, which must eventually be corrected by domain-specific returns/adjustments. Those correction workflows are a release limitation, not silently simulated by deleting history. Limited warehouse users see filtered journal lines and trial balance, and payroll/cost data is redacted according to backend permissions.


## Release 0.5 go-live controls

`data_imports` stores actor/company-scoped UUID previews, normalized rows, validation errors, one-hour expiry, content fingerprint and committed result. Confirmation holds the company lock, revalidates the preview and dispatches through the existing master/employee/accounting controllers. All rows and the audit event commit together; replays return the saved result. Controlled subledger accounts are blocked from opening-ledger imports.

Camera decoding is native-first with a dynamically loaded local jsQR fallback, bounded frame size and one decode in flight. Streams stop on success, cancellation, errors and unmount. Printable labels use same-origin external CSS/JavaScript under the production CSP.

Compose includes PHP-FPM, frontend, PostgreSQL, scheduler and queue worker. Images exclude private storage/environment files and provide PostgreSQL clients. `hides:deployment-check` separates local schema/key readiness from production configuration and external acceptance.
