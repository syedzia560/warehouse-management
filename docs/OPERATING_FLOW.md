# Agreed multi-warehouse operating flow

Approved in conversation: each warehouse is managed separately; slaughterhouse purchase arrangements can be per skin, per kg, fixed/contract or free; labour can be monthly, daily, hourly, per piece/kg or per job; containers are already sold and each belongs to exactly one warehouse.

Receiving lots retain supplier/driver traceability before processing. Processing issues raw stock and actual materials to WIP; approved completion creates finished batches, with normal losses absorbed into output and abnormal losses separately expensed. A container may reserve several batches from its warehouse. A cross-warehouse move must be a recorded transfer before allocation. Partial batch shipments retain remaining quantities and cost.

Implementation policy: accepted receiving quantities determine piece/kg purchasing amounts; a fixed arrangement represents the amount for that pickup. Trips are received together so shared collection costs can be allocated deterministically by accepted pieces or kg. This increment does not claim partial GRNs or multi-period supplier contract invoicing. Collection costs must be recorded before receiving. Finished stock uses batch-specific piece costing with exact residual allocation. Material lots use actual lot cost and proportional quantity consumption. Processing cost entries close when the processing job completes; final container cost entries close when the container is closed.

Confirmed sale records snapshot original currency and AED exchange rate. Revenue recognition is explicitly configured at dispatch or delivery; customer money before recognition is an advance. Container reports separate estimated contribution from recognized revenue/COGS and final closure. Warehouse operating profit derives from warehouse-tagged journal lines; old/unassigned company costs remain separately visible rather than silently allocated.

Employee profiles are independent of login accounts. A rate is chosen by job/payment basis and snapshotted into an approved wage accrual. Wage payments settle liabilities, and advance recovery offsets an advance asset; neither re-records labour expense. This increment tracks gross wage accruals, payments, advances, attendance and leave records, without asserting statutory payroll/WPS or automatic legal entitlement calculations.

All inventory/financial mutations use company serialization, database transactions, source idempotency, immutable movements and server-side fixed decimal arithmetic. No fixture business records are inserted by production seeders.
