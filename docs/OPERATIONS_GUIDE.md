# Multi-warehouse operations guide

## Upgrade an existing installation

From `backend`, run `php artisan migrate --seed`. This applies additive migrations and new role permissions. It does not reset the database or insert fictional transactions. Refresh React after migration. If the migration is pending, the application shows an explicit upgrade instruction instead of a database schema error.

The handoff records a passing PostgreSQL/Chromium/restore baseline at `3d29b61`. The release 0.5 import migration is applied to the configured local database; no business fixtures were inserted. Current full-suite checks require disposable test-admin access. See DEVELOPMENT_PLAN.md for separate historical and current evidence.

## Initial records

1. Under **Warehouses**, add each warehouse with its address. Company onboarding creates the first warehouse.
2. Under **Users & roles**, assign non-Super-Admin users to a single warehouse. Only Super Admin (`company.manage`, the seeded Owner role) can access multiple/all warehouses and combined reports. Accountant, Warehouse Manager, Warehouse Supervisor, Warehouse Operator and Driver remain single-warehouse scoped. Warehouse-scoped financial users cannot see other warehouses' figures. Employee profiles do not automatically grant login permissions.
3. Create slaughterhouses/suppliers, customers, animal species, vehicles and warehouse locations in the directories. Storage locations belong to one warehouse.
4. Under **Employees & drivers**, register your drivers and workers, home warehouse, optional linked login, starting date and default payment basis/rate. A worker does not need a login. Open the employee record to configure different job-specific rates.
5. Define salt, chemicals, packing and other materials under **Salt, chemicals & supplies**, with their unit and reorder threshold. A used material's unit cannot be changed.

## Collection and receiving

Create a **Collection trip** for one receiving warehouse, driver and vehicle. Add one pickup row per slaughterhouse/species. Record collected pieces and kg, and the purchasing arrangement: per skin, per kg, fixed pickup amount, contract amount allocated to this pickup, or free. Save the actual rate on the pickup; later rates cannot rewrite it.

Record fuel, transport labour and toll costs against the trip before receiving. Labour charges are entered under Salary & job accruals and linked to the trip, not duplicated as another paid expense.

Choose **Receive trip**. Enter actual received and accepted pieces/kg for every pickup, and the receiving location. Any quantity/weight change or rejection needs a reason. An authorized supervisor approves receiving. For each pickup choose Final receipt or Partial receipt. A partial receipt leaves its remaining quantities open. Finalize shortages/excesses with a discrepancy reason. Use zero quantities with Partial to leave another pickup for later. Trip costs are frozen after the first receipt.

Raw receiving lots are created automatically. Accepted quantities determine piece/kg purchase cost; a fixed contract amount is the amount allocated to that pickup. Trip costs are allocated by accepted pieces or kg, releasing a proportional share on partial receipts and the remaining exact rounding balance at the final trip receipt. Fixed/contract purchase amounts are released proportionally to received pieces and the remaining amount is charged on the final pickup receipt. If everything is rejected, remaining costs are recognized as losses. Receiving is idempotent and cannot be posted twice.

## Materials and processing

Use **Consumables inventory → Receive materials** to receive actual material lots into a warehouse. Enter quantity, cost per unit and supplier. Selecting cash/bank records payment; leaving it empty accrues a payable. Free/zero-value material stock is supported.

Use **Salting & processing → Start processing**. Choose one warehouse, one or more raw lots of the same species, actual pieces/kg, and initial salt/chemical consumption. Starting the job issues those quantities from available stock and transfers their value into WIP.

While the job is open, record labour and additional costs against it. Use **Consumables inventory → Record usage** for additional daily material issues into that processing job. The same action can consume materials for general warehouse use or container packing; each cost goes to the correct place once.

For shared electricity or another bill, use **Shared expense allocations**: record the original bill reference/total once and split the exact amount across open jobs, trips, containers or warehouse overhead. The server rejects mismatched allocation totals and duplicate bill references. Do not also record that bill through the separate general expense form.

Choose **Complete & inspect**. Enter one or more finished output batches, their grade/location/pieces/kg, normal losses and abnormal losses, and confirm inspection. Finished pieces plus both loss categories must equal input pieces. Normal loss cost remains in saleable output; abnormal loss cost is separately expensed. Finished weight is measured after processing and may differ from input weight.

Completed jobs cannot receive additional costs/materials. No raw/WIP/finished stock is counted twice. Finished batches retain their receiving-lot/slaughterhouse/driver origins through processing and transfers.

## Stock and warehouse transfers

