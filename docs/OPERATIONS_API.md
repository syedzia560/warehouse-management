# Operations API contract

All routes are under `/api`, require the authenticated same-origin session and CSRF token for writes, and enforce role and warehouse access server-side. Existing Phase 1 authentication remains unchanged.

- `GET /ops/options`: permitted warehouses, suppliers/species, locations, drivers, HR options, stock/material choices and funding account names. No confidential payroll amounts are supplied without HR permission; stock costs require financial permission.
- `GET /ops/{resource}?warehouse_id=&q=&page=`: 20-row paginated records.
- `GET /ops/{resource}/{id}`: scoped detail; batches include movements and original slaughterhouse/driver lineage, containers include contribution/settlement state.
- `POST /ops/{resource}`: create/record with `idempotency_key` UUID. Date-based operational writes also include an ISO date and warehouse ID where applicable.
- `PATCH /ops/{resource}/{id}`: allowed configuration updates for warehouses/employees/materials and leave decisions. No direct stock/financial history editing.
- `GET /ops/employees/{id}/statement`: wage/advance balances per permitted warehouse, latest 100 work/payment rows.
- `GET /ops/report?warehouse_id=&from=&to=`: warehouse P&L for the date range plus separately labeled **current** inventory reconciliation. Company-only unallocated activity is hidden from warehouse-scoped accounts.

Resources: warehouses, employees, employee-rates, trips, materials, material-lots, material-issues (read only), processing, batches (read only), containers, sales, bills, costs, work, employee-payments, attendance, leave, transfers, customer-receipts (read only; create through container receipt).

Action endpoints:

| POST endpoint | Required data in addition to date / idempotency_key |
|---|---|
| `/ops/trips/{id}/receive` | location_id, items[{collection_item_id, received_pieces, accepted_pieces, received_kg, accepted_kg, discrepancy_reason}] |
| `/ops/material-lots/{id}/issue` | quantity, purpose, optional processing_id OR container_id; neither means warehouse use |
| `/ops/processing/{id}/complete` | inspection_passed=true, normal_loss_pieces, abnormal_loss_pieces, outputs[{location_id,pieces,weight_kg,grade}] |
| `/ops/containers/{id}/dispatch` | documents_verified=true, authorization_note |
| `/ops/containers/{id}/deliver` | no extra fields |
| `/ops/containers/{id}/receipt` | amount in sale currency, exchange_rate (AED per unit), funding_account_id |
| `/ops/containers/{id}/close` | no extra fields; requires delivery and full settlement |

Create shapes:

- **trips:** warehouse_id/date, driver_id, vehicle_id, allocation_basis=pieces|kg, pickups[{supplier_id,species_id,collected_pieces,collected_kg,purchase_basis=piece|kg|fixed|contract|free,rate,notes}].
- **material-lots:** warehouse_id/date, material_id, optional supplier_id, quantity, unit_cost, optional funding_account_id (empty accrues payable).
- **processing:** warehouse_id/date, inputs[{batch_id,pieces,weight_kg}], materials[{lot_id,quantity}]. Materials array may be empty; later daily issues are supported.
- **costs:** warehouse_id/date, category, description, amount, optional funding_account_id, one optional trip_id/processing_id/container_id.
- **bills:** warehouse_id/date, bill_reference, category, description, total_amount, optional funding_account_id, allocations[{amount, optional trip_id/processing_id/container_id}]. Source reference must be unique and allocation sum exact.
- **employees:** warehouse_id, name, job_title, starts_on, payment_basis, rate, optional phone/user_id/notes. No login required.
- **employee-rates:** employee_id, job_type, basis, rate. Updates the current agreement for that job/basis without rewriting historical work.
- **work:** warehouse_id/date, employee_id, job_type, basis, quantity, optional explicit rate, one optional operational cost target. Basis monthly|day|hour|piece|kg|job.
- **employee-payments:** warehouse_id/date, employee_id, kind=wages|advance|advance_recovery, amount, funding_account_id for actual cash payments.
- **sales:** warehouse_id/date, customer_id, destination, currency, exchange_rate, amount, recognition=dispatch|delivery.
- **containers:** warehouse_id/date, sale_id, container_number, optional seal_number, revenue in sale currency, items[{batch_id,pieces,weight_kg}]. Requires shipment management and financial posting permissions.
- **transfers:** source warehouse_id/date, destination_warehouse_id, batch_id, destination location_id, pieces, weight_kg.

Amounts/rates are fixed decimal strings (amounts up to two decimal places; FX up to eight); measured quantities use up to three decimal places. Piece counts are integers. Inputs are normalized before the idempotency hash. Duplicate UUID/action/payload returns the existing result; reusing a key with changed data is rejected. No successful partial mutation persists after a validation/period/stock error.

Warehouse assignment is configured through existing `/users` create/update using `warehouse_ids`. Non-Super-Admins may have at most one assignment and cannot set all_warehouses=true. Only a role with company.manage is Super Admin and can access multiple/all warehouses or combined reports. Source-driven financial postings cannot be reversed using the generic manual journal endpoint. Use release 0.4 source controls for counts, losses, returns and refunds. Arbitrary edits/reversals of posted operations remain blocked.


## Release 0.4 controls

All monetary inputs are decimal strings. Financial mutations use UUID idempotency keys, a warehouse and posting date, company serialization, warehouse permission checks and period locks. Dates use YYYY-MM-DD.

