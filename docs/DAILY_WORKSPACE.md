# Daily warehouse and accounting workspace

The daily sidebar stays small. Detailed stock, finance and payroll tools remain available through Full ERP.

## Stock and purchases

- **Stock → Add stock**: choose the warehouse, supplier, item, unit and quantity. Enter the total purchase cost. An inline **Add supplier** button preserves the stock draft.
- **Paid now** posts the purchase against the selected cash/bank account. **Unpaid / on credit** requires a supplier and invoice reference and creates a matched supplier invoice. Duplicate supplier invoice references are rejected.
- **Stock → Purchases**, or **Accounting → Purchases & suppliers**, shows purchases, current outstanding amounts and payment history. Partial payments are supported.
- **Correct** posts a cancellation, keeping the original entry. An original purchase can only be cancelled when its stock has not moved and supplier payments/refunds do not remain. Cancel incorrect supplier payments through **Payments** before correcting their purchase.
- On daily stock rows, **Manage** records consumption, damage/loss, transfer or a physical count. Usage and losses take FIFO cost into warehouse expenses. Transfers preserve inventory value between warehouses. Stock counts/losses need stock approval permission; positive count valuations need finance posting permission.
- For older skin batches, use the existing transfer and counts/losses tools. No camera or QR setup is needed.

## Deliveries, payments and returns

- **Deliver** selects stock from a single warehouse. Choose the registered customer for a sale, destination, quantity and sale amount. Existing legacy batches also require delivered weight.
- An inline **Add customer** button preserves the delivery draft. A delivery without a sale can be recorded with sale amount zero.
- Sales post revenue and receivables. Recording a customer payment clears the receivable rather than recording income again.
- **Payments** shows separately recorded receipts and supports audited payment corrections. **Invoice PDF** includes quantities, total sale, credits, net receipts and outstanding balance.
- **Return** records a partial stock return. **Cancel delivery** returns the remaining quantity. Return credits follow the original sale proportion; the final return clears the remaining cents exactly. Inventory is restored at the original delivered cost.
- Credit first reduces unpaid receivables; any already-paid portion is recorded as a refund from the selected cash/bank account. Record this only after the physical return and any actual refund. This app records transactions; it does not move money through your bank.
- A delivery with returns cannot have its earlier receipt cancelled directly, because that could invalidate the recorded refund. Dependent transactions must be reconciled first.
- **Accounting → Customer balances** covers daily deliveries. Existing container sales and their foreign-currency, return and receipt workflows remain in Full ERP and are explicitly excluded from this daily balance view.

## Expenses and salaries

- **Expenses → Correct** cancels a standalone warehouse expense through a compensating journal, preserving its source and reason. Allocated processing, trip, shipment and payroll costs must be corrected through their original workflows.
- **Salaries → History** shows accruals, wages, advances and recovery entries separately. Dates filter the employee history and downloaded salary statement; displayed employee balances remain current.
- Correct payments first, then an incorrectly accrued salary. The corrected monthly salary can then be entered again. Earnings linked to an active payroll run are protected until that run is cancelled.
- **Payroll & payslips** opens existing payroll runs, manual deductions and payslip exports. Country-specific statutory tax calculations and authority/bank submission formats are not automatically certified or configured by this update.

## Reports and banking

- Deliveries, expenses, purchases, cashbook and financial reports support date ranges. Stock quantities and employee outstanding balances are current, not historical snapshots.
- PDF/Excel exports cover current stock (including the new daily stock), expenses, deliveries, purchases, customer balances, cashbook, invoices and salary statements. Financial-period report exports remain available in Reports.
- **Accounting → Cash & bank** shows closing book balances and money in/out. Filter a period to see its opening book balances and transactions.
- Match a book entry to a bank statement reference. **Unmatch** corrects a reference while preserving the match history.
- An owner viewing all warehouses can **Compare statement balance**. Enter the actual closing statement balance/date and account. The app records the book balance and difference. Closing balance agreement alone does not certify that every statement entry matches; review the entries too. No bank connection is implied.
- **Accounting → Corrections & stock activity** retains reasons and audit history. Corrections use their posting date and honor locked accounting periods. Current cancellation statuses do not rewrite prior-period profit reports.

## Upgrade and verification

Apply `2026_12_09_000007_connect_daily_accounts` after previous migrations. This is additive; existing records are retained. It is already applied to the configured local application database.

The full isolated SQLite suite and frontend production build pass. PostgreSQL-specific concurrency/integrity checks and authenticated Playwright execution still require a disposable PostgreSQL test connection. The local admin test connection is unavailable; do not run destructive tests against the application database. Browser scenarios have been extended for supplier credit purchases, partial payments, daily use, customer creation and returns.