**Skin stock & batches** shows physical pieces/kg, reserved/available pieces, and permitted costing. View a batch for movement history, parent batches, original slaughterhouses and collection drivers.

Use **Warehouse transfers** before stock from another warehouse can be allocated to a container. Only unreserved raw or preserved stock can move. A new destination lot retains lineage and carrying cost. Transfers create balanced internal clearing entries in each warehouse without recording sales or profit.

Piece costing is batch-specific. Partial consumption uses a proportional carrying cost; the final quantity takes the exact residual cost. Taking all pieces must take all remaining weight, and vice versa. Stock and materials cannot become negative.

## Sold containers and payments

1. Create a **Confirmed customer sale** for one warehouse, customer, destination, amount, original currency, exchange-rate snapshot and actual transfer-of-control event (dispatch or delivery). Confirming the sale alone creates no revenue.
2. **Prepare container**, selecting that sale and allocating part/all of its agreed amount. Select one or more preserved batches **from that warehouse only**. Reservations reduce availability, not physical stock. Several containers can fulfill one sale; allocation cannot exceed its total.
3. Add direct freight, clearance, transport, insurance, loading and other costs to the container. Consume packing supplies using Record usage when appropriate.
4. **Authorize dispatch** only after the responsible user has verified required export documents externally. Record the verification note. This is a manual authorized dispatch record, not government clearance or a fabricated certificate. Dispatch reduces actual physical batch stock and posts cost to COGS or in-transit inventory depending on the configured transfer-of-control event.
5. **Confirm delivery**. Delivery-based sales recognize revenue and COGS now; dispatch-based sales were already recognized.
6. Record customer payments in the sale currency with the actual receipt rate and cash/bank account. Before recognition these are customer advances. After recognition they settle receivables. Realized exchange differences are separate postings. Overpayments are rejected.
7. **Finalize profit** after delivery, full customer settlement and recording every actual shipment cost. New costs are blocked after finalization. Before then, reports label contribution as estimated or recognized with costs still open.

Container contribution = allocated AED sale value − actual/estimated shipped batch cost − direct shipment costs, including consumed packing supplies. Warehouse net profit additionally includes overhead, abnormal losses and exchange differences. Customer settlement status is separate from profit.

## Employee pay and other records

Payment bases: monthly, day, hour, piece, kg or job. Default and job-specific rates are snapshotted when earnings are accrued. Record overtime/allowances as explicit agreed work/allowance entries where appropriate; the system does not invent statutory payroll calculations.

- **Salary & job accruals:** record approved earnings, units/rate, job and target warehouse/trip/processing/container. Monthly salary jobs can be accrued once per employee/job/calendar month.
- **Salary payments & advances:** pay accrued wages, issue an employee advance, or recover an advance against accrued wages. Payments/recovery settle balances without repeating labour expense. Overpayment and excessive recovery are rejected.
- **Employee record → View:** review wage/advance balances per warehouse and the latest 100 earnings/payments.
- **Attendance:** actual daily hours; it does not silently create wage expense. Correcting the same employee/date is audited.
- **Leave:** record and approve/reject requests. Legal entitlements, leave-pay automation and WPS remain pending.

## Profit and reconciliation

**Warehouse profit & reconciliation** offers warehouse/date filters for P&L and a separate current inventory reconciliation. Inventory assets include raw stock, finished stock, consumables, WIP, dispatch-stage in-transit stock and collection costs awaiting receiving. A zero reconciliation difference means those subledgers match their inventory accounts.

Unallocated company activity from legacy/general finance forms is shown separately only to users with company-wide access. It is never silently assigned to a warehouse. The owner's general dashboard remains the company-wide ledger view; warehouse-scoped accounts see only permitted warehouse balances.

## Release 0.4 controls