- `GET /controls/options`: finance-scoped unmatched receipts/material purchases and supplier invoice choices with credit-adjusted outstanding amounts.
- `GET /controls/earnings`: HR-scoped unassigned earnings for payroll.
- `GET|POST /controls/{resource}`: resources `adjustments`, `material-counts`, `invoices`, `payments`, `refunds`, `payroll`, and read-only `documents`. Lists are paginated and warehouse scoped.
- Adjustments: `warehouse_id,date,batch_id,kind=count|writeoff|supplier_return,pieces,weight_kg,reason`. Counts specify stock remaining; losses/returns specify removal. Material counts replace batch/pieces/weight with `lot_id,quantity` and allow count/writeoff.
- `POST /controls/{resource}/{id}/approve`: date and idempotency_key, for adjustments/material-counts/payroll. Supervisor approval required for counts, financial posting also required for supplier credits; HR pay permission for payroll.
- Invoice: `warehouse_id,date,supplier_id,reference,due_on,amount,receipt_items:[id],material_lots:[id]`. The exact total matches net unmatched receipt cost; matching itself creates no journal. Payments/refunds: `warehouse_id,date,invoice_id,amount,funding_account_id`.
- Payroll: `warehouse_id,date,period_from,period_to,lines:[{employee_id,work_entry_ids:[id],deductions,deduction_note?}]`. The legacy single `work_entry_id` field is also accepted in a line. Deductions are approved explicit amounts, not statutory calculations.
- `POST /controls/payroll/{id}/cancel`: date, reason and idempotency_key. Only unposted drafts may be cancelled; earnings are released without deleting draft history.
- `POST /ops/containers/{id}/cancel`: date, reason and idempotency_key; only reserved containers without receipts.
- Receiving items now accept `final:boolean`, default true. Submit only pickups being received, or zero quantities with final=false for untouched pickups. Partial receipts cannot exceed collected totals; final discrepancies require reasons. Trip costs are frozen after the first receipt.
- `GET /customer-adjustments/options`, `GET|POST /customer-adjustments/returns|refunds`. Return: `warehouse_id,date,reservation_id,pieces,weight_kg,credit_original,reason,inspection_passed:true`; requires finance.post and operations.approve. Refund: `warehouse_id,date,return_id,amount,exchange_rate,funding_account_id`. Returns restore original dispatched cost and credit receivables/customer liabilities; refunds settle only available customer credit.
- `GET|POST /shipments/{id}/documents`: multipart upload fields `kind,file,expires_on?`; PDF/JPEG/PNG up to 5 MB. `POST /shipments/{id}/requirements`: kind and required boolean. `POST /shipment-documents/{id}/verify`: verified boolean and verification_note (10+ characters). `GET /shipment-documents/{id}/download` serves private attachments after access checks.
- `GET /exports/{resource}/{id}/pdf|xlsx`: resource payroll, packing, proforma, invoice, credit, inventory. For inventory, id is the warehouse. Invoice requires recognition; payroll accepts optional employee_id filter. `GET /exports/report/pdf|xlsx` uses warehouse_id/from/to. Financial exports need appropriate view/export permissions.
- `GET /batch-labels/{id}`: private printable batch label with local QR payload `HIDES:BATCH:{id}`. Server access is rechecked when a scanned ID is opened.

PostgreSQL-only triggers protect approved control records and posted payroll/settlements. Their execution remains a release gate, not a claim inferred from SQLite tests.


## Release 0.5 and Tier 1–3 contracts

The six seeded roles are Owner, Accountant, Warehouse Manager, Warehouse Supervisor, Warehouse Operator and Driver. Super Admin scope is defined by company.manage, not the legacy all_warehouses flag. User, employee/driver, stock, journal and report requests enforce server-side warehouse assignments; global reference directories remain company scoped. Non-Super-Admins receive no combined company profit figure.

| Method | Route | Contract |
|---|---|---|
| POST | `/ops/attendance/bulk` | hr.manage; idempotency_key, warehouse_id, date, entries[{employee_id,hours,notes?}]; 1–200 distinct active employees in that warehouse; returns count/ids |
| POST | `/ops/work/bulk` | hr.manage; idempotency_key, warehouse_id, date, job_type, basis, optional trip_id/processing_id/container_id, entries[{employee_id,quantity,rate?}]; 1–200 employees; all wage postings atomic |
| GET | `/batch-labels?ids=1,2` | operations.view; 1–50 unique batches, each checked for warehouse access; printable HTML |
| GET | `/batch-labels/{id}` | operations.view; one scoped batch label; sheet/thermal layout |
| GET | `/labels/assets/{asset}` | static labels.css or labels.js; no business data; supports strict production CSP |
| GET | `/imports/{resource}/template/{format}` | Super Admin; resources suppliers/vehicles/employees/opening-balances; CSV or XLSX |
| POST | `/imports/{resource}/preview` | Super Admin multipart file/date, warehouse_id required for employees/opening-balances; returns UUID id, headers, rows, errors and can_commit; creates only a preview |
| POST | `/imports/{id}/commit` | Super Admin, same preview creator/company; UUID preview id; one-hour expiry before first commit; returns count/ids; identical confirmed replay is safe |

Import previews are revalidated at commit, including existing records. A committed normalized file/date/warehouse cannot be posted a second time through a different preview. XLSX formulas, XML entities, oversized expanded archives and unexpected headers are rejected. Opening journals must balance and cannot bypass inventory/receivable/payable/payroll subledgers. Importing does not create user passwords or logins.