- **Counts, losses & supplier returns:** request a skin count (remaining stock) or loss/return (quantity removed). Approve before posting. A changed movement snapshot rejects stale counts. Reservations prevent removing allocated stock. Weight-only moisture reductions retain cost. Positive stock gains require a separately valued receipt. Supplier returns apply only to original raw receiving lots; transport included in returned stock cost is expensed, while purchase cost creates a supplier credit.
- **Consumable counts & losses:** request and approve salt/chemical/supply counts and losses. Quantity and inventory value move together; stale counts fail.
- **Supplier invoice matching:** select unmatched skin receipts and unpaid consumable purchases. Invoice amount must match purchase cost after prior returns, excluding transport. Matching creates no second expense. Use **Supplier settlements** for payments and **Supplier credit refunds** for refunds of a negative outstanding balance.
- **Customer returns & credits:** before container closure, select a delivered shipment/batch, inspect accepted returns, enter pieces/kg and agreed sale-currency credit. Original dispatched cost restores inventory and reverses COGS; revenue credit reduces receivables first, then creates customer credit. Use **Customer credit refunds** to pay that credit, with actual FX rate. Return credit and returned stock cost affect container contribution. Legacy dispatches without stored reservation cost require accountant-led correction instead of an invented unit cost.
- **Cancel reservation:** undispatched containers without customer receipts may be cancelled. Stock and sale allocations become available again; incurred expenses remain recorded.
- **Shipment documents & checklist:** choose a container, configure document kinds as required/optional, upload private PDF/JPEG/PNG evidence (5 MB maximum), and record an authorized verification note. Dispatch checks required files, checksums, expiry dates and verification. File uploads are evidence; the app does not issue government certificates. Downloads remain permission/warehouse scoped.
- **Payroll runs & payslips:** accrue wages first under Labour; prepare one non-overlapping run per warehouse period, select employees and their unassigned earnings, enter reasoned deductions, then approve. This does not accrue wages a second time. Deductions become a liability and reduce wages available for payment. PDF/XLSX registers are available; payments/advances remain in the existing salary-payment screen. Statutory calculation and bank-specific WPS remain dependent on country/bank details.
- **Documents:** container views and document screens offer packing lists, proformas and recognized-sale commercial invoices. Customer returns offer credit-note PDFs. Profit and stock screens offer PDF/XLSX. These are commercial records, not certified tax invoices. The lightweight PDF renderer transliterates text into its built-in Latin font.
- **Batch lookup:** use the header Find batch button to type a batch code or use a handheld scanner. There is no camera setup. Printable labels remain optional; camera support is deferred.
- **Device drafts:** collection/processing forms can explicitly save, load and delete drafts for the signed-in company/user on that device. Reopen and review before submitting online. No automatic replay or offline stock posting occurs. This is draft capture, not full offline operation after a cold reload.
- **Alerts:** `php artisan hides:alerts` generates warehouse-scoped low-material, document-expiry and unpaid-supplier-invoice alerts, deduplicated per user/event/day. Run Laravel's scheduler for the daily 08:00 Asia/Dubai schedule.

## Remaining verification and policy gates

The recorded baseline passed PostgreSQL/Chromium and restore checks. The latest additive migration is applied; new source still needs full PostgreSQL/browser regression and physical device/accessibility checks on a permitted test host. SMTP delivery, country-specific statutory payroll/WPS, tax compliance, supplier contracts, malware scanning/offsite document storage, full offline use, and production load/security/restore certification remain open. No existing operational journal is edited or deleted to perform a correction.

Backup and local verification commands are documented in [release 0.4](RELEASE_0_4.md).


## Release 0.5 floor-speed and import workflows

- **Workspace scope:** Owner/Super Admin can switch warehouses or combined view; other users see their assigned warehouse badge. A changed URL/filter does not grant access to another warehouse. HR login choices also stay scoped, and a non-Super-Admin login must be assigned to the employee's warehouse before linking.
- **Bulk attendance:** Employee attendance → Bulk daily sheet. Fill the team's hours, optionally fill all 8h/0h, and save once. Only active employees in the selected/assigned warehouse are accepted.
- **Bulk labour:** Salary & job accruals → Bulk job / piece sheet. Choose date/job/basis, enter units and optional individual rate overrides, and save once. All entries post atomically; a rejected row rolls back the submission. Retry the unchanged submission without double charging.
- **Quick-add:** use New supplier/species/vehicle/customer/location inside the relevant form; the new master is selected without losing the entered quantities. Smart defaults use the current warehouse/recent selections; review them before posting.
- **Multi-batch packing:** select preserved batches from one warehouse, choose Ship selected batches, and complete the confirmed sale/container fields. Raw batches can instead prefill a processing job. Cross-warehouse packing is rejected.
- **Shipment evidence:** upload/review required documents inside shipment details, without switching away from the shipment workflow.
- **Data imports:** Super Admin → Data imports. Download a CSV/XLSX template, keep its ordered headers, enter real records, choose the warehouse where required, then Preview file. Review every row/error and Confirm import. Templates cover suppliers, vehicles, employees and non-controlled opening ledger accounts. Use ISO date text and fixed decimal values; a single Sheet1 without formulas; up to 500 records/5 MB. Previews expire after one hour. Confirmation is idempotent and revalidates under a transaction; existing records are never silently overwritten. Employees get no automatic login. Opening debits/credits must balance and cannot post inventory/customer/supplier/payroll control accounts outside source workflows.
